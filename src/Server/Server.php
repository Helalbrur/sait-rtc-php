<?php

namespace Sait\Rtc\Server;

use Psr\Http\Message\ServerRequestInterface;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Http\Middleware\LimitConcurrentRequestsMiddleware;
use React\Http\Middleware\RequestBodyBufferMiddleware;
use React\Http\Middleware\StreamingRequestMiddleware;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\LimitingServer;
use React\Socket\SocketServer;
use React\Stream\CompositeStream;
use React\Stream\ThroughStream;
use Sait\Rtc\Config;
use Sait\Rtc\Rtc;
use Sait\Rtc\Signer;
use Throwable;

/** The realtime server. It keeps running, and all browsers stay connected to it. */
final class Server
{
    private const CHECK_EVERY = 5; // seconds
    private const MAX_API_BODY = 1024 * 1024;
    private const REQUEST_TIME = 30; // seconds for a request that is not a WebSocket
    private const CLOSE_TIME = 5;    // seconds to send the last bytes to a browser
    private const MAX_NEW = 100;     // connections of one IP address that are not logged in
    private const MAX_WAITING = 8 * 1024 * 1024; // bytes for one user who does not read them
    private const WEBSOCKET_ID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'; // from the WebSocket standard

    private array $config;
    private LoopInterface $loop;
    private Signer $signer;
    private ?Limits $limits;
    private Calls $calls;
    private Chat $chat;
    /** @var callable */
    private $log;
    /** @var Space[] by feature */
    private array $spaces = [];
    /** @var Connection[] */
    private array $connections = [];
    private array $changed = []; // user id => what the website changed after the user got a token
    private array $usedSignatures = [];
    private array $usedTokens = []; // token => when it ends
    /** @var ConnectionInterface[] by address, until they are a WebSocket */
    private array $requests = [];
    /** @var callable */
    private $apiHandler;
    private string $clientCode;
    private array $refusedOrigins = [];

    public function __construct(array $config, ?callable $log = null)
    {
        $this->config = Config::read($config);
        $this->log = $log ?: function (string $text) {
            fwrite(STDERR, $text . PHP_EOL);
        };
        $this->loop = Loop::get();
        $this->signer = new Signer($this->config['secret']);
        $this->limits = $this->config['rate_limit'] ? new Limits() : null;
        $this->calls = new Calls($this->loop, $this->config);
        $this->chat = new Chat($this->loop, (int) $this->config['max_file_size']);
        foreach ($this->config['features'] as $feature) {
            $this->spaces[$feature] = new Space($feature, (bool) $this->config['one_way_contacts']);
        }
        $this->clientCode = (string) file_get_contents(Rtc::clientFile());
        // Only for the website, so slow requests here never block the browsers
        $limit = new LimitConcurrentRequestsMiddleware(100);
        $buffer = new RequestBodyBufferMiddleware(self::MAX_API_BODY);
        $this->apiHandler = fn (ServerRequestInterface $request) => $limit($request, fn ($request) => $buffer(
            $request,
            fn ($request) => $this->api($request->getHeaderLine('X-Rtc-Signature'), (string) $request->getBody())
        ));
    }

    /** Runs until the program is stopped */
    public function run(): void
    {
        $address = $this->config['host'] . ':' . $this->config['port'];
        // PHP without an extension cannot watch more than 1024 connections
        $isSmall = $this->loop instanceof StreamSelectLoop;
        $max = $this->config['max_connections'] ?: ($isSmall ? 1000 : 10000);
        $http = new HttpServer(
            new StreamingRequestMiddleware(),
            fn (ServerRequestInterface $request) => $this->handle($request)
        );
        $http->on('error', function (Throwable $err) {
            // Without a previous error it is a broken request from outside: not worth a line in the log
            $err->getPrevious() && ($this->log)('sait/rtc: ' . $err->getPrevious()->getMessage());
        });
        $socket = new LimitingServer(new SocketServer($address), $isSmall ? min($max, 1000) : $max);
        $socket->on('connection', function (ConnectionInterface $tcp) {
            $address = (string) $tcp->getRemoteAddress();
            $this->requests[$address] = $tcp;
            $timer = $this->loop->addTimer(self::REQUEST_TIME, fn () => isset($this->requests[$address]) && $tcp->close());
            $tcp->on('close', function () use ($address, $timer) {
                unset($this->requests[$address]);
                $this->loop->cancelTimer($timer);
            });
        });
        $http->listen($socket);

        $this->loop->addPeriodicTimer(self::CHECK_EVERY, fn () => $this->check());
        $this->loop->addPeriodicTimer(Limits::PERIOD, fn () => $this->limits && $this->limits->clear());
        $this->loop->run();
    }

    /** Gives a socket for a user with a valid token, or the reason why not */
    public function login(Connection $connection, string $feature, array $auth)
    {
        $space = $this->spaces[$feature] ?? null;
        if (!$space) {
            return 'Invalid namespace';
        }
        $token = $auth['token'] ?? null;
        $claims = $this->signer->readToken($token);
        if (!$claims || isset($this->usedTokens[$token])) {
            return 'unauthorized';
        }
        $id = (string) $claims['id'];
        $changed = $this->changed[$id] ?? [];
        if ($claims['iat'] <= ($changed['disconnected'] ?? 0)) {
            return 'unauthorized'; // the token is from before the logout
        }
        if ($this->limits && ($this->limits->use($id, 'connect') > 1 || count($space->of($id)) >= Limits::MAX_CONNECTIONS)) {
            return 'too-fast';
        }
        $this->usedTokens[$token] = $claims['exp']; // a token works once
        $isOld = $claims['iat'] <= ($changed['contactsTime'] ?? 0);
        $contacts = $isOld ? $changed['contacts'] : self::index($claims['contacts']);
        return new Socket($connection, $space, ['id' => $id, 'name' => (string) $claims['name']], $contacts);
    }

    public function join(Socket $socket): void
    {
        $socket->space->add($socket);
        $socket->emit('me', $socket->user);
        $this->planUsers($socket->space);
    }

    public function leave(Socket $socket): void
    {
        $socket->space->remove($socket);
        $socket->stopWaiting();
        $socket->space->feature === 'chat' ? $this->chat->disconnected($socket) : $this->calls->disconnected($socket);
        $this->planUsers($socket->space);
    }

    public function forget(Connection $connection): void
    {
        unset($this->connections[spl_object_id($connection)]);
        // A browser that does not read keeps its connection open, so close it for real
        if (!$connection->tcpClosed) {
            $tcp = $connection->tcp;
            $timer = $this->loop->addTimer(self::CLOSE_TIME, fn () => $tcp->close());
            $tcp->on('close', fn () => $this->loop->cancelTimer($timer));
        }
    }

    /** Is too much data waiting for the user of this connection, over all their connections? */
    public function isTooSlow(Connection $connection): bool
    {
        $waiting = [spl_object_id($connection) => $connection->waiting];
        foreach ($connection->sockets as $socket) {
            foreach ($this->spaces as $space) {
                foreach ($space->of($socket->user['id']) as $other) {
                    $waiting[spl_object_id($other->connection)] = $other->connection->waiting;
                }
            }
        }
        return array_sum($waiting) > self::MAX_WAITING;
    }

    /** One message from a browser. A hostile user can send anything, so an error here never stops the server. */
    public function receive(Socket $socket, string $event, array $data, ?int $id): void
    {
        $reply = $id === null ? null : fn (array $answer) => $socket->reply($id, $answer);
        try {
            $used = $this->limits ? $this->limits->use($socket->user['id'], $event) : 0;
            if ($used > Limits::FLOOD) {
                $socket->connection->close();
            } elseif ($used > 1) {
                $reply && $reply(['error' => 'too-fast']);
            } elseif ($socket->space->feature === 'chat') {
                $this->chat->receive($socket, $event, $data, $reply);
            } elseif ($reply || in_array($event, ['signal', 'leave'], true)) {
                $answer = $this->calls->receive($socket, $event, $data);
                $reply && $reply($answer ?: []);
            }
        } catch (Throwable $err) {
            ($this->log)('sait/rtc: a message failed: ' . $err->getMessage());
            $reply && $reply(['error' => 'failed']);
        }
    }

    /** @return Response|PromiseInterface */
    private function handle(ServerRequestInterface $request)
    {
        $route = $request->getMethod() . ' ' . rtrim($request->getUri()->getPath(), '/');
        if ($route === 'GET /realtime') {
            return $this->openConnection($request);
        }
        if ($route === 'GET /realtime/client.js') {
            return new Response(200, [
                'Content-Type' => 'text/javascript; charset=utf-8',
                'Cache-Control' => 'public, max-age=86400',
                'X-Content-Type-Options' => 'nosniff',
                'Connection' => 'close',
            ], $this->clientCode);
        }
        // Not under /realtime/, so the proxy of a website does not show it to the internet
        if ($route === 'POST /rtc-api') {
            return ($this->apiHandler)($request);
        }
        return self::refuse(404, 'Not found');
    }

    private function openConnection(ServerRequestInterface $request): Response
    {
        if (!$this->isAllowed($request->getHeaderLine('Origin'))) {
            return self::refuse(403, 'This website is not in "origins"');
        }
        $query = $request->getQueryParams();
        if (($query['EIO'] ?? '') !== '4' || ($query['transport'] ?? '') !== 'websocket') {
            return self::refuse(400, 'Only WebSocket connections');
        }
        if (!(new RequestVerifier())->verifyAll($request)) {
            return new Response(426, ['Upgrade' => 'websocket', 'Sec-WebSocket-Version' => '13', 'Connection' => 'close']);
        }
        $ip = self::visitor($request);
        if ($ip !== '' && $this->countNew($ip) >= self::MAX_NEW) {
            return self::refuse(429, 'Too many connections');
        }
        $server = $request->getServerParams();
        $host = strpos($server['REMOTE_ADDR'], ':') === false ? $server['REMOTE_ADDR'] : "[{$server['REMOTE_ADDR']}]";
        $address = "tcp://$host:{$server['REMOTE_PORT']}";
        $tcp = $this->requests[$address] ?? null;
        if (!$tcp) {
            return self::refuse(400, 'The connection is already closed');
        }
        unset($this->requests[$address]);
        $in = new ThroughStream();
        $out = new ThroughStream();
        $connection = new Connection($this, $in, $out, $tcp, $ip);
        $this->connections[spl_object_id($connection)] = $connection;
        $this->loop->futureTick(fn () => $connection->open()); // after the answer is sent
        return new Response(101, [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => base64_encode(sha1($request->getHeaderLine('Sec-WebSocket-Key') . self::WEBSOCKET_ID, true)),
        ], new CompositeStream($out, $in));
    }

    private static function refuse(int $status, string $text): Response
    {
        return new Response($status, ['Content-Type' => 'text/plain', 'Connection' => 'close'], $text);
    }

    private function isAllowed(string $origin): bool
    {
        if ($origin === '' || Config::allowsOrigin($this->config, $origin)) {
            return true; // without an origin it is not a browser
        }
        if (!isset($this->refusedOrigins[$origin]) && count($this->refusedOrigins) < 20) {
            $this->refusedOrigins[$origin] = true;
            ($this->log)('sait/rtc: refused a connection from ' . json_encode($origin, JSON_UNESCAPED_SLASHES)
                . '. If this is your website, add it to "origins".');
        }
        return false;
    }

    /** The IP address of the browser. Empty when a proxy does not tell it. */
    private static function visitor(ServerRequestInterface $request): string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $ip;
        }
        // From this computer or network: a proxy adds the real address at the end
        $list = explode(',', $request->getHeaderLine('X-Forwarded-For'));
        return trim(end($list));
    }

    private function countNew(string $ip): int
    {
        return count(array_filter($this->connections, fn (Connection $other) => !$other->sockets && $other->ip === $ip));
    }

    /** A message from the website, sent by Rtc::notify() and others */
    private function api(string $signature, string $body): Response
    {
        if (isset($this->usedSignatures[$signature]) || !$this->signer->checkRequest($signature, $body)) {
            return self::refuse(403, 'Wrong signature');
        }
        $this->usedSignatures[$signature] = Signer::now();
        $message = json_decode($body, true);
        $userId = (string) $message['user'];
        // Tokens have the time of the website too, so a different clock on this computer does not matter
        $time = (int) explode('.', $signature)[0];
        switch ($message['action']) {
            case 'notify':
                foreach ($this->spaces as $space) {
                    $space->toUser($userId, 'notification', $message['data']);
                }
                break;
            case 'disconnect':
                $this->changed[$userId]['disconnected'] = $time;
                foreach ($this->spaces as $space) {
                    foreach ($space->of($userId) as $socket) {
                        $socket->connection->close();
                    }
                }
                break;
            case 'contacts':
                $contacts = self::index($message['contacts']);
                $this->changed[$userId]['contacts'] = $contacts;
                $this->changed[$userId]['contactsTime'] = $time;
                foreach ($this->spaces as $space) {
                    foreach ($space->of($userId) as $socket) {
                        $socket->contacts = $contacts;
                    }
                    $this->planUsers($space);
                }
                break;
        }
        return new Response(204, ['Connection' => 'close']);
    }

    /** Many changes at the same time are sent together */
    private function planUsers(Space $space): void
    {
        if ($space->updatePlanned) {
            return;
        }
        $space->updatePlanned = true;
        $this->loop->addTimer(0.1, function () use ($space) {
            $space->updatePlanned = false;
            $space->sendUsers();
        });
    }

    private function check(): void
    {
        $now = microtime(true);
        $recheck = (int) $this->config['recheck_login'];
        foreach ($this->connections as $connection) {
            foreach ($recheck ? $connection->sockets : [] as $socket) {
                if ($now - $socket->loginTime > $recheck) {
                    foreach ($connection->sockets as $expired) {
                        $expired->emit('login-expired'); // the browser asks the website for a new token
                    }
                    $connection->close();
                    break;
                }
            }
            $connection->check($now);
        }
        // After this time the old tokens do not work anymore
        $old = Signer::now() - Signer::TOKEN_TIME * 2000;
        $this->usedSignatures = array_filter($this->usedSignatures, fn (int $time) => $time > $old);
        $this->usedTokens = array_filter($this->usedTokens, fn (int $end) => $end > Signer::now());
        $this->changed = array_filter(
            $this->changed,
            fn (array $change) => max($change['disconnected'] ?? 0, $change['contactsTime'] ?? 0) > $old
        );
    }

    private static function index(?array $ids): ?array
    {
        return $ids === null ? null : array_fill_keys($ids, true);
    }
}

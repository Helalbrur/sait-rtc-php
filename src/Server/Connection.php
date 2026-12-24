<?php

namespace Sait\Rtc\Server;

use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\Socket\ConnectionInterface;
use React\Stream\ThroughStream;

/**
 * One WebSocket of one browser tab. It speaks the Socket.IO protocol (version 5, only over WebSocket),
 * so the browser can use the normal socket.io-client. Voice, video and chat can share one connection.
 */
final class Connection
{
    public const MAX_MESSAGE = 512 * 1024; // the browser sends files in pieces of 256 KB
    private const PING_EVERY = 25;
    private const PING_TIMEOUT = 20;
    private const LOGIN_TIME = 10;   // seconds to log in after connecting
    private const MAX_REFUSED = 5;   // refused logins before the connection is closed

    /** @var Socket[] by feature */
    public array $sockets = [];
    public bool $closed = false;
    public ConnectionInterface $tcp;
    public bool $tcpClosed = false;
    public string $ip;
    public int $waiting = 0; // bytes that the browser did not read yet

    private Server $server;
    private ThroughStream $out;
    private MessageBuffer $buffer;
    private ?array $partial = null; // a message that waits for its bytes
    private int $refused = 0;
    private float $opened;
    private float $lastPing;
    private float $lastPong;

    public function __construct(Server $server, ThroughStream $in, ThroughStream $out, ConnectionInterface $tcp, string $ip)
    {
        $this->server = $server;
        $this->tcp = $tcp;
        $this->ip = $ip;
        $tcp->on('close', function () {
            $this->tcpClosed = true;
        });
        $this->out = $out;
        $this->opened = $this->lastPing = $this->lastPong = microtime(true);
        $this->buffer = new MessageBuffer(
            new CloseFrameChecker(),
            fn (MessageInterface $message) => $this->closed || $this->receive($message),
            fn (FrameInterface $frame) => $this->control($frame),
            true,
            null,
            self::MAX_MESSAGE,
            self::MAX_MESSAGE
        );
        $in->on('data', fn ($data) => $this->closed || $this->buffer->onData($data));
        $in->on('close', fn () => $this->gone());
        $out->on('close', fn () => $this->gone());
        $out->on('drain', function () {
            $this->waiting = 0;
        });
    }

    public function open(): void
    {
        $this->send('0' . json_encode([
            'sid' => bin2hex(random_bytes(10)),
            'upgrades' => [],
            'pingInterval' => self::PING_EVERY * 1000,
            'pingTimeout' => self::PING_TIMEOUT * 1000,
            'maxPayload' => self::MAX_MESSAGE,
        ]));
    }

    public function send(string $data, int $type = Frame::OP_TEXT): void
    {
        if ($this->closed) {
            return;
        }
        $bytes = (new Frame($data, true, $type))->getContents();
        if (!$this->out->write($bytes)) {
            $this->waiting += strlen($bytes);
            if ($this->server->isTooSlow($this)) {
                $this->gone();
            }
        }
    }

    public function close(): void
    {
        foreach ($this->sockets as $feature => $socket) {
            $this->send("41/$feature,");
        }
        $this->send(pack('n', Frame::CLOSE_NORMAL), Frame::OP_CLOSE);
        $this->gone();
    }

    /** Called every few seconds: keeps the connection alive, and closes it when the browser is gone */
    public function check(float $now): void
    {
        $isDead = $now - $this->lastPong > self::PING_EVERY + self::PING_TIMEOUT;
        if ($isDead || (!$this->sockets && $now - $this->opened > self::LOGIN_TIME)) {
            $this->close();
        } elseif ($now - $this->lastPing >= self::PING_EVERY) {
            $this->lastPing = $now;
            $this->send('2');
        }
    }

    private function gone(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->out->end();
        $sockets = $this->sockets;
        $this->sockets = [];
        foreach ($sockets as $socket) {
            $this->server->leave($socket);
        }
        $this->server->forget($this);
    }

    private function control(FrameInterface $frame): void
    {
        if ($frame->getOpcode() === Frame::OP_CLOSE) {
            $this->send($frame->getPayload(), Frame::OP_CLOSE);
            $this->gone();
        } elseif ($frame->getOpcode() === Frame::OP_PING) {
            $this->send($frame->getPayload(), Frame::OP_PONG);
        }
    }

    private function receive(MessageInterface $message): void
    {
        $data = $message->getPayload();
        if ($message->isBinary()) {
            $this->receiveBytes($data);
        } elseif ($data === '3') {
            $this->lastPong = microtime(true);
        } elseif ($this->partial || ($data[0] ?? '') !== '4' || !$this->receivePacket(substr($data, 1))) {
            $this->close(); // a normal browser never sends this
        }
    }

    /** Returns false when the message is not valid */
    private function receivePacket(string $packet): bool
    {
        // type, number of byte parts, feature, answer number, JSON
        if (!preg_match('~^([0-6])(?:(\d{1,2})-)?(?:/([a-z]{0,20}),?)?(\d{1,15})?~', $packet, $parts)) {
            return false;
        }
        $json = substr($packet, strlen($parts[0]));
        $data = $json === '' ? null : json_decode($json, true, 64);
        $feature = $parts[3] ?? '';
        $id = ($parts[4] ?? '') === '' ? null : (int) $parts[4];

        if ($parts[1] === '0') {
            return $this->connect($feature, is_array($data) ? $data : []);
        }
        $socket = $this->sockets[$feature] ?? null;
        if (!$socket) {
            return $parts[1] !== '5'; // it was closed a moment ago
        }
        switch ($parts[1]) {
            case '1':
                unset($this->sockets[$feature]);
                $this->server->leave($socket);
                return true;
            case '2':
                return is_array($data) && $this->event($socket, $data, $id);
            case '3':
                $socket->answered($id);
                return true;
            case '5':
                if (!is_array($data) || $parts[2] !== '1') {
                    return false; // the browser code sends one part of bytes at most
                }
                $this->partial = [$socket, $data, $id];
                return true;
        }
        return false;
    }

    private function receiveBytes(string $bytes): void
    {
        if (!$this->partial) {
            $this->close();
            return;
        }
        [$socket, $data, $id] = $this->partial;
        $this->partial = null;
        foreach ($data as $i => $value) {
            if (is_array($value) && ($value['_placeholder'] ?? null) === true) {
                $data[$i] = new Binary($bytes);
            }
        }
        if (!$this->event($socket, $data, $id)) {
            $this->close();
        }
    }

    private function event(Socket $socket, array $data, ?int $id): bool
    {
        $data = array_values($data);
        $event = array_shift($data);
        if (!is_string($event)) {
            return false;
        }
        $this->server->receive($socket, $event, $data, $id);
        return true;
    }

    private function connect(string $feature, array $auth): bool
    {
        if (isset($this->sockets[$feature])) {
            return false;
        }
        $result = $this->server->login($this, $feature, $auth);
        if (is_string($result)) {
            $this->send("44/$feature," . json_encode(['message' => $result]));
            return ++$this->refused < self::MAX_REFUSED;
        }
        $this->refused = 0;
        $this->sockets[$feature] = $result;
        $this->send("40/$feature," . json_encode(['sid' => $result->id]));
        $this->server->join($result);
        return true;
    }
}

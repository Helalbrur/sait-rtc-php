<?php

namespace Sait\Rtc;

/**
 * For your website: logs users in to the realtime server and sends it messages.
 *
 *     $rtc = new Sait\Rtc\Rtc(require 'rtc.php');
 */
class Rtc
{
    private array $config;
    private Signer $signer;

    public function __construct(array $config)
    {
        $this->config = Config::read($config);
        $this->signer = new Signer($this->config['secret']);
    }

    /**
     * A login for one user. It works once, within two minutes.
     *
     * @param int|string $id
     * @param array|null $contacts ids of the people this user may see, call and message. null: everyone
     */
    public function token($id, string $name, ?array $contacts = null): string
    {
        return $this->signer->token([
            'id' => (string) $id,
            'name' => $name,
            'contacts' => $contacts === null ? null : self::ids($contacts),
        ]);
    }

    /**
     * Answers the browser with a token, for a page like rtc-token.php. Use null for a visitor who is not logged in.
     *
     * @param int|string|null $id
     */
    public function sendToken($id, string $name = '', ?array $contacts = null): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if ($id === null || $id === '') {
            http_response_code(401);
            echo '{"error":"unauthorized"}';
            return;
        }
        echo json_encode(['token' => $this->token($id, $name, $contacts)]);
    }

    /**
     * The script tags for your page
     *
     * @param string $tokenUrl the page that calls sendToken()
     * @param string|null $nonce only for a website with a Content-Security-Policy
     */
    public function scripts(string $tokenUrl, ?string $nonce = null): string
    {
        $nonce = (string) $nonce === '' ? '' : ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES) . '"';
        $file = htmlspecialchars($this->config['url'] . '/realtime/client.js?v=' . self::clientVersion(), ENT_QUOTES);
        $setup = json_encode(
            ['url' => $this->config['url'], 'auth' => $tokenUrl],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        return "<script src=\"$file\"$nonce></script>\n<script$nonce>Realtime.setup($setup)</script>\n";
    }

    /**
     * Sends your own data to one user. In the browser: on('notification', (data) => ...)
     *
     * @param int|string $userId
     * @param mixed $data
     * @return bool false when the realtime server could not be reached
     */
    public function notify($userId, $data): bool
    {
        return $this->send(['action' => 'notify', 'user' => (string) $userId, 'data' => $data]);
    }

    /**
     * Call this when someone logs out or is blocked. Also ends their call.
     *
     * @param int|string $userId
     */
    public function disconnect($userId): bool
    {
        return $this->send(['action' => 'disconnect', 'user' => (string) $userId]);
    }

    /**
     * Call this when the contacts of a user change while they are online
     *
     * @param int|string $userId
     * @param array|null $contacts null: everyone
     */
    public function setContacts($userId, ?array $contacts): bool
    {
        return $this->send([
            'action' => 'contacts',
            'user' => (string) $userId,
            'contacts' => $contacts === null ? null : self::ids($contacts),
        ]);
    }

    public static function clientFile(): string
    {
        return __DIR__ . '/../dist/realtime.js';
    }

    public static function clientVersion(): string
    {
        return substr((string) md5_file(self::clientFile()), 0, 10);
    }

    private static function ids(array $ids): array
    {
        return array_values(array_map('strval', $ids));
    }

    private function send(array $message): bool
    {
        $body = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $request = curl_init($this->config['api_url'] . '/rtc-api');
        curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Rtc-Signature: ' . $this->signer->request($body), 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
        ]);
        curl_exec($request);
        return curl_getinfo($request, CURLINFO_HTTP_CODE) === 204;
    }
}

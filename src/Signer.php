<?php

namespace Sait\Rtc;

/** Signs what the website tells the realtime server, so nobody else can. */
final class Signer
{
    public const TOKEN_TIME = 120; // seconds. A browser asks for a new token each time it connects

    private string $secret;

    public function __construct(string $secret)
    {
        $this->secret = $secret;
    }

    public static function now(): int
    {
        return (int) (microtime(true) * 1000);
    }

    public function token(array $claims): string
    {
        $now = self::now();
        $claims += ['jti' => bin2hex(random_bytes(8)), 'iat' => $now, 'exp' => $now + self::TOKEN_TIME * 1000];
        $body = self::encode(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        return $body . '.' . self::encode($this->sign('token', $body));
    }

    /** The claims of a valid token, or null */
    public function readToken($token): ?array
    {
        if (!is_string($token) || substr_count($token, '.') !== 1) {
            return null;
        }
        [$body, $signature] = explode('.', $token);
        if (!hash_equals(self::encode($this->sign('token', $body)), $signature)) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        return is_array($claims) && ($claims['exp'] ?? 0) > self::now() ? $claims : null;
    }

    /** For a request from the website to the realtime server */
    public function request(string $body): string
    {
        $head = self::now() . '.' . bin2hex(random_bytes(8));
        return $head . '.' . self::encode($this->sign('api', $head . '.' . $body));
    }

    public function checkRequest(string $header, string $body): bool
    {
        $parts = explode('.', $header);
        if (count($parts) !== 3) {
            return false;
        }
        $isRecent = abs(self::now() - (int) $parts[0]) < self::TOKEN_TIME * 1000;
        return hash_equals(self::encode($this->sign('api', "$parts[0].$parts[1].$body")), $parts[2]) && $isRecent;
    }

    private function sign(string $use, string $text): string
    {
        return hash_hmac('sha256', "sait-rtc:$use:$text", $this->secret, true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

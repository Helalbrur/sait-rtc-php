<?php

namespace Sait\Rtc;

use InvalidArgumentException;

/** All settings with their normal values. Used by your website and by the realtime server. */
final class Config
{
    public const DEFAULTS = [
        'secret' => '',                       // the same for the website and the realtime server
        'url' => 'http://localhost:6001',     // the address that browsers use for the realtime server
        'host' => '127.0.0.1',                // where the server listens. Use 0.0.0.0 to reach it from other computers
        'port' => 6001,
        'api_url' => '',                      // the address that your PHP code uses. Empty: http://127.0.0.1:port
        'features' => ['voice', 'video', 'chat'],
        'origins' => [],                      // websites that may connect, like https://example.com. Empty: the website in "url", on any port. '*': all
        'one_way_contacts' => false,
        'max_participants' => 8,
        'max_file_size' => 25 * 1024 * 1024,
        'ring_timeout' => 30,                 // seconds
        'rate_limit' => true,
        'recheck_login' => 0,                 // seconds. 0: off
        'max_connections' => 0,               // 0: as many as this PHP can handle
        'relay_only' => false,
        'stun_url' => '',
        'turn_url' => '',
        'turn_username' => '',
        'turn_credential' => '',
        'turn_secret' => '',
    ];

    public static function read(array $config): array
    {
        $unknown = array_diff_key($config, self::DEFAULTS, ['middleware' => 1, 'token_path' => 1]);
        if ($unknown) {
            throw new InvalidArgumentException('sait/rtc: unknown setting: ' . implode(', ', array_keys($unknown)));
        }
        $config += self::DEFAULTS;
        foreach (['features', 'origins'] as $key) {
            if (is_string($config[$key])) {
                $config[$key] = self::split($config[$key]);
            }
        }
        if (strlen((string) $config['secret']) < 32) {
            throw new InvalidArgumentException('sait/rtc: "secret" must have at least 32 characters. '
                . 'Make one with "vendor/bin/sait-rtc secret", or "php artisan rtc:install" in Laravel');
        }
        $wrong = array_diff($config['features'], self::DEFAULTS['features']);
        if ($wrong || !$config['features']) {
            throw new InvalidArgumentException('sait/rtc: "features" can have voice, video and chat');
        }
        if ($config['turn_url'] && !$config['turn_secret'] && !($config['turn_username'] && $config['turn_credential'])) {
            throw new InvalidArgumentException('sait/rtc: "turn_url" also needs "turn_secret", or "turn_username" and "turn_credential"');
        }
        if ($config['relay_only'] && !$config['turn_url']) {
            throw new InvalidArgumentException('sait/rtc: "relay_only" needs a TURN server: set "turn_url"');
        }
        if (!preg_match('~^https?://[^/]~i', (string) $config['url']) || !parse_url((string) $config['url'], PHP_URL_HOST)) {
            throw new InvalidArgumentException('sait/rtc: "url" must be a full address, like https://example.com');
        }
        $config['url'] = rtrim((string) $config['url'], '/');
        $config['api_url'] = rtrim((string) $config['api_url'], '/') ?: 'http://127.0.0.1:' . (int) $config['port'];
        return $config;
    }

    /** May this website connect? */
    public static function allowsOrigin(array $config, string $origin): bool
    {
        if ($config['origins']) {
            return in_array($origin, $config['origins'], true) || in_array('*', $config['origins'], true);
        }
        $url = parse_url(strtolower($config['url']));
        $from = parse_url($origin) ?: [];
        // While developing, your page may be on localhost, 127.0.0.1 or a name like my-app.test
        return in_array($url['host'], ['localhost', '127.0.0.1', '[::1]'], true)
            || ($url['host'] === ($from['host'] ?? '') && ($url['scheme'] ?? '') === ($from['scheme'] ?? ''));
    }

    public static function split(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
    }
}

<?php

namespace Sait\Rtc\Server;

use Sait\Rtc\Config;

/** The STUN and TURN servers for one user */
final class Ice
{
    public static function servers(array $config, string $userId): array
    {
        $servers = [['urls' => Config::split($config['stun_url'] ?: 'stun:stun.l.google.com:19302')]];
        $turn = Config::split((string) $config['turn_url']);
        if ($turn && $config['turn_secret']) {
            // Temporary login, valid for 24 hours (coturn "use-auth-secret")
            $name = (time() + 86400) . ":$userId";
            $password = base64_encode(hash_hmac('sha1', $name, $config['turn_secret'], true));
            $servers[] = ['urls' => $turn, 'username' => $name, 'credential' => $password];
        } elseif ($turn) {
            $servers[] = ['urls' => $turn, 'username' => $config['turn_username'], 'credential' => $config['turn_credential']];
        }
        return $servers;
    }
}

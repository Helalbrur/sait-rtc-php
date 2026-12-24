<?php

namespace Sait\Rtc\Server;

/** Checks the WebRTC data that one browser sends to another */
final class Signal
{
    private const MAX_SDP = 100000; // a normal one is below 20000
    private const MAX_CANDIDATE = 2000;

    /** Returns a clean copy, or null when it is not valid */
    public static function clean($data): ?array
    {
        $data = is_array($data) ? $data : [];
        $description = $data['description'] ?? null;
        $candidate = $data['candidate'] ?? null;
        $media = $data['media'] ?? null;
        if (is_array($description)) {
            $type = $description['type'] ?? null;
            $sdp = $description['sdp'] ?? null;
            $valid = in_array($type, ['offer', 'answer'], true) && self::isText($sdp, self::MAX_SDP);
            return $valid ? ['description' => ['type' => $type, 'sdp' => $sdp]] : null;
        }
        if (is_array($candidate)) {
            $clean = [
                'candidate' => $candidate['candidate'] ?? null,
                'sdpMid' => $candidate['sdpMid'] ?? null,
                'sdpMLineIndex' => $candidate['sdpMLineIndex'] ?? null,
                'usernameFragment' => $candidate['usernameFragment'] ?? null,
            ];
            $valid = self::isText($clean['candidate'], self::MAX_CANDIDATE)
                && ($clean['sdpMid'] === null || self::isText($clean['sdpMid'], 100))
                && ($clean['sdpMLineIndex'] === null || is_int($clean['sdpMLineIndex']))
                && ($clean['usernameFragment'] === null || self::isText($clean['usernameFragment'], 300));
            return $valid ? ['candidate' => $clean] : null;
        }
        if (is_array($media)) {
            $clean = [];
            foreach (['audio', 'video', 'screen', 'recording'] as $key) {
                $clean[$key] = !empty($media[$key]);
            }
            return ['media' => $clean];
        }
        return null;
    }

    private static function isText($value, int $max): bool
    {
        return is_string($value) && strlen($value) <= $max;
    }
}

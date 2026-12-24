<?php

namespace Sait\Rtc\Server;

/**
 * How often one user may send each message, in 10 seconds, over all their connections.
 * Normal use stays far below this. Pieces of a file are not counted here: see Chat.
 */
final class Limits
{
    public const PERIOD = 10;
    public const MAX_CONNECTIONS = 20; // of one user, for each feature
    public const FLOOD = 10; // this many times over a limit closes the connection

    private const OTHER = 200;
    private const EVENTS = [
        'call' => 20, 'invite' => 20, 'create-meeting' => 20, 'join-meeting' => 20, 'ice-servers' => 60,
        'message' => 100, 'typing' => 60, 'file-start' => 300, 'file-chunk' => INF, 'signal' => 1000, 'connect' => 60,
    ];

    private array $counts = [];

    /** Counts one message. Returns how many times the limit is used: above 1 is too much. */
    public function use(string $userId, string $event): float
    {
        $name = isset(self::EVENTS[$event]) ? $event : 'other';
        $key = "$name $userId";
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        return $this->counts[$key] / (self::EVENTS[$name] ?? self::OTHER);
    }

    public function clear(): void
    {
        $this->counts = [];
    }
}

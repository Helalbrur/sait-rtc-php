<?php

namespace Sait\Rtc\Server;

use React\EventLoop\TimerInterface;

/** One call or meeting */
final class Room
{
    public string $id;
    public Space $space;
    public string $type; // call or meeting
    public ?string $code = null; // of a meeting
    public ?string $owner = null;
    /** @var Socket[] by socket id */
    public array $members = [];
    /** @var array[] by user id, each with user and timer */
    public array $ringing = [];
    public ?TimerInterface $emptyTimer = null;

    public function __construct(Space $space, string $type)
    {
        $this->id = bin2hex(random_bytes(16));
        $this->space = $space;
        $this->type = $type;
    }

    public function send(string $event, array $data): void
    {
        foreach ($this->members as $socket) {
            $socket->emit($event, $data);
        }
    }

    public function state(): array
    {
        $members = [];
        foreach ($this->members as $socket) {
            $members[] = ['id' => $socket->id, 'user' => $socket->user];
        }
        $state = ['callId' => $this->id, 'type' => $this->type, 'members' => $members, 'ringing' => array_column($this->ringing, 'user')];
        return $this->code ? $state + ['code' => $this->code] : $state;
    }
}

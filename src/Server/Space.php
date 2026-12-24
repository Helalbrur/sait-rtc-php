<?php

namespace Sait\Rtc\Server;

/** Everyone who is connected to one feature: voice, video or chat */
final class Space
{
    public string $feature;
    /** @var Socket[] by socket id */
    public array $sockets = [];
    public bool $updatePlanned = false;

    /** @var Socket[][] by user id */
    private array $users = [];
    private bool $oneWay;

    public function __construct(string $feature, bool $oneWay)
    {
        $this->feature = $feature;
        $this->oneWay = $oneWay;
    }

    public function add(Socket $socket): void
    {
        $this->sockets[$socket->id] = $socket;
        $this->users[$socket->user['id']][$socket->id] = $socket;
    }

    public function remove(Socket $socket): void
    {
        $userId = $socket->user['id'];
        unset($this->sockets[$socket->id], $this->users[$userId][$socket->id]);
        if (empty($this->users[$userId])) {
            unset($this->users[$userId]);
        }
    }

    /** @return Socket[] all tabs of one user */
    public function of(string $userId): array
    {
        return $this->users[$userId] ?? [];
    }

    public function toUser(string $userId, string $event, ...$data): void
    {
        foreach ($this->of($userId) as $socket) {
            $socket->emit($event, ...$data);
        }
    }

    /**
     * Without contacts, everyone may contact everyone. With them, both people must have each other in their list.
     * With one_way_contacts, only the list of the sender counts.
     */
    public function mayContact(Socket $socket, string $userId): bool
    {
        if ($socket->contacts !== null && !isset($socket->contacts[$userId])) {
            return false;
        }
        if ($this->oneWay) {
            return true;
        }
        $others = $this->of($userId);
        foreach ($others as $other) {
            if ($other->contacts !== null && !isset($other->contacts[$socket->user['id']])) {
                return false;
            }
        }
        return (bool) $others;
    }

    /** Tells everyone who is online. Everyone sees only the people they may contact. */
    public function sendUsers(): void
    {
        $everyone = [];
        $isLimited = false;
        foreach ($this->users as $sockets) {
            $socket = reset($sockets);
            $everyone[] = $socket->user;
        }
        foreach ($this->sockets as $socket) {
            $isLimited = $isLimited || $socket->contacts !== null;
        }
        $all = $isLimited ? '' : Socket::encode(['users', $everyone]);
        foreach ($this->sockets as $socket) {
            $socket->sendEncoded($isLimited ? Socket::encode(['users', $this->visible($socket)]) : $all);
        }
    }

    private function visible(Socket $socket): array
    {
        $users = [];
        foreach ($socket->contacts === null ? $this->users : array_intersect_key($this->users, $socket->contacts) as $id => $sockets) {
            if ($this->mayContact($socket, (string) $id)) {
                $users[] = reset($sockets)->user;
            }
        }
        return $users;
    }
}

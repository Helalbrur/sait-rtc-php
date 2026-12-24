<?php

namespace Sait\Rtc\Server;

use React\EventLoop\LoopInterface;

/**
 * Who is in which call or meeting. Voice and video share one Calls object,
 * so a person in a voice call is also busy for video calls.
 */
final class Calls
{
    private const KEEP_EMPTY_MEETING = 600; // seconds, so people can come back after a page reload
    private const MAX_EMPTY_MEETINGS = 5; // of one user

    private LoopInterface $loop;
    private array $config;
    /** @var Room[] by id */
    private array $rooms = [];

    public function __construct(LoopInterface $loop, array $config)
    {
        $this->loop = $loop;
        $this->config = $config;
    }

    /** Handles one message. The result is the answer for the browser. */
    public function receive(Socket $socket, string $event, array $data): ?array
    {
        $data = array_map(fn ($value) => $value instanceof Binary ? null : $value, $data); // calls use no bytes
        $first = $data[0] ?? null;
        switch ($event) {
            case 'ice-servers':
                return [
                    'iceServers' => Ice::servers($this->config, $socket->user['id']),
                    'relayOnly' => (bool) $this->config['relay_only'],
                ];
            case 'call':
                return $this->call($socket, $first);
            case 'invite':
                return $this->invite($socket, $first, $data[1] ?? null);
            case 'accept':
                return $this->accept($socket, $first);
            case 'create-meeting':
                return $this->createMeeting($socket);
            case 'join-meeting':
                return $this->joinMeeting($socket, $first);
            case 'signal':
                $this->signal($socket, $first);
                return null;
            case 'leave':
                $this->hangUp($socket, $first, ($data[1] ?? null) === 'failed');
                return null;
        }
        return null;
    }

    public function disconnected(Socket $socket): void
    {
        $userId = $socket->user['id'];
        $isOnline = (bool) $socket->space->of($userId);
        foreach ($this->rooms as $room) {
            if ($room->space !== $socket->space) {
                continue;
            }
            if (isset($room->members[$socket->id])) {
                $this->leave($room, $socket, 'disconnected');
            } elseif (!$isOnline && isset($room->ringing[$userId])) {
                $this->notAnswered($room, $userId, 'disconnected');
            }
        }
    }

    /** Starts a call with one or more people */
    private function call(Socket $socket, $userIds): array
    {
        if ($this->isBusy($socket->user['id'])) {
            return ['error' => 'already-in-call'];
        }
        $room = $this->create($socket, 'call');
        $failed = $this->ring($room, $socket, $userIds);
        if (!$room->ringing) {
            unset($this->rooms[$room->id]);
            return ['error' => $failed[0]['reason'] ?? 'unavailable'];
        }
        return $this->joined($room, $failed);
    }

    /** Adds people to the current call or meeting */
    private function invite(Socket $socket, $callId, $userIds): array
    {
        $room = $this->room($socket, $callId);
        if (!$room || !isset($room->members[$socket->id])) {
            return ['error' => 'failed'];
        }
        $failed = $this->ring($room, $socket, $userIds);
        $room->send('state', $room->state());
        return ['failed' => $failed];
    }

    private function accept(Socket $socket, $callId): array
    {
        $userId = $socket->user['id'];
        $room = $this->room($socket, $callId);
        if (!$room || !isset($room->ringing[$userId])) {
            return ['error' => 'hangup'];
        }
        $this->stopRinging($room, $userId);
        // Stop ringing in the user's other tabs
        foreach ($socket->space->of($userId) as $tab) {
            if ($tab !== $socket) {
                $tab->emit('ended', ['callId' => $room->id, 'reason' => 'answered-elsewhere']);
            }
        }
        $room->members[$socket->id] = $socket;
        return $this->joined($room);
    }

    private function createMeeting(Socket $socket): array
    {
        $userId = $socket->user['id'];
        if ($this->isBusy($userId)) {
            return ['error' => 'already-in-call'];
        }
        $this->removeOldMeetings($userId);
        $room = $this->create($socket, 'meeting');
        $room->code = self::meetingCode();
        $room->owner = $userId;
        return $this->joined($room);
    }

    private function joinMeeting(Socket $socket, $code): array
    {
        $found = null;
        foreach ($this->rooms as $room) {
            if ($room->space === $socket->space && $room->code !== null && $room->code === $code) {
                $found = $room;
            }
        }
        if (!$found) {
            return ['error' => 'no-meeting'];
        }
        if ($this->isBusy($socket->user['id'])) {
            return ['error' => 'already-in-call'];
        }
        if ($this->isFull($found)) {
            return ['error' => 'full'];
        }
        $this->keep($found);
        $found->members[$socket->id] = $socket;
        return $this->joined($found);
    }

    /** Passes WebRTC data to one other person in the same call */
    private function signal(Socket $socket, $message): void
    {
        $message = is_array($message) ? $message : [];
        $room = $this->room($socket, $message['callId'] ?? null);
        $to = $message['to'] ?? null;
        if (!$room || !is_string($to) || !isset($room->members[$socket->id], $room->members[$to])) {
            return;
        }
        $signal = Signal::clean($message['data'] ?? null);
        if ($signal) {
            $room->members[$to]->emit('signal', ['callId' => $room->id, 'from' => $socket->id, 'data' => $signal]);
        }
    }

    /** Hangs up, or refuses an incoming call */
    private function hangUp(Socket $socket, $callId, bool $isFailed): void
    {
        $room = $this->room($socket, $callId);
        if (!$room) {
            return;
        }
        if (isset($room->members[$socket->id])) {
            $this->leave($room, $socket, $isFailed ? 'failed' : 'hangup');
        } elseif (isset($room->ringing[$socket->user['id']])) {
            $this->notAnswered($room, $socket->user['id'], $isFailed ? 'failed' : 'rejected');
        }
    }

    /** The room with this id, when it is of the same feature */
    private function room(Socket $socket, $id): ?Room
    {
        $room = is_string($id) ? ($this->rooms[$id] ?? null) : null;
        return $room && $room->space === $socket->space ? $room : null;
    }

    private function create(Socket $socket, string $type): Room
    {
        $room = new Room($socket->space, $type);
        $room->members[$socket->id] = $socket;
        return $this->rooms[$room->id] = $room;
    }

    private static function meetingCode(): string
    {
        $letters = '';
        for ($i = 0; $i < 10; $i++) {
            $letters .= chr(random_int(97, 122));
        }
        return substr($letters, 0, 3) . '-' . substr($letters, 3, 4) . '-' . substr($letters, 7);
    }

    private function removeOldMeetings(string $userId): void
    {
        $empty = array_filter($this->rooms, fn (Room $room) => $room->owner === $userId && !$room->members);
        foreach (array_slice($empty, 0, max(0, count($empty) - self::MAX_EMPTY_MEETINGS + 1)) as $room) {
            $this->keep($room);
            unset($this->rooms[$room->id]);
        }
    }

    /** Stops the timer that removes an empty meeting */
    private function keep(Room $room): void
    {
        if ($room->emptyTimer) {
            $this->loop->cancelTimer($room->emptyTimer);
            $room->emptyTimer = null;
        }
    }

    private function isBusy(string $userId): bool
    {
        foreach ($this->rooms as $room) {
            if (isset($room->ringing[$userId])) {
                return true;
            }
            foreach ($room->members as $member) {
                if ($member->user['id'] === $userId) {
                    return true;
                }
            }
        }
        return false;
    }

    private function isFull(Room $room): bool
    {
        return count($room->members) + count($room->ringing) >= $this->config['max_participants'];
    }

    /** Rings people and returns those who could not be reached */
    private function ring(Room $room, Socket $socket, $userIds): array
    {
        $from = $socket->user;
        $failed = [];
        $ids = array_filter(is_array($userIds) ? array_slice($userIds, 0, 100) : [], 'is_string');
        foreach (array_unique($ids) as $userId) {
            $tabs = $room->space->mayContact($socket, $userId) ? $room->space->of($userId) : [];
            $user = $tabs ? reset($tabs)->user : null;
            $reason = null;
            if (!$user || $userId === $from['id']) {
                $reason = 'unavailable';
            } elseif ($this->isBusy($userId)) {
                $reason = 'busy';
            } elseif ($this->isFull($room)) {
                $reason = 'full';
            }
            if ($reason) {
                $failed[] = ['user' => $user ?: ['id' => $userId, 'name' => $userId], 'reason' => $reason];
                continue;
            }
            $timer = $this->loop->addTimer(
                $this->config['ring_timeout'],
                fn () => $this->notAnswered($room, $userId, 'no-answer')
            );
            $room->ringing[$userId] = ['user' => $user, 'timer' => $timer];
            $room->space->toUser($userId, 'incoming', [
                'callId' => $room->id, 'from' => $from, 'type' => $room->type, 'others' => count($room->members) - 1,
            ]);
        }
        return $failed;
    }

    private function stopRinging(Room $room, string $userId): void
    {
        $this->loop->cancelTimer($room->ringing[$userId]['timer']);
        unset($room->ringing[$userId]);
    }

    private function notAnswered(Room $room, string $userId, string $reason): void
    {
        $user = $room->ringing[$userId]['user'];
        $this->stopRinging($room, $userId);
        $room->space->toUser($userId, 'ended', ['callId' => $room->id, 'reason' => $reason]);
        $this->afterLeaving($room, $reason, $user);
    }

    private function leave(Room $room, Socket $socket, string $reason): void
    {
        unset($room->members[$socket->id]);
        $this->afterLeaving($room, $reason, $socket->user);
    }

    private function afterLeaving(Room $room, string $reason, array $user): void
    {
        if ($room->type === 'call' && (!$room->members || count($room->members) + count($room->ringing) < 2)) {
            $room->send('ended', ['callId' => $room->id, 'reason' => $reason]);
            $this->cancelRinging($room);
            unset($this->rooms[$room->id]);
            return;
        }
        if (!$room->members) {
            $this->cancelRinging($room);
            $this->keep($room);
            $room->emptyTimer = $this->loop->addTimer(self::KEEP_EMPTY_MEETING, function () use ($room) {
                unset($this->rooms[$room->id]);
            });
            return;
        }
        $room->send('left', ['callId' => $room->id, 'user' => $user, 'reason' => $reason]);
        $room->send('state', $room->state());
    }

    private function cancelRinging(Room $room): void
    {
        foreach (array_keys($room->ringing) as $userId) {
            $this->stopRinging($room, (string) $userId);
            $room->space->toUser((string) $userId, 'ended', ['callId' => $room->id, 'reason' => 'hangup']);
        }
    }

    /** The new member gets the state in the answer; everyone gets it as an event */
    private function joined(Room $room, array $failed = []): array
    {
        $room->send('state', $room->state());
        return ['state' => $room->state(), 'failed' => $failed];
    }
}

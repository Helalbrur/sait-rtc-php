<?php

namespace Sait\Rtc\Server;

use React\EventLoop\LoopInterface;
use Sait\Rtc\Signer;

/** Passes messages and files on. Nothing is saved on the server. */
final class Chat
{
    private const MAX_TEXT = 5000;
    private const MAX_TRANSFERS = 5; // files one connection can send at the same time
    private const MAX_REFUSED = 100; // wrong pieces of files before the connection is closed
    private const ANSWER_TIME = 15; // seconds
    // Characters that are invisible or turn text around, for example to make "exe" look like "jpg"
    private const HIDDEN = '/[\x{0}-\x{1f}\x{7f}-\x{9f}\x{200b}-\x{200f}\x{2028}-\x{202e}\x{2060}-\x{2069}\x{feff}]/u';

    private LoopInterface $loop;
    private int $maxFileSize;

    public function __construct(LoopInterface $loop, int $maxFileSize)
    {
        $this->loop = $loop;
        $this->maxFileSize = $maxFileSize;
    }

    /** Handles one message. $reply is null when the browser did not ask for an answer. */
    public function receive(Socket $socket, string $event, array $data, ?callable $reply): void
    {
        $first = $data[0] ?? null;
        $second = $data[1] ?? null;
        if ($event === 'message' && $reply) {
            $reply($this->message($socket, $first, $second));
        } elseif ($event === 'typing' && $this->canReach($socket, $first)) {
            $socket->space->toUser($first, 'typing', $socket->user['id']);
        } elseif ($event === 'file-start' && $reply) {
            $reply($this->startFile($socket, is_array($first) ? $first : []));
        } elseif ($event === 'file-chunk') {
            $this->passPiece($socket, $first, $second, $reply);
        } elseif ($event === 'file-cancel' && is_string($first)) {
            $this->cancel($socket, $first);
        }
    }

    public function disconnected(Socket $socket): void
    {
        foreach (array_keys($socket->transfers) as $id) {
            $this->cancel($socket, (string) $id);
        }
    }

    private function message(Socket $socket, $to, $text): array
    {
        if (!is_string($text) || preg_match('/^[\s\p{Z}]*$/u', $text)) {
            return ['error' => 'empty'];
        }
        if (mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            return ['error' => 'too-long'];
        }
        if (!$this->canReach($socket, $to)) {
            return ['error' => 'offline'];
        }
        $message = $this->newMessage($socket, $to, ['text' => $text]);
        foreach ($this->both($socket, $to) as $other) {
            $other->emit('message', $message);
        }
        return ['message' => $message];
    }

    private function startFile(Socket $socket, array $info): array
    {
        $size = $info['size'] ?? null;
        $to = $info['to'] ?? null;
        if (!is_int($size) || $size <= 0) {
            return ['error' => 'empty'];
        }
        if ($size > $this->maxFileSize) {
            return ['error' => 'too-large', 'max' => $this->maxFileSize];
        }
        if (count($socket->transfers) >= self::MAX_TRANSFERS) {
            return ['error' => 'too-many'];
        }
        if (!$this->canReach($socket, $to)) {
            return ['error' => 'offline'];
        }
        if (!is_string($info['name'] ?? null) || !is_string($info['type'] ?? null)) {
            return ['error' => 'failed'];
        }
        $file = ['name' => self::safeName($info['name']), 'type' => mb_substr($info['type'], 0, 100, 'UTF-8'), 'size' => $size];
        $message = $this->newMessage($socket, $to, ['file' => $file]);
        $socket->transfers[$message['id']] = ['to' => $to, 'left' => $size, 'busy' => false];
        foreach ($this->both($socket, $to) as $other) {
            $other->emit('file-start', $message);
        }
        return ['message' => $message];
    }

    private function passPiece(Socket $socket, $id, $piece, ?callable $reply): void
    {
        $transfer = is_string($id) ? ($socket->transfers[$id] ?? null) : null;
        // One piece at a time: the sender must wait for the answer
        if (!$reply || !$transfer || $transfer['busy'] || !$piece instanceof Binary || $piece->bytes === '') {
            if (++$socket->refused > self::MAX_REFUSED) {
                $socket->connection->close();
            } elseif ($reply) {
                $reply(['error' => 'failed']);
            }
            return;
        }
        $left = $transfer['left'] - strlen($piece->bytes);
        if ($left < 0 || !$this->canReach($socket, $transfer['to'])) {
            $this->cancel($socket, $id);
            $reply(['error' => 'failed']);
            return;
        }
        $socket->transfers[$id] = ['to' => $transfer['to'], 'left' => $left, 'busy' => true];

        // Wait for the receiver before accepting more, so memory use stays small
        $this->askAll($this->both($socket, $transfer['to']), 'file-chunk', [$id, $piece], function (bool $received) use ($socket, $id, $left, $reply) {
            if (!$received) {
                $this->cancel($socket, $id);
                $reply(['error' => 'failed']);
                return;
            }
            if (isset($socket->transfers[$id])) {
                $socket->transfers[$id]['busy'] = false;
                if ($left === 0) {
                    unset($socket->transfers[$id]);
                }
            }
            $reply(['ok' => true]);
        });
    }

    /** Calls $done(true) when all have answered or the time is over, and $done(false) when nobody answered */
    private function askAll(array $sockets, string $event, array $data, callable $done): void
    {
        $waiting = [];
        $answers = 0;
        $finished = false;
        $timer = null;
        $finish = function () use (&$finished, &$answers, &$timer, $done) {
            if (!$finished) {
                $finished = true;
                $this->loop->cancelTimer($timer);
                $done($answers > 0);
            }
        };
        $timer = $this->loop->addTimer(self::ANSWER_TIME, function () use (&$waiting, $finish) {
            $finish();
            foreach ($waiting as [$socket, $id]) {
                $socket->answered($id, false); // forget it
            }
        });
        foreach ($sockets as $socket) {
            $waiting[$socket->id] = [$socket, 0];
        }
        foreach ($sockets as $socket) {
            $id = $socket->ask($event, $data, function (bool $ok) use (&$waiting, &$answers, $socket, $finish) {
                $answers += $ok ? 1 : 0;
                unset($waiting[$socket->id]);
                if (!$waiting) {
                    $finish();
                }
            });
            if (isset($waiting[$socket->id])) {
                $waiting[$socket->id][1] = $id;
            }
        }
    }

    private function cancel(Socket $socket, string $id): void
    {
        $transfer = $socket->transfers[$id] ?? null;
        if (!$transfer) {
            return;
        }
        unset($socket->transfers[$id]);
        foreach ($this->both($socket, $transfer['to']) as $other) {
            $other->emit('file-cancel', $id);
        }
    }

    private function canReach(Socket $socket, $userId): bool
    {
        return is_string($userId) && $userId !== $socket->user['id']
            && $socket->space->of($userId) && $socket->space->mayContact($socket, $userId);
    }

    /** @return Socket[] the other person, plus my own other tabs */
    private function both(Socket $socket, string $userId): array
    {
        $sockets = $socket->space->of($userId) + $socket->space->of($socket->user['id']);
        unset($sockets[$socket->id]);
        return $sockets;
    }

    private function newMessage(Socket $socket, string $to, array $content): array
    {
        return ['id' => bin2hex(random_bytes(16)), 'from' => $socket->user, 'to' => $to] + $content + ['time' => Signer::now()];
    }

    private static function safeName(string $name): string
    {
        $name = str_replace(['/', '\\'], '_', (string) preg_replace(self::HIDDEN, '', $name));
        return mb_substr($name, 0, 255, 'UTF-8') ?: 'file';
    }
}

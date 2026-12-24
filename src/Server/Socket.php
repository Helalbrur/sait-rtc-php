<?php

namespace Sait\Rtc\Server;

use Ratchet\RFC6455\Messaging\Frame;

/** One user in one feature, on one connection */
final class Socket
{
    public string $id;
    public Space $space;
    public Connection $connection;
    public array $user; // id and name
    public ?array $contacts; // user id => true. null: everyone
    public float $loginTime;
    public array $transfers = []; // files this user is sending, see Chat
    public int $refused = 0;

    /** @var callable[] */
    private array $waiting = [];
    private int $lastAnswer = 0;

    public function __construct(Connection $connection, Space $space, array $user, ?array $contacts)
    {
        $this->id = bin2hex(random_bytes(10));
        $this->connection = $connection;
        $this->space = $space;
        $this->user = $user;
        $this->contacts = $contacts;
        $this->loginTime = microtime(true);
    }

    public function emit(string $event, ...$data): void
    {
        $this->write('2', array_merge([$event], $data), null);
    }

    /** Calls $done(bool $answered) once: when the browser answers, or when it takes too long */
    public function ask(string $event, array $data, callable $done): int
    {
        $id = ++$this->lastAnswer;
        $this->waiting[$id] = $done;
        $this->write('2', array_merge([$event], $data), $id);
        return $id;
    }

    public function answered(?int $id, bool $ok = true): void
    {
        $done = $id === null ? null : ($this->waiting[$id] ?? null);
        if (!$done) {
            return;
        }
        unset($this->waiting[$id]);
        $done($ok);
    }

    public function stopWaiting(): void
    {
        foreach (array_keys($this->waiting) as $id) {
            $this->answered($id, false);
        }
    }

    public function reply(int $id, array $data): void
    {
        $this->write('3', [$data ?: new \stdClass()], $id);
    }

    /** Sends text that encode() made, for the same message to many people */
    public function sendEncoded(string $json): void
    {
        $this->connection->send("42/{$this->space->feature},$json");
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function write(string $type, array $data, ?int $id): void
    {
        $bytes = null;
        foreach ($data as $i => $value) {
            if ($value instanceof Binary) {
                $bytes = $value->bytes;
                $data[$i] = ['_placeholder' => true, 'num' => 0];
            }
        }
        $head = $bytes === null ? $type : ($type === '2' ? '5' : '6') . '1-';
        $this->connection->send("4$head/{$this->space->feature},$id" . self::encode($data));
        if ($bytes !== null) {
            $this->connection->send($bytes, Frame::OP_BINARY);
        }
    }
}

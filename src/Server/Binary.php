<?php

namespace Sait\Rtc\Server;

/** Bytes inside a message, so they are not mistaken for text */
final class Binary
{
    public string $bytes;

    public function __construct(string $bytes)
    {
        $this->bytes = $bytes;
    }
}

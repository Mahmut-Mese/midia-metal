<?php

namespace App\Channels;

use RuntimeException;

/** Only fixed operator instructions, never raw carrier or buyer responses. */
final class DispatchBlocked extends RuntimeException
{
    public static function unless(bool $ok, string $message): void
    {
        if (! $ok) {
            throw new self($message);
        }
    }
}

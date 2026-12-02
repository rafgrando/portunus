<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

use Rafgrando\Portunus\Contracts\Relay;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;

/** Output (relay) of a receiver. The Guarita only supports pulses. */
final class GuaritaOutput implements Relay
{
    public function __construct(
        private readonly GuaritaIP $guarita,
        public readonly Receiver $receiver,
        public readonly int $number,
        public readonly bool $generateEvent = true,
    ) {
        if ($number < 1 || $number > 4) {
            throw new InvalidArgumentException("Output number must be between 1 and 4, got {$number}");
        }
    }

    /**
     * With null, uses PC 13 (time configured on the device); otherwise PC 92
     * with an explicit time of 0 to 255 seconds.
     */
    public function pulse(?int $seconds = null): void
    {
        if ($seconds !== null && ($seconds < 0 || $seconds > 255)) {
            throw new InvalidArgumentException("Pulse duration must be between 0 and 255 seconds, got {$seconds}");
        }

        $this->guarita->pulseOutput($this, $seconds);
    }
}

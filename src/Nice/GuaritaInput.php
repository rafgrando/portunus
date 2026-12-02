<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

use Rafgrando\Portunus\Contracts\DigitalInput;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;

/** Digital input E1-E4 of a reader (1-4) on a receiver, read with PC 93. */
final class GuaritaInput implements DigitalInput
{
    public function __construct(
        private readonly GuaritaIP $guarita,
        public readonly Receiver $receiver,
        public readonly int $reader,
        public readonly int $input,
    ) {
        if ($reader < 1 || $reader > 4) {
            throw new InvalidArgumentException("Reader number must be between 1 and 4, got {$reader}");
        }

        if ($input < 1 || $input > 4) {
            throw new InvalidArgumentException("Input number must be between 1 and 4, got {$input}");
        }
    }

    public function isActive(): bool
    {
        $bit = ($this->reader - 1) * 4 + ($this->input - 1);

        return (($this->guarita->readInputBitmask($this->receiver) >> $bit) & 1) === 1;
    }
}

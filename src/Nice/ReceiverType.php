<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

enum ReceiverType: int
{
    case TX = 1;
    case ActiveTag = 2;
    case CT = 3;
    case Biometric = 5;
    case PassiveTag = 6;
    case Password = 7;

    /** Two-digit hex representation used in protocol frames. */
    public function toHex(): string
    {
        return sprintf('%02d', $this->value);
    }
}

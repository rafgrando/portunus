<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Contracts;

interface DigitalInput
{
    public function isActive(): bool;
}

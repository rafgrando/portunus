<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Contracts;

interface Relay
{
    /**
     * Activates the output for $seconds; null means the default time
     * (the device's own setting or the driver's default).
     */
    public function pulse(?int $seconds = null): void;
}

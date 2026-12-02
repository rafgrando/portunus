<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Contracts;

interface SwitchableRelay extends Relay
{
    public function turnOn(): void;

    public function turnOff(): void;

    public function isOn(): bool;
}

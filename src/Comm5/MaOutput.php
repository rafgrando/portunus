<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Comm5;

use Rafgrando\Portunus\Contracts\SwitchableRelay;

/** Relay output of an MA module. */
final class MaOutput implements SwitchableRelay
{
    public function __construct(
        private readonly MaModule $module,
        public readonly int $number,
    ) {
        $module->assertOutputNumber($number);
    }

    public function turnOn(): void
    {
        $this->module->setOutput($this->number, true);
    }

    public function turnOff(): void
    {
        $this->module->setOutput($this->number, false);
    }

    public function isOn(): bool
    {
        return $this->module->isOutputOn($this->number);
    }

    /**
     * The device has no pulse command: this sends SET, waits and sends RESET
     * on one connection. It BLOCKS the caller for $seconds. Null uses the
     * module's default pulse duration.
     */
    public function pulse(?int $seconds = null): void
    {
        $this->module->pulseOutput($this->number, $seconds);
    }
}

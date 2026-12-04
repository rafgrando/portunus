<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\Attributes\Group;

#[Group('hardware')]
final class OutputTest extends OutputChangingTestCase
{
    public function testTurnOnAndOff(): void
    {
        foreach ($this->outputs as $number) {
            $output = $this->module->output($number);

            $output->turnOn();
            self::assertTrue($output->isOn(), "output {$number} should be on");

            $output->turnOff();
            self::assertFalse($output->isOn(), "output {$number} should be off");
        }
    }

    public function testPulse(): void
    {
        foreach ($this->outputs as $number) {
            $output = $this->module->output($number);
            $output->turnOff();

            $start = hrtime(true);
            $output->pulse(1);
            $elapsed = (hrtime(true) - $start) / 1e9;

            self::assertGreaterThanOrEqual(1.0, $elapsed, "output {$number}");
            self::assertLessThanOrEqual(2.5, $elapsed, "output {$number}");
            self::assertFalse($output->isOn(), "output {$number} should be off after the pulse");
        }
    }

    public function testSetOutputStatesOnlyChangesAllowedOutputs(): void
    {
        $mask = $this->allowedMask();
        $untouched = $this->module->getOutputStates() & ~$mask & 0xFFFF;

        foreach ([$mask, 0, $mask & 0x5555, $mask & 0xAAAA, 0] as $pattern) {
            $wanted = $untouched | $pattern;

            $this->module->setOutputStates($wanted);

            self::assertSame($wanted, $this->module->getOutputStates(), sprintf('pattern %04X', $pattern));
        }
    }
}

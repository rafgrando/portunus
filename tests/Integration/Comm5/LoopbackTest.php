<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\Attributes\Group;

/** Needs outputs physically wired to inputs (PORTUNUS_COMM5_LOOPBACK). */
#[Group('hardware')]
final class LoopbackTest extends OutputChangingTestCase
{
    private const POLL_INTERVAL_US = 100_000;

    private const TIMEOUT_SECONDS = 2.0;

    /** @var list<array{int, int}> */
    private array $pairs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pairs = self::loopbackPairs();

        if ($this->pairs === []) {
            self::markTestSkipped('PORTUNUS_COMM5_LOOPBACK is not set');
        }

        foreach ($this->pairs as [$output]) {
            if (!in_array($output, $this->outputs, true)) {
                self::markTestSkipped("Loopback output {$output} is not in PORTUNUS_COMM5_TEST_OUTPUTS");
            }
        }
    }

    public function testInputFollowsOutput(): void
    {
        foreach ($this->pairs as [$output, $input]) {
            $this->module->output($output)->turnOff();
            $this->awaitInput($input, false);

            $this->module->output($output)->turnOn();
            $this->awaitInput($input, true);

            $this->module->output($output)->turnOff();
            $this->awaitInput($input, false);
        }
    }

    public function testInputFollowsOutputOnAnOpenConnection(): void
    {
        $this->module->open();

        try {
            foreach ($this->pairs as [$output, $input]) {
                $this->module->output($output)->turnOff();
                $this->awaitInput($input, false);

                $this->module->output($output)->turnOn();
                $this->awaitInput($input, true);

                $this->module->output($output)->pulse(0); // ends switched off
                $this->awaitInput($input, false);
            }

            self::assertTrue($this->module->isOpen());
        } finally {
            $this->module->close();
        }
    }

    public function testPulseCounter(): void
    {
        $this->requireCommand('COUNTER');

        foreach ($this->pairs as [$output, $input]) {
            $relay = $this->module->output($output);
            $relay->turnOff();
            $this->awaitInput($input, false);
            $this->module->getPulseCount($input); // reading resets the counter

            for ($i = 0; $i < 2; $i++) {
                $relay->turnOn();
                $this->awaitInput($input, true);
                $relay->turnOff();
                $this->awaitInput($input, false);
            }

            $count = $this->module->getPulseCount($input);
            fwrite(STDERR, "\n[hardware] input {$input} counted {$count} pulses for 2 on/off cycles\n");

            self::assertGreaterThanOrEqual(2, $count);
            self::assertSame(0, $this->module->getPulseCount($input), 'Reading must reset the counter');
        }
    }

    private function awaitInput(int $input, bool $active): void
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        do {
            if ($this->module->input($input)->isActive() === $active) {
                $this->addToAssertionCount(1);

                return;
            }

            usleep(self::POLL_INTERVAL_US);
        } while (microtime(true) < $deadline);

        self::fail(sprintf('Input %d did not become %s', $input, $active ? 'active' : 'inactive'));
    }
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

/**
 * Base class for tests that change output states.
 *
 * Skips unless PORTUNUS_COMM5_TEST_OUTPUTS lists outputs, saves the initial
 * state and restores it afterwards. Only listed outputs are ever written.
 */
abstract class OutputChangingTestCase extends Comm5HardwareTestCase
{
    /** @var list<int> */
    protected array $outputs = [];

    private ?int $initialStates = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputs = self::allowedOutputs();

        if ($this->outputs === []) {
            self::markTestSkipped('PORTUNUS_COMM5_TEST_OUTPUTS is empty: no output may be actuated');
        }

        // Without OUTPUTCOUNT, a nonexistent output is still rejected by the module (410).
        if ($this->module->supportsCommand('OUTPUTCOUNT')) {
            $count = $this->module->getOutputCount();

            foreach ($this->outputs as $number) {
                if ($number > $count) {
                    self::fail("PORTUNUS_COMM5_TEST_OUTPUTS lists output {$number}, but the module has {$count}");
                }
            }
        }

        $this->initialStates = $this->module->getOutputStates();
    }

    protected function tearDown(): void
    {
        if ($this->initialStates === null) {
            return;
        }

        $initial = $this->initialStates;
        $this->initialStates = null;
        $failure = null;

        // Output by output, so one failure does not leave the others unrestored.
        // OUT is avoided because it would also write unlisted outputs.
        foreach ($this->outputs as $number) {
            try {
                $output = $this->module->output($number);
                self::bit($initial, $number) ? $output->turnOn() : $output->turnOff();
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        self::assertSame($initial, $this->module->getOutputStates(), 'Output states were not restored');
    }

    protected function allowedMask(): int
    {
        return array_reduce($this->outputs, static fn (int $mask, int $n): int => $mask | (1 << ($n - 1)), 0);
    }
}

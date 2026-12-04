<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\Attributes\Group;

#[Group('hardware')]
final class RobustnessTest extends Comm5HardwareTestCase
{
    public function testConsecutivePings(): void
    {
        $times = [];

        for ($i = 0; $i < 20; $i++) {
            $start = hrtime(true);
            $this->module->ping();
            $times[] = (hrtime(true) - $start) / 1e6;
        }

        fwrite(STDERR, sprintf(
            "\n[hardware] 20 pings: mean %.1f ms, min %.1f ms, max %.1f ms\n",
            array_sum($times) / count($times),
            min($times),
            max($times)
        ));

        self::assertCount(20, $times);
    }
}

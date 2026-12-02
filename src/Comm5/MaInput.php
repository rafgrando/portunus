<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Comm5;

use Rafgrando\Portunus\Contracts\DigitalInput;

/** Digital input of an MA module. */
final class MaInput implements DigitalInput
{
    public function __construct(
        private readonly MaModule $module,
        public readonly int $number,
    ) {
        $module->assertInputNumber($number);
    }

    public function isActive(): bool
    {
        return $this->module->isInputActive($this->number);
    }
}

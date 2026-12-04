<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Exceptions;

/** The module's firmware does not advertise the command. */
class UnsupportedCommandException extends DeviceCommandException
{
    public function __construct(
        public readonly string $command,
    ) {
        parent::__construct(
            "The module does not list the {$command} command in its help; check the module firmware version"
        );
    }
}

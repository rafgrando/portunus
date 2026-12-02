<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Exceptions;

/** An argument is outside the range accepted by the device. */
class InvalidArgumentException extends \InvalidArgumentException implements PortunusExceptionInterface
{
}

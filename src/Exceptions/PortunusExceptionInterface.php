<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Exceptions;

/**
 * Marker interface implemented by every exception thrown by the library.
 *
 * Catch this single type to handle any Portunus failure.
 */
interface PortunusExceptionInterface extends \Throwable
{
}

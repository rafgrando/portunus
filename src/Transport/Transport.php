<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Transport;

/**
 * Byte-level connection to a device. Exists so drivers can be tested with a fake.
 */
interface Transport
{
    /** @throws \Rafgrando\Portunus\Exceptions\DeviceConnectionException */
    public function connect(): void;

    public function close(): void;

    /** @throws \Rafgrando\Portunus\Exceptions\DeviceConnectionException */
    public function write(string $data): void;

    /**
     * Reproduces PHP's fgets($conn, $length): reads up to $length - 1 bytes,
     * stopping after the first "\n". Returns '' when nothing could be read
     * (timeout or closed connection).
     */
    public function readUpTo(int $length): string;

    /**
     * Reads one line, terminator included.
     *
     * @throws \Rafgrando\Portunus\Exceptions\DeviceCommandException on timeout or closed connection
     */
    public function readLine(): string;
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Fakes;

use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Transport\Transport;

/**
 * Records written bytes and serves pre-programmed bytes with fgets semantics.
 */
final class FakeTransport implements Transport
{
    /** @var list<string> */
    public array $written = [];

    public int $connectCount = 0;

    public int $closeCount = 0;

    private string $buffer = '';

    public function queue(string $bytes): self
    {
        $this->buffer .= $bytes;

        return $this;
    }

    public function remaining(): int
    {
        return strlen($this->buffer);
    }

    public function connect(): void
    {
        $this->connectCount++;
    }

    public function close(): void
    {
        $this->closeCount++;
    }

    public function write(string $data): void
    {
        $this->written[] = $data;
    }

    public function readUpTo(int $length): string
    {
        $chunk = substr($this->buffer, 0, max(0, $length - 1));
        $newline = strpos($chunk, "\n");

        if ($newline !== false) {
            $chunk = substr($chunk, 0, $newline + 1);
        }

        $this->buffer = (string) substr($this->buffer, strlen($chunk));

        return $chunk;
    }

    public function readLine(): string
    {
        if ($this->buffer === '') {
            throw new DeviceCommandException('Timed out waiting for device response');
        }

        $newline = strpos($this->buffer, "\n");
        $line = $newline === false ? $this->buffer : substr($this->buffer, 0, $newline + 1);
        $this->buffer = (string) substr($this->buffer, strlen($line));

        return $line;
    }
}

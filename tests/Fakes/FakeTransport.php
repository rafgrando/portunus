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

    /** @var list<string> connects, closes and written commands, in order */
    public array $log = [];

    private string $buffer = '';

    private string $dropTrigger = '';

    private int $dropsLeft = 0;

    private bool $dropped = false;

    public function queue(string $bytes): self
    {
        $this->buffer .= $bytes;

        return $this;
    }

    /**
     * Simulates the link dying: after $data is written, reads fail until the
     * next connect(). Queued bytes are kept for that next connection.
     */
    public function dropAfterWriting(string $data, int $times = 1): self
    {
        $this->dropTrigger = $data;
        $this->dropsLeft = $times;

        return $this;
    }

    public function remaining(): int
    {
        return strlen($this->buffer);
    }

    public function connect(): void
    {
        $this->connectCount++;
        $this->dropped = false;
        $this->log[] = 'connect';
    }

    public function close(): void
    {
        $this->closeCount++;
        $this->log[] = 'close';
    }

    public function write(string $data): void
    {
        $this->written[] = $data;
        $this->log[] = trim($data);

        if ($this->dropsLeft > 0 && $data === $this->dropTrigger) {
            $this->dropsLeft--;
            $this->dropped = true;
        }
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
        if ($this->dropped || $this->buffer === '') {
            throw new DeviceCommandException('Timed out waiting for device response');
        }

        $newline = strpos($this->buffer, "\n");
        $line = $newline === false ? $this->buffer : substr($this->buffer, 0, $newline + 1);
        $this->buffer = (string) substr($this->buffer, strlen($line));

        return $line;
    }
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Transport;

use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\DeviceConnectionException;

final class TcpTransport implements Transport
{
    /** @var resource|null */
    private $connection = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly int $timeout = 4,
    ) {
    }

    public function connect(): void
    {
        $this->close();

        $connection = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);

        if ($connection === false) {
            throw new DeviceConnectionException(
                "Failed to connect to {$this->host}:{$this->port} ({$errno}: {$errstr})"
            );
        }

        stream_set_timeout($connection, $this->timeout);
        $this->connection = $connection;
    }

    public function close(): void
    {
        if ($this->connection !== null) {
            fclose($this->connection);
            $this->connection = null;
        }
    }

    public function write(string $data): void
    {
        if (@fwrite($this->requireConnection(), $data) === false) {
            throw new DeviceConnectionException("Failed to write to {$this->host}:{$this->port}");
        }
    }

    public function readUpTo(int $length): string
    {
        $data = @fgets($this->requireConnection(), $length);

        return $data === false ? '' : $data;
    }

    public function readLine(): string
    {
        $connection = $this->requireConnection();
        $line = @fgets($connection); // failures are reported by the exception below

        if ($line === false) {
            $timedOut = stream_get_meta_data($connection)['timed_out'];

            throw new DeviceCommandException(
                $timedOut ? 'Timed out waiting for device response' : 'No response received from device'
            );
        }

        return $line;
    }

    /** @return resource */
    private function requireConnection()
    {
        if ($this->connection === null) {
            throw new DeviceConnectionException('Not connected');
        }

        return $this->connection;
    }
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Transport;

use Rafgrando\Portunus\Exceptions\InvalidArgumentException;

/**
 * Decorator that logs every operation of another transport to a JSON Lines file,
 * to help debugging a device.
 *
 * Each line holds "t" (seconds since connect), "op" (connect, write, read or
 * close), "hex" and "text" (the bytes involved), "requested" (readUpTo length)
 * and "error" (only when the operation failed or a read returned nothing).
 *
 * Everything written is logged as is, including access codes.
 */
final class RecordingTransport implements Transport
{
    /** @var resource */
    private $log;

    private ?float $connectedAt = null;

    /** @param string $path log file, opened in append mode */
    public function __construct(
        private readonly Transport $inner,
        string $path,
    ) {
        $log = @fopen($path, 'ab');

        if ($log === false) {
            throw new InvalidArgumentException("Cannot open recording file: {$path}");
        }

        $this->log = $log;
    }

    public function connect(): void
    {
        $this->connectedAt = microtime(true);
        $this->forward('connect', '', fn () => $this->inner->connect());
    }

    public function close(): void
    {
        $this->forward('close', '', fn () => $this->inner->close());
    }

    public function write(string $data): void
    {
        $this->forward('write', $data, fn () => $this->inner->write($data));
    }

    public function readUpTo(int $length): string
    {
        try {
            $data = $this->inner->readUpTo($length);
        } catch (\Throwable $e) {
            $this->record('read', '', $length, $e->getMessage());

            throw $e;
        }

        // readUpTo() reports a timeout or closed connection as an empty string.
        $this->record('read', $data, $length, $data === '' ? 'No data (timeout or connection closed)' : null);

        return $data;
    }

    public function readLine(): string
    {
        try {
            $line = $this->inner->readLine();
        } catch (\Throwable $e) {
            $this->record('read', '', null, $e->getMessage());

            throw $e;
        }

        $this->record('read', $line);

        return $line;
    }

    private function forward(string $op, string $data, \Closure $operation): void
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            $this->record($op, $data, null, $e->getMessage());

            throw $e;
        }

        $this->record($op, $data);
    }

    private function record(string $op, string $data, ?int $requested = null, ?string $error = null): void
    {
        $event = [
            't' => $this->connectedAt === null ? 0.0 : round(microtime(true) - $this->connectedAt, 6),
            'op' => $op,
            'hex' => bin2hex($data),
            'text' => self::printable($data),
        ];

        if ($requested !== null) {
            $event['requested'] = $requested;
        }

        if ($error !== null) {
            $event['error'] = $error;
        }

        $json = json_encode(
            $event,
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        );

        // A logging failure must never interrupt device I/O (e.g. a pending RESET).
        @fwrite($this->log, $json . "\n");
    }

    /** Keeps printable ASCII and escapes everything else. */
    private static function printable(string $data): string
    {
        return (string) preg_replace_callback(
            '/[^\x20-\x5B\x5D-\x7E]/',
            static fn (array $match): string => match ($match[0]) {
                "\r" => '\r',
                "\n" => '\n',
                "\t" => '\t',
                '\\' => '\\\\',
                default => sprintf('\x%02x', ord($match[0])),
            },
            $data
        );
    }
}

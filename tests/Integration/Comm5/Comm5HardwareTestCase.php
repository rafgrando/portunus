<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Transport\RecordingTransport;
use Rafgrando\Portunus\Transport\TcpTransport;
use Rafgrando\Portunus\Transport\Transport;

/**
 * Base class for tests that talk to a real Comm5 module.
 * See docs/HARDWARE_TESTING.md for the environment variables.
 */
abstract class Comm5HardwareTestCase extends TestCase
{
    protected MaModule $module;

    protected Transport $transport;

    protected function setUp(): void
    {
        $host = self::env('PORTUNUS_COMM5_HOST');

        if ($host === '') {
            self::markTestSkipped('PORTUNUS_COMM5_HOST is not set');
        }

        $port = self::env('PORTUNUS_COMM5_PORT');
        $transport = new TcpTransport($host, $port === '' ? 5000 : (int) $port);
        $recordDir = self::env('PORTUNUS_RECORD_DIR');

        if ($recordDir !== '') {
            if (!is_dir($recordDir) && !mkdir($recordDir, 0o777, true) && !is_dir($recordDir)) {
                self::fail("Cannot create recording directory: {$recordDir}");
            }

            $transport = new RecordingTransport($transport, "{$recordDir}/{$this->name()}.jsonl");
        }

        $this->transport = $transport;
        $this->module = new MaModule($transport);
    }

    /** Skips the test when the module's firmware does not advertise the command. */
    protected function requireCommand(string $command): void
    {
        if (!$this->module->supportsCommand($command)) {
            self::markTestSkipped("The module's help does not list {$command}");
        }
    }

    protected static function env(string $name): string
    {
        return trim((string) getenv($name));
    }

    /**
     * The only outputs a test may actuate.
     *
     * @return list<int>
     */
    protected static function allowedOutputs(): array
    {
        $value = self::env('PORTUNUS_COMM5_TEST_OUTPUTS');

        if ($value === '') {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $item): int => self::channel($item, 'PORTUNUS_COMM5_TEST_OUTPUTS'),
            explode(',', $value)
        )));
    }

    /**
     * Physically wired output => input pairs.
     *
     * @return list<array{int, int}>
     */
    protected static function loopbackPairs(): array
    {
        $value = self::env('PORTUNUS_COMM5_LOOPBACK');

        if ($value === '') {
            return [];
        }

        return array_map(static function (string $pair): array {
            $parts = explode(':', $pair);

            if (count($parts) !== 2) {
                self::fail("PORTUNUS_COMM5_LOOPBACK expects output:input pairs, got '{$pair}'");
            }

            return [
                self::channel($parts[0], 'PORTUNUS_COMM5_LOOPBACK'),
                self::channel($parts[1], 'PORTUNUS_COMM5_LOOPBACK'),
            ];
        }, explode(',', $value));
    }

    protected static function bit(int $mask, int $channel): bool
    {
        return (($mask >> ($channel - 1)) & 1) === 1;
    }

    private static function channel(string $item, string $variable): int
    {
        $item = trim($item);

        if (!ctype_digit($item) || (int) $item < 1 || (int) $item > 16) {
            self::fail("{$variable} contains an invalid channel number: '{$item}'");
        }

        return (int) $item;
    }
}

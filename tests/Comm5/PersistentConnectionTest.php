<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Comm5;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\DeviceConnectionException;
use Rafgrando\Portunus\Exceptions\InvalidPinException;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;
use Rafgrando\Portunus\Tests\Fakes\RecordedReplies;

final class PersistentConnectionTest extends TestCase
{
    private const GREETING = RecordedReplies::GREETING;

    private const OK = "210 OK\r\n";

    private FakeTransport $transport;

    private MaModule $module;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->module = new MaModule($this->transport, reconnectDelayMs: 0);
    }

    public function testSessionUsesOneConnectionAndGreetingAndReturnsTheResult(): void
    {
        $this->transport->queue(self::GREETING . self::OK . self::OK . "210 0080\r\n");

        $active = $this->module->session(function (): bool {
            $this->module->output(1)->turnOn();
            $this->module->output(2)->turnOff();

            return $this->module->input(8)->isActive();
        });

        self::assertTrue($active);
        self::assertSame(['connect', 'SET 1', 'RESET 2', 'QUERY', 'close'], $this->transport->log);
        self::assertSame(0, $this->transport->remaining());
    }

    public function testSessionClosesWhenTheCallbackThrows(): void
    {
        $this->transport->queue(self::GREETING);

        try {
            $this->module->session(static fn () => throw new \LogicException('boom'));
            self::fail('Expected LogicException');
        } catch (\LogicException) {
        }

        self::assertSame(['connect', 'close'], $this->transport->log);
    }

    public function testNestedSessionsShareTheConnection(): void
    {
        $this->transport->queue(self::GREETING . self::OK . self::OK);

        $this->module->session(function (): void {
            $this->module->session(fn () => $this->module->ping());
            self::assertSame(0, $this->transport->closeCount, 'Only the outermost session closes');
            $this->module->ping();
        });

        self::assertSame(['connect', 'PING', 'PING', 'close'], $this->transport->log);
    }

    public function testHelpIsReadCompletelyInsideASession(): void
    {
        $this->transport->queue(self::GREETING . RecordedReplies::help() . self::OK);

        $this->module->session(function (): void {
            self::assertTrue($this->module->supportsCommand('PING'));
            $this->module->ping();
        });

        self::assertSame(['connect', 'help', 'PING', 'close'], $this->transport->log);
        self::assertSame(0, $this->transport->remaining());
    }

    public function testNoReconnectPauseBetweenCommandsOfASession(): void
    {
        $this->transport->queue(self::GREETING . str_repeat(self::OK, 5));
        $module = new MaModule($this->transport, reconnectDelayMs: 200);

        $start = hrtime(true);
        $module->session(function () use ($module): void {
            for ($i = 0; $i < 5; $i++) {
                $module->ping();
            }
        });
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertGreaterThanOrEqual(0.2, $elapsed, 'One pause after closing');
        self::assertLessThan(0.4, $elapsed, 'No pause between commands');
    }

    public function testSessionDoesNotRetryAndStaysClosedAfterAFailure(): void
    {
        $this->transport->queue(self::GREETING . self::GREETING . self::OK)->dropAfterWriting("PING\r\n");

        $this->module->session(function (): void {
            $this->assertThrows(DeviceCommandException::class, fn () => $this->module->ping());
            $this->assertThrows(DeviceConnectionException::class, fn () => $this->module->ping());
        });

        self::assertSame(['connect', 'PING', 'close'], $this->transport->log);
    }

    public function testOpenKeepsTheConnectionUntilClose(): void
    {
        $this->transport->queue(self::GREETING . self::OK . self::OK);
        self::assertFalse($this->module->isOpen());

        $this->module->open();
        $this->module->open();
        self::assertTrue($this->module->isOpen());

        $this->module->ping();
        $this->module->session(fn () => $this->module->ping());
        self::assertSame(0, $this->transport->closeCount);

        $this->module->close();
        self::assertFalse($this->module->isOpen());
        self::assertSame(['connect', 'PING', 'PING', 'close'], $this->transport->log);
    }

    public function testFailedOpenLeavesTheModuleClosed(): void
    {
        $this->assertThrows(DeviceCommandException::class, fn () => $this->module->open());

        self::assertFalse($this->module->isOpen());
    }

    public function testIdempotentCommandIsRetriedOnceAfterADrop(): void
    {
        $this->transport->queue(self::GREETING . self::GREETING . "211 0001\r\n")->dropAfterWriting("OUTPUTS\r\n");
        $this->module->open();

        self::assertSame(1, $this->module->getOutputStates());

        self::assertTrue($this->module->isOpen());
        self::assertSame(['connect', 'OUTPUTS', 'close', 'connect', 'OUTPUTS'], $this->transport->log);
    }

    public function testSecondFailureClosesTheModule(): void
    {
        $this->transport->queue(self::GREETING . self::GREETING)->dropAfterWriting("PING\r\n", times: 2);
        $this->module->open();

        $this->assertThrows(DeviceCommandException::class, fn () => $this->module->ping());

        self::assertFalse($this->module->isOpen());
        self::assertSame(['connect', 'PING', 'close', 'connect', 'PING', 'close'], $this->transport->log);
    }

    public function testCounterIsNeverRetried(): void
    {
        $module = new MaModule($this->transport, reconnectDelayMs: 0, detectSupportedCommands: false);
        $this->transport->queue(self::GREETING . self::GREETING . "220 0002\r\n")->dropAfterWriting("COUNTER 8\r\n");
        $module->open();

        $this->assertThrows(DeviceCommandException::class, fn () => $module->getPulseCount(8));

        self::assertSame(['connect', 'COUNTER 8', 'close'], $this->transport->log);
        self::assertTrue($module->isOpen());
    }

    public function testPulseReconnectsToResetAfterADropAndIsNotRepeated(): void
    {
        // The link dies after SET; the second connection answers the RESET.
        $this->transport->queue(self::GREETING . self::GREETING . self::OK)->dropAfterWriting("SET 3\r\n");
        $this->module->open();

        $this->assertThrows(DeviceCommandException::class, fn () => $this->module->output(3)->pulse(0));

        self::assertSame(['connect', 'SET 3', 'close', 'connect', 'RESET 3'], $this->transport->log);
        self::assertTrue($this->module->isOpen());
    }

    public function testPulseReconnectsWhenTheLinkDiesAtReset(): void
    {
        $this->transport->queue(self::GREETING . self::OK . self::GREETING . self::OK)->dropAfterWriting("RESET 3\r\n");
        $this->module->open();

        $this->assertThrows(DeviceCommandException::class, fn () => $this->module->output(3)->pulse(0));

        self::assertSame(['connect', 'SET 3', 'RESET 3', 'close', 'connect', 'RESET 3'], $this->transport->log);
    }

    public function testPulseInsideASessionResetsOnANewConnectionAndEndsTheSession(): void
    {
        $this->transport->queue(self::GREETING . self::GREETING . self::OK)->dropAfterWriting("SET 3\r\n");

        $this->module->session(function (): void {
            $this->assertThrows(DeviceCommandException::class, fn () => $this->module->output(3)->pulse(0));
            $this->assertThrows(DeviceConnectionException::class, fn () => $this->module->ping());
        });

        self::assertSame(['connect', 'SET 3', 'close', 'connect', 'RESET 3', 'close'], $this->transport->log);
    }

    public function testSuccessfulPulseKeepsTheConnection(): void
    {
        $this->transport->queue(self::GREETING . self::OK . self::OK);
        $this->module->open();

        $this->module->output(3)->pulse(0);

        self::assertSame(['connect', 'SET 3', 'RESET 3'], $this->transport->log);
    }

    public function testBadPinKeepsTheConnection(): void
    {
        $this->transport->queue(self::GREETING . "410 Bad pin\r\n" . self::OK);
        $this->module->open();

        $this->assertThrows(InvalidPinException::class, fn () => $this->module->output(9)->turnOn());
        $this->module->ping();

        self::assertSame(['connect', 'SET 9', 'PING'], $this->transport->log);
    }

    public function testConnectionIsDiscardedAfterATimeoutAndReopenedByTheNextCall(): void
    {
        $module = new MaModule($this->transport, reconnectDelayMs: 0, detectSupportedCommands: false);
        $this->transport->queue(self::GREETING);
        $module->open();

        // COUNTER is not retried, so this isolates the discard.
        $this->assertThrows(DeviceCommandException::class, fn () => $module->getPulseCount(1));
        self::assertSame(1, $this->transport->closeCount);

        $this->transport->queue(self::GREETING . self::OK);
        $module->ping();

        self::assertSame(['connect', 'COUNTER 1', 'close', 'connect', 'PING'], $this->transport->log);
    }

    /** @return array<string, array{string}> */
    public static function unexpectedReplies(): array
    {
        return [
            'garbage' => ["garbage\r\n"],
            'device error' => ["500 Oops\r\n"],
            'reply to another command' => ["211 0000\r\n"],
            'cut-off line' => ['210 O'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unexpectedReplies')]
    public function testUnexpectedReplyDiscardsTheConnectionWithoutRetry(string $reply): void
    {
        $this->transport->queue(self::GREETING . $reply);
        $this->module->open();

        $this->assertThrows(DeviceCommandException::class, fn () => $this->module->ping());

        self::assertSame(['connect', 'PING', 'close'], $this->transport->log);
        self::assertTrue($this->module->isOpen());
    }

    /** @param class-string<\Throwable> $class */
    private function assertThrows(string $class, \Closure $action): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);

            return;
        }

        self::fail("Expected {$class}");
    }
}

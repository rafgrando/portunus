<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Comm5;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\UnsupportedCommandException;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;
use Rafgrando\Portunus\Tests\Fakes\RecordedReplies;

final class SupportedCommandsTest extends TestCase
{
    private const GREETING = RecordedReplies::GREETING;

    private const RECORDED = ['QUERY', 'OUT', 'OUTPUTS', 'RESET', 'SET', 'WAIT', 'PING', 'QUIT'];

    private FakeTransport $transport;

    private MaModule $module;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->module = new MaModule($this->transport, reconnectDelayMs: 0);
    }

    public function testParsesTheRecordedHelp(): void
    {
        $this->queueHelp();

        self::assertSame(self::RECORDED, $this->module->supportedCommands());
        self::assertSame(["help\r\n"], $this->transport->written);
        self::assertSame(0, $this->transport->remaining(), 'The whole reply must be consumed');
        self::assertSame(1, $this->transport->closeCount);
    }

    public function testSupportsCommandIgnoresCase(): void
    {
        $this->queueHelp();

        self::assertTrue($this->module->supportsCommand('ping'));
        self::assertFalse($this->module->supportsCommand('FWVERSION'));
    }

    public function testHelpIsSentOnlyOnce(): void
    {
        $this->queueHelp();

        $this->module->supportedCommands();
        $this->module->supportsCommand('SET');
        $this->assertUnsupported(fn () => $this->module->getHostname(), 'HOSTNAME');
        $this->assertUnsupported(fn () => $this->module->getInputCount(), 'INPUTCOUNT');

        self::assertSame(["help\r\n"], $this->transport->written);
        self::assertSame(1, $this->transport->connectCount);
    }

    public function testEveryOptionalCommandIsRejectedWithoutBeingWritten(): void
    {
        $this->queueHelp();

        $this->assertUnsupported(fn () => $this->module->getHostname(), 'HOSTNAME');
        $this->assertUnsupported(fn () => $this->module->getMacAddress(), 'MACADDRESS');
        $this->assertUnsupported(fn () => $this->module->getInputCount(), 'INPUTCOUNT');
        $this->assertUnsupported(fn () => $this->module->getOutputCount(), 'OUTPUTCOUNT');
        $this->assertUnsupported(fn () => $this->module->getFirmwareVersion(), 'FWVERSION');
        $this->assertUnsupported(fn () => $this->module->getPulseCount(8), 'COUNTER');

        self::assertSame(["help\r\n"], $this->transport->written);
    }

    public function testSupportedOptionalCommandIsSent(): void
    {
        $this->transport->queue(
            self::GREETING . "400 List of commands follows\r\nfwversion\tFirmware\r\n.\r\n"
            . self::GREETING . "210 1.81\r\n"
        );

        self::assertSame('1.81', $this->module->getFirmwareVersion());
        self::assertSame(["help\r\n", "FWVERSION\r\n"], $this->transport->written);
        self::assertSame(2, $this->transport->connectCount);
    }

    public function testCoreCommandsNeverAskForHelp(): void
    {
        $this->transport->queue(
            str_repeat(self::GREETING . "210 OK\r\n", 4)
            . self::GREETING . "211 0000\r\n"
            . self::GREETING . "210 0000\r\n"
            . self::GREETING . "210 OK\r\n210 OK\r\n"
        );

        $this->module->ping();
        $this->module->output(1)->turnOn();
        $this->module->output(1)->turnOff();
        $this->module->setOutputStates(0);
        $this->module->getOutputStates();
        $this->module->getInputStates();
        $this->module->output(1)->pulse(0);

        self::assertNotContains("help\r\n", $this->transport->written);
        self::assertSame(7, $this->transport->connectCount, 'One session per command');
    }

    public function testDetectionCanBeDisabled(): void
    {
        $this->transport->queue(self::GREETING . "210 1.30\r\n");
        $module = new MaModule($this->transport, detectSupportedCommands: false);

        self::assertSame('1.30', $module->getFirmwareVersion());
        self::assertSame(["FWVERSION\r\n"], $this->transport->written);
    }

    public function testUnexpectedHelpReplyThrowsAndIsNotCached(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");

        try {
            $this->module->supportedCommands();
            self::fail('Expected DeviceCommandException');
        } catch (DeviceCommandException) {
        }

        $this->queueHelp();
        self::assertSame(self::RECORDED, $this->module->supportedCommands());
    }

    public function testTruncatedHelpThrows(): void
    {
        $this->transport->queue(self::GREETING . "400 List of commands follows\r\nping\tNOP\r\n");

        $this->expectException(DeviceCommandException::class);
        $this->module->supportedCommands();
    }

    private function queueHelp(): void
    {
        $this->transport->queue(self::GREETING . RecordedReplies::help());
    }

    private function assertUnsupported(\Closure $call, string $command): void
    {
        try {
            $call();
            self::fail("Expected UnsupportedCommandException for {$command}");
        } catch (UnsupportedCommandException $e) {
            self::assertSame($command, $e->command);
            self::assertStringContainsString($command, $e->getMessage());
            self::assertStringContainsString('check the module firmware version', $e->getMessage());
        }
    }
}

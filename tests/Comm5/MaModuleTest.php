<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Comm5;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Exceptions\InvalidPinException;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;

final class MaModuleTest extends TestCase
{
    private const GREETING = "200 Bem vindo ao modulo io. Digite help para obter ajuda.\r\n";

    private FakeTransport $transport;

    private MaModule $module;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->module = new MaModule($this->transport, defaultPulseSeconds: 0);
    }

    public function testTurnOnSendsSet(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");

        $this->module->output(3)->turnOn();

        self::assertSame(["SET 3\r\n"], $this->transport->written);
        self::assertSame(1, $this->transport->closeCount);
    }

    public function testTurnOffSendsReset(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");

        $this->module->output(3)->turnOff();

        self::assertSame(["RESET 3\r\n"], $this->transport->written);
    }

    public function testBadPinThrowsInvalidPinException(): void
    {
        $this->transport->queue(self::GREETING . "410 Bad pin\r\n");

        try {
            $this->module->output(9)->turnOn();
            self::fail('Expected InvalidPinException');
        } catch (InvalidPinException $e) {
            self::assertSame(9, $e->outputNumber);
            self::assertSame('410', $e->deviceCode);
        }
    }

    public function testOutputStatesAreParsed(): void
    {
        $this->transport->queue(self::GREETING . "211 000A\r\n");
        self::assertSame(0x0A, $this->module->getOutputStates());

        foreach ([1 => false, 2 => true, 3 => false, 4 => true] as $number => $expected) {
            $transport = (new FakeTransport())->queue(self::GREETING . "211 000A\r\n");
            $module = new MaModule($transport);

            self::assertSame($expected, $module->output($number)->isOn(), "output {$number}");
            self::assertSame(["OUTPUTS\r\n"], $transport->written);
        }
    }

    public function testInputStatesAreParsed(): void
    {
        foreach ([1 => false, 2 => true, 3 => false, 4 => true] as $number => $expected) {
            $transport = (new FakeTransport())->queue(self::GREETING . "210 000A\r\n");
            $module = new MaModule($transport);

            self::assertSame($expected, $module->input($number)->isActive(), "input {$number}");
            self::assertSame(["QUERY\r\n"], $transport->written);
        }
    }

    public function testSetOutputStatesSendsUppercaseHex(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");

        $this->module->setOutputStates(0x00AF);

        self::assertSame(["OUT 00AF\r\n"], $this->transport->written);
    }

    public function testInformationCommands(): void
    {
        $this->transport->queue(self::GREETING . "210 8\r\n");
        self::assertSame(8, (new MaModule($this->transport, detectSupportedCommands: false))->getInputCount());

        $transport = (new FakeTransport())->queue(self::GREETING . "220 00FF\r\n");
        self::assertSame(255, (new MaModule($transport, detectSupportedCommands: false))->getPulseCount(2));
        self::assertSame(["COUNTER 2\r\n"], $transport->written);

        $transport = (new FakeTransport())->queue(self::GREETING . "210 modulo-1\r\n");
        self::assertSame('modulo-1', (new MaModule($transport, detectSupportedCommands: false))->getHostname());
    }

    public function testPulseSendsSetThenReset(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n210 OK\r\n");

        $this->module->output(3)->pulse(0);

        self::assertSame(["SET 3\r\n", "RESET 3\r\n"], $this->transport->written);
        self::assertSame(1, $this->transport->connectCount, 'pulse() must use a single session');
        self::assertSame(1, $this->transport->closeCount);
    }

    public function testPulseUsesDefaultDurationWhenNull(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n210 OK\r\n");

        $this->module->output(1)->pulse();

        self::assertSame(["SET 1\r\n", "RESET 1\r\n"], $this->transport->written);
    }

    public function testPulseAttemptsResetWhenSetFails(): void
    {
        // The failed connection is dropped, so RESET goes on a new one.
        $this->transport->queue(self::GREETING . "500 Internal error\r\n" . self::GREETING . "210 OK\r\n");

        try {
            $this->module->output(3)->pulse(0);
            self::fail('Expected DeviceCommandException');
        } catch (DeviceCommandException $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }

        self::assertSame(['connect', 'SET 3', 'close', 'connect', 'RESET 3', 'close'], $this->transport->log);
        self::assertSame(0, $this->transport->remaining());
    }

    public function testPulseReconnectsToResetWhenTheLinkDiesAfterSet(): void
    {
        $this->transport->queue(self::GREETING . self::GREETING . "210 OK\r\n")->dropAfterWriting("SET 3\r\n");

        try {
            $this->module->output(3)->pulse(0);
            self::fail('Expected DeviceCommandException');
        } catch (DeviceCommandException) {
        }

        self::assertSame(['connect', 'SET 3', 'close', 'connect', 'RESET 3', 'close'], $this->transport->log);
        self::assertSame(0, $this->transport->remaining(), 'RESET must have been acknowledged');
    }

    public function testPulseReconnectsToResetWhenTheLinkDiesAtReset(): void
    {
        $this->transport
            ->queue(self::GREETING . "210 OK\r\n" . self::GREETING . "210 OK\r\n")
            ->dropAfterWriting("RESET 3\r\n");

        try {
            $this->module->output(3)->pulse(0);
            self::fail('Expected DeviceCommandException');
        } catch (DeviceCommandException) {
        }

        self::assertSame(['connect', 'SET 3', 'RESET 3', 'close', 'connect', 'RESET 3', 'close'], $this->transport->log);
        self::assertSame(0, $this->transport->remaining());
    }

    public function testPulseKeepsOriginalErrorWhenResetAlsoFails(): void
    {
        // The device never answers the RESET: the SET failure must still surface.
        $this->transport->queue(self::GREETING . "410 Bad pin\r\n");

        $this->expectException(InvalidPinException::class);
        try {
            $this->module->output(3)->pulse(0);
        } finally {
            self::assertSame(["SET 3\r\n", "RESET 3\r\n"], $this->transport->written);
        }
    }

    public function testPulseReportsResetFailureAfterSuccessfulSet(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");

        $this->expectException(DeviceCommandException::class);
        try {
            $this->module->output(3)->pulse(0);
        } finally {
            self::assertSame(["SET 3\r\n", "RESET 3\r\n"], $this->transport->written);
        }
    }

    public function testNegativePulseDurationIsRejectedBeforeAnyIo(): void
    {
        try {
            $this->module->output(3)->pulse(-1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $this->transport->connectCount);
        }
    }

    public function testNumbersAreValidated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->module->output(0);
    }

    /** Replies recorded from an MA-5100-2 (tests/fixtures/recordings/comm5). */
    public function testRecordedIdleStatesAreParsed(): void
    {
        $this->transport->queue(self::GREETING . "211 0000\r\n" . self::GREETING . "210 0000\r\n");

        self::assertSame(0, $this->module->getOutputStates());
        self::assertSame(0, $this->module->getInputStates());
    }

    /** An MA-5100-2 stays silent on commands its firmware lacks. */
    public function testUnansweredCommandThrows(): void
    {
        $this->transport->queue(self::GREETING);

        $this->expectException(DeviceCommandException::class);
        (new MaModule($this->transport, detectSupportedCommands: false))->getOutputCount();
    }

    public function testWaitsAfterClosingSoTheNextConnectionIsServed(): void
    {
        $this->transport->queue(self::GREETING . "210 OK\r\n");
        $module = new MaModule($this->transport, reconnectDelayMs: 50);

        $start = hrtime(true);
        $module->ping();

        self::assertGreaterThanOrEqual(0.05, (hrtime(true) - $start) / 1e9);
    }

    public function testUnrecognizedResponseThrows(): void
    {
        $this->transport->queue(self::GREETING . "garbage\r\n");

        $this->expectException(DeviceCommandException::class);
        $this->module->ping();
    }
}

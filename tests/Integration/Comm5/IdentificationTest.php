<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\Attributes\Group;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Exceptions\InvalidPinException;
use Rafgrando\Portunus\Exceptions\UnsupportedCommandException;

/** Tests that do not actuate any existing output. */
#[Group('hardware')]
final class IdentificationTest extends Comm5HardwareTestCase
{
    private const CHANNEL_COUNTS = [4, 8, 12, 16];

    public function testPing(): void
    {
        $this->expectNotToPerformAssertions();

        $this->module->ping();
    }

    public function testChannelCounts(): void
    {
        $this->requireCommand('OUTPUTCOUNT');
        $this->requireCommand('INPUTCOUNT');

        self::assertContains($this->module->getOutputCount(), self::CHANNEL_COUNTS);
        self::assertContains($this->module->getInputCount(), self::CHANNEL_COUNTS);
    }

    public function testUnsupportedFirmwareVersionFailsFast(): void
    {
        if ($this->module->supportsCommand('FWVERSION')) {
            self::markTestSkipped('This firmware implements FWVERSION');
        }

        $module = new MaModule($this->transport); // empty cache: the timing includes help
        $start = hrtime(true);

        try {
            $module->getFirmwareVersion();
            self::fail('Expected UnsupportedCommandException');
        } catch (UnsupportedCommandException $e) {
            self::assertSame('FWVERSION', $e->command);
        }

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    public function testFirmwareVersion(): void
    {
        $this->requireCommand('FWVERSION');

        self::assertNotSame('', $this->module->getFirmwareVersion());
    }

    public function testMacAddress(): void
    {
        $this->requireCommand('MACADDRESS');

        self::assertMatchesRegularExpression(
            '/^[0-9A-F]{2}([:-]?)(?:[0-9A-F]{2}\1){4}[0-9A-F]{2}$/i',
            $this->module->getMacAddress()
        );
    }

    public function testHostname(): void
    {
        $this->requireCommand('HOSTNAME');

        self::assertNotSame('', $this->module->getHostname());
    }

    public function testNonexistentOutputThrowsInvalidPinAndChangesNothing(): void
    {
        $this->requireCommand('OUTPUTCOUNT');

        $count = $this->module->getOutputCount();

        if ($count >= 16) {
            self::markTestSkipped('The driver does not allow output numbers above 16');
        }

        $before = $this->module->getOutputStates();

        try {
            $this->module->output($count + 1)->turnOn();
            self::fail('Expected InvalidPinException');
        } catch (InvalidPinException $e) {
            self::assertSame($count + 1, $e->outputNumber);
        }

        self::assertSame($before, $this->module->getOutputStates());
    }

    public function testInputStatesAreA16BitMask(): void
    {
        $states = $this->module->getInputStates();

        self::assertGreaterThanOrEqual(0, $states);
        self::assertLessThanOrEqual(0xFFFF, $states);
    }

    public function testInputStatesFitTheInputCount(): void
    {
        $this->requireCommand('INPUTCOUNT');

        $count = $this->module->getInputCount();
        $states = $this->module->getInputStates();

        self::assertGreaterThanOrEqual(0, $states);
        self::assertLessThan(1 << $count, $states);
    }
}

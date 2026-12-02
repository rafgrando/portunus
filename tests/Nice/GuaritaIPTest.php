<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Nice;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Exceptions\AuthenticationException;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Exceptions\PortunusExceptionInterface;
use Rafgrando\Portunus\Nice\GuaritaIP;
use Rafgrando\Portunus\Nice\GuaritaProtocol;
use Rafgrando\Portunus\Nice\ReceiverType;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;

final class GuaritaIPTest extends TestCase
{
    private FakeTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    /** Expected values were produced by the v1 calculateChecksum(). */
    #[DataProvider('checksums')]
    public function testChecksumMatchesV1(string $frame, string $expected): void
    {
        self::assertSame($expected, GuaritaProtocol::calculateChecksum($frame));
    }

    /** @return array<string, array{string, string}> */
    public static function checksums(): array
    {
        return [
            'PC 13' => ['000d03020101', '000d0302010114'],
            'PC 13 TX' => ['000d01000400', '000d0100040012'],
            'PC 92' => ['005c0302010105', '005c030201010568'],
            'PC 92 pwd' => ['005c0702040100', '005c07020401006a'],
            'PC 92 wraps above 255' => ['005c03070300ff', '005c03070300ff68'],
            'PC 93' => ['005d0302', '005d030262'],
            'PC 66' => ['00420302', '0042030247'],
            'PC 61' => ['003d0302', '003d030242'],
            'PC 39 all' => ['002703ff0a', '002703ff0a33'],
            'PC 39' => ['0027030205', '002703020531'],
        ];
    }

    public function testPulseWithoutDurationSendsPc13(): void
    {
        $this->transport->queue('Autorizado' . str_repeat('x', 20));
        $guarita = new GuaritaIP($this->transport, accessCode: '1234');

        $guarita->receiver(ReceiverType::CT, 2)->output(1)->pulse();

        self::assertSame('1234', $this->transport->written[0]);
        self::assertSame('000d0302010114', bin2hex($this->transport->written[1]));
        self::assertCount(2, $this->transport->written);
        // fgets(12) reads 11 bytes, fgets(2) reads 1 byte.
        self::assertSame(30 - 12, $this->transport->remaining());
        self::assertSame(1, $this->transport->closeCount);
    }

    public function testPulseWithDurationSendsPc92(): void
    {
        $this->transport->queue('Autorizado' . str_repeat('x', 20));
        $guarita = new GuaritaIP($this->transport, accessCode: '1234');

        $guarita->receiver(ReceiverType::CT, 2)->output(1)->pulse(5);

        self::assertSame('005c030201010568', bin2hex($this->transport->written[1]));
    }

    public function testPulseWithMaximumDurationAndPasswordReceiver(): void
    {
        $guarita = new GuaritaIP($this->transport);

        $guarita->receiver(ReceiverType::Password, 2)->output(4)->pulse(0);

        self::assertSame('', $this->transport->written[0]);
        self::assertSame('005c07020401006a', bin2hex($this->transport->written[1]));
    }

    public function testInputReadSendsPc93AndReadsBitmask(): void
    {
        // Header 005d0302, data 0x0021 (bits 0 and 5), checksum byte.
        $this->transport->queue('Autorizado' . hex2bin('005d03020021') . 'k');
        $guarita = new GuaritaIP($this->transport, accessCode: '1234');
        $receiver = $guarita->receiver(ReceiverType::CT, 2);

        self::assertTrue($receiver->input(reader: 1, input: 1)->isActive());

        self::assertSame('005d030262', bin2hex($this->transport->written[1]));
        // fgets(11) reads 10 bytes, fgets(8) reads 7 bytes.
        self::assertSame(0, $this->transport->remaining());
    }

    public function testInputBitMapping(): void
    {
        foreach ([[1, 2, false], [2, 2, true], [2, 1, false]] as [$reader, $input, $expected]) {
            $transport = (new FakeTransport())->queue(hex2bin('005d03020021') . 'k');
            $guarita = new GuaritaIP($transport);

            self::assertSame(
                $expected,
                $guarita->receiver(ReceiverType::CT, 2)->input($reader, $input)->isActive(),
                "reader {$reader} input {$input}"
            );
            // Without an access code nothing is written or read for authentication.
            self::assertSame(['005d030262'], array_map('bin2hex', $transport->written));
        }
    }

    public function testInputReadStripsExtraLeadingByte(): void
    {
        $transport = (new FakeTransport())->queue(hex2bin('00005d030200') . "\x21");
        $guarita = new GuaritaIP($transport);

        self::assertTrue($guarita->receiver(ReceiverType::CT, 2)->input(1, 1)->isActive());
    }

    public function testIncompleteInputResponseThrows(): void
    {
        $guarita = new GuaritaIP($this->transport);

        $this->expectException(DeviceCommandException::class);
        $guarita->receiver(ReceiverType::CT, 2)->input(1, 1)->isActive();
    }

    public function testWrongAccessCodeThrowsAuthenticationException(): void
    {
        $this->transport->queue('Negado');
        $guarita = new GuaritaIP($this->transport, accessCode: '0000');

        try {
            $guarita->receiver(ReceiverType::CT, 0)->output(1)->pulse();
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertInstanceOf(PortunusExceptionInterface::class, $e);
        }

        self::assertSame(['0000'], $this->transport->written, 'Command must not be sent after a denial');
        self::assertSame(1, $this->transport->closeCount);
    }

    public function testCheckedSessionAlsoThrowsAuthenticationException(): void
    {
        $this->transport->queue('Negado');
        $guarita = new GuaritaIP($this->transport, accessCode: '0000');

        $this->expectException(AuthenticationException::class);
        $guarita->receiver(ReceiverType::CT, 0)->input(1, 1)->isActive();
    }

    public function testEnableRemoteModeTargetsAllReceiversWithNull(): void
    {
        $guarita = new GuaritaIP($this->transport);

        $guarita->enableRemoteMode(ReceiverType::CT, null, 10);
        $guarita->enableRemoteMode(ReceiverType::CT, 2, 5);

        self::assertSame('002703ff0a33', bin2hex($this->transport->written[1]));
        self::assertSame('002703020531', bin2hex($this->transport->written[3]));
    }

    public function testFirmwareVersionIsReturned(): void
    {
        // 4 header bytes, then "2.01" ASCII... fgets(11) reads at most 10 bytes.
        $this->transport->queue(hex2bin('003d0302') . '2.01' . 'zz');
        $guarita = new GuaritaIP($this->transport);

        self::assertSame('2.01zz', $guarita->receiver(ReceiverType::CT, 2)->getFirmwareVersion());
        self::assertSame('003d030242', bin2hex($this->transport->written[0]));
    }

    public function testRawDigitalInputIsReturnedAsHex(): void
    {
        $this->transport->queue(hex2bin('004203020021'));
        $guarita = new GuaritaIP($this->transport);

        self::assertSame('004203020021', $guarita->receiver(ReceiverType::CT, 2)->getDigitalInput());
        self::assertSame('0042030247', bin2hex($this->transport->written[0]));
    }

    public function testUpdateReceiversRejectsUnexpectedResponse(): void
    {
        $guarita = new GuaritaIP($this->transport);

        $this->expectException(DeviceCommandException::class);
        $guarita->updateReceivers();
    }

    public function testUpdateReceiversAcceptsExpectedResponse(): void
    {
        // fgets(12) stops at the newline, so the access-code reply is consumed first.
        $this->transport->queue("Autorizado\n" . hex2bin('001d001d'));
        $guarita = new GuaritaIP($this->transport, accessCode: '1234');

        $guarita->updateReceivers();

        self::assertSame('001d1d', bin2hex($this->transport->written[1]));
    }

    #[DataProvider('invalidArguments')]
    public function testRangesAreValidated(\Closure $action): void
    {
        $guarita = new GuaritaIP($this->transport);

        try {
            $action($guarita);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(\InvalidArgumentException::class, $e);
            self::assertInstanceOf(PortunusExceptionInterface::class, $e);
        }

        self::assertSame(0, $this->transport->connectCount, 'Nothing may be sent for invalid arguments');
    }

    /** @return array<string, array{\Closure}> */
    public static function invalidArguments(): array
    {
        $ct = ReceiverType::CT;

        return [
            'receiver below range' => [fn (GuaritaIP $g) => $g->receiver($ct, -1)],
            'receiver above range' => [fn (GuaritaIP $g) => $g->receiver($ct, 8)],
            'output 0' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->output(0)],
            'output 5' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->output(5)],
            'reader 0' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->input(0, 1)],
            'reader 5' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->input(5, 1)],
            'input 0' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->input(1, 0)],
            'input 5' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->input(1, 5)],
            'duration negative' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->output(1)->pulse(-1)],
            'duration 256' => [fn (GuaritaIP $g) => $g->receiver($ct, 0)->output(1)->pulse(256)],
            'remote mode duration' => [fn (GuaritaIP $g) => $g->enableRemoteMode($ct, 0, 256)],
            'remote mode receiver' => [fn (GuaritaIP $g) => $g->enableRemoteMode($ct, 8, 1)],
        ];
    }
}

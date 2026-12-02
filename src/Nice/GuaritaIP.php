<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

use Rafgrando\Portunus\Exceptions\AuthenticationException;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Transport\Transport;

/**
 * Nice / Linear-HCS Módulo Guarita (MG3000) over TCP.
 *
 * Every command opens a new connection, authenticates with the access code
 * and closes the connection afterwards. The byte sequences written and read
 * for each command are the same as in v1.
 */
class GuaritaIP
{
    public function __construct(
        private readonly Transport $transport,
        private readonly string $accessCode = '',
    ) {
    }

    public function receiver(ReceiverType $type, int $canNumber): Receiver
    {
        return new Receiver($this, $type, $canNumber);
    }

    // PC 3: read identification (display lines 2 and 3)
    public function getIdentification(): string
    {
        return $this->lenientSession(function (): string {
            $this->sendHex('000303');

            return $this->transport->readUpTo(44);
        });
    }

    // PC 12: read date and time (clock). Returns the raw response as a hex string.
    public function getDateTime(): string
    {
        return $this->lenientSession(function (): string {
            $this->sendHex('000c0c');

            return bin2hex($this->transport->readUpTo(10));
        });
    }

    // PC 18: reboot the Guarita (applies Ethernet configuration)
    public function reboot(): void
    {
        $this->lenientSession(function (): void {
            $this->sendHex('001212');
            $this->transport->readUpTo(2);
        });
    }

    // PC 24: remote RESET (the Guarita's RESET button)
    public function pressResetButton(): void
    {
        $this->lenientSession(function (): void {
            $this->sendHex('001818');
            $this->transport->readUpTo(2);
        });
    }

    // PC 29: update receivers
    public function updateReceivers(): void
    {
        $this->lenientSession(function (): void {
            $this->sendHex('001d1d');

            if (bin2hex($this->transport->readUpTo(5)) !== '001d001d') {
                throw new DeviceCommandException('Unexpected response to PC 29 (update receivers)');
            }
        });
    }

    /**
     * PC 39: enable remote mode on receivers.
     *
     * @param ?int $canNumber CAN bus number 0-7; null targets every receiver of the type
     * @param int  $seconds   0-255
     */
    public function enableRemoteMode(ReceiverType $type, ?int $canNumber, int $seconds): void
    {
        if ($canNumber !== null && ($canNumber < 0 || $canNumber > 7)) {
            throw new InvalidArgumentException("Receiver CAN number must be between 0 and 7, got {$canNumber}");
        }

        $this->assertDuration($seconds);

        $can = $canNumber === null ? 'ff' : sprintf('%02d', $canNumber);
        $frame = '0027' . $type->toHex() . $can . sprintf('%02x', $seconds);

        $this->lenientSession(function () use ($frame): void {
            $this->sendHex(GuaritaProtocol::calculateChecksum($frame));
            $this->transport->readUpTo(2);
        });
    }

    /**
     * PC 13 (no duration) or PC 92 (explicit duration).
     *
     * @internal Use GuaritaOutput::pulse().
     */
    public function pulseOutput(GuaritaOutput $output, ?int $seconds): void
    {
        $address = $output->receiver->type->toHex()
            . sprintf('%02d', $output->receiver->canNumber)
            . sprintf('%02d', $output->number)
            . ($output->generateEvent ? '01' : '00');

        $frame = $seconds === null
            ? '000d' . $address
            : '005c' . $address . sprintf('%02x', $seconds);

        $this->lenientSession(function () use ($frame): void {
            $this->sendHex(GuaritaProtocol::calculateChecksum($frame));
            $this->transport->readUpTo(2);
        });
    }

    /**
     * PC 61: firmware version of a receiver.
     *
     * @internal Use Receiver::getFirmwareVersion().
     */
    public function readFirmwareVersion(Receiver $receiver): string
    {
        return $this->checkedSession(function () use ($receiver): string {
            $this->sendHex(GuaritaProtocol::calculateChecksum('003d' . $this->receiverAddress($receiver)));
            $response = $this->transport->readUpTo(11);

            if ($response === '') {
                throw new DeviceCommandException('No response to PC 61 (receiver firmware version)');
            }

            $hex = substr(bin2hex(GuaritaProtocol::removeExtraByte($response)), 8, 17);
            $version = strlen($hex) % 2 === 0 ? hex2bin($hex) : false;

            if ($version === false) {
                throw new DeviceCommandException('Malformed response to PC 61 (receiver firmware version)');
            }

            return $version;
        });
    }

    /**
     * PC 66: raw digital inputs of a receiver, as a hex string.
     *
     * @internal Use Receiver::getDigitalInput().
     */
    public function readDigitalInputRaw(Receiver $receiver): string
    {
        return $this->checkedSession(function () use ($receiver): string {
            $this->sendHex(GuaritaProtocol::calculateChecksum('0042' . $this->receiverAddress($receiver)));
            $response = $this->transport->readUpTo(7);

            if (strlen($response) < 6) {
                throw new DeviceCommandException('Incomplete response to PC 66 (digital inputs)');
            }

            return bin2hex(substr($response, 0, 6));
        });
    }

    /**
     * PC 93: digital inputs of all readers of a receiver. Bit 0 is E1 of
     * reader 1, bit 4 is E1 of reader 2, and so on.
     *
     * @internal Use GuaritaInput::isActive().
     */
    public function readInputBitmask(Receiver $receiver): int
    {
        return $this->checkedSession(function () use ($receiver): int {
            $this->sendHex(GuaritaProtocol::calculateChecksum('005d' . $this->receiverAddress($receiver)));
            $response = $this->transport->readUpTo(8);

            if ($response === '') {
                throw new DeviceCommandException('No response to PC 93 (digital inputs)');
            }

            $hex = GuaritaProtocol::removeExtraByte(bin2hex($response));

            if (strlen($hex) < 12) {
                throw new DeviceCommandException('Incomplete response to PC 93 (digital inputs)');
            }

            return (int) hexdec(substr($hex, 8, 4));
        });
    }

    private function receiverAddress(Receiver $receiver): string
    {
        return $receiver->type->toHex() . sprintf('%02d', $receiver->canNumber);
    }

    private function assertDuration(int $seconds): void
    {
        if ($seconds < 0 || $seconds > 255) {
            throw new InvalidArgumentException("Duration must be between 0 and 255 seconds, got {$seconds}");
        }
    }

    private function sendHex(string $hex): void
    {
        $this->transport->write((string) hex2bin($hex));
    }

    /**
     * Session that always writes the access code and reads up to 11 bytes of
     * the reply (fgets length 12), as v1 did for PC 3, 12, 13, 18, 24, 29, 39, 92.
     *
     * @template T
     * @param callable(): T $command
     * @return T
     */
    private function lenientSession(callable $command): mixed
    {
        $this->transport->connect();

        try {
            $this->transport->write($this->accessCode);
            $this->assertAuthorized($this->transport->readUpTo(12));

            return $command();
        } finally {
            $this->transport->close();
        }
    }

    /**
     * Session that only authenticates when an access code is configured and
     * reads up to 10 bytes of the reply (fgets length 11), as v1 did for
     * PC 61, 66 and 93.
     *
     * @template T
     * @param callable(): T $command
     * @return T
     */
    private function checkedSession(callable $command): mixed
    {
        $this->transport->connect();

        try {
            if ($this->accessCode !== '') {
                $this->transport->write($this->accessCode);
                $this->assertAuthorized($this->transport->readUpTo(11));
            }

            return $command();
        } finally {
            $this->transport->close();
        }
    }

    private function assertAuthorized(string $response): void
    {
        if ($this->accessCode !== '' && !str_starts_with($response, 'Autorizado')) {
            throw new AuthenticationException('Access code rejected by the device');
        }
    }
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

use Rafgrando\Portunus\Exceptions\InvalidArgumentException;

/** A receiver on the Guarita's CAN bus, identified by type and bus number. */
final class Receiver
{
    public function __construct(
        private readonly GuaritaIP $guarita,
        public readonly ReceiverType $type,
        public readonly int $canNumber,
    ) {
        if ($canNumber < 0 || $canNumber > 7) {
            throw new InvalidArgumentException("Receiver CAN number must be between 0 and 7, got {$canNumber}");
        }
    }

    public function output(int $number): GuaritaOutput
    {
        return new GuaritaOutput($this->guarita, $this, $number);
    }

    public function input(int $reader, int $input): GuaritaInput
    {
        return new GuaritaInput($this->guarita, $this, $reader, $input);
    }

    /** PC 61: reads the receiver's firmware version. */
    public function getFirmwareVersion(): string
    {
        return $this->guarita->readFirmwareVersion($this);
    }

    /** PC 66: reads the receiver's digital inputs. Returns the raw response as a hex string. */
    public function getDigitalInput(): string
    {
        return $this->guarita->readDigitalInputRaw($this);
    }
}

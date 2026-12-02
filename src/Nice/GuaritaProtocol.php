<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Nice;

/**
 * Frame helpers for the Guarita binary protocol. Frames are handled as hex strings.
 *
 * @internal
 */
final class GuaritaProtocol
{
    /** Appends the checksum (sum of all bytes, truncated to one byte) to a hex frame. */
    public static function calculateChecksum(string $hexFrame): string
    {
        $sum = array_sum(array_map('hexdec', str_split($hexFrame, 2)));

        return $hexFrame . sprintf('%02x', $sum & 0xFF);
    }

    /**
     * Removes the extra 0x00 byte returned by Multifunção-4A receptors with
     * firmware 2.005y. Expects a hex string.
     */
    public static function removeExtraByte(string $hex): string
    {
        if (substr($hex, 0, 2) === '00' && substr($hex, 2, 2) === '00') {
            return substr($hex, 2);
        }

        return $hex;
    }
}

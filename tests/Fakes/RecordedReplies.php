<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Fakes;

/** Bytes recorded from a real MA-5100 (tests/fixtures/recordings/comm5). */
final class RecordedReplies
{
    private const RECORDINGS = __DIR__ . '/../fixtures/recordings/comm5';

    public const GREETING = "200 Bem vindo ao modulo io. Digite help para obter ajuda.\r\n";

    /** Everything the module sent in reply to help, without the greeting. */
    public static function help(): string
    {
        $reply = '';
        $sent = false;

        foreach (file(self::RECORDINGS . '/probes/help.jsonl', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if ($event['op'] === 'write') {
                $sent = true;
            } elseif ($sent && $event['op'] === 'read') {
                $reply .= hex2bin($event['hex']);
            }
        }

        return $reply;
    }
}

<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Integration\Comm5;

use PHPUnit\Framework\Attributes\Group;
use Rafgrando\Portunus\Exceptions\DeviceConnectionException;
use Rafgrando\Portunus\Transport\TcpTransport;

/** Persistent connections. Nothing here actuates outputs. */
#[Group('hardware')]
final class SessionTest extends Comm5HardwareTestCase
{
    private const COMMANDS = 20;

    public function testSessionIsFasterThanOneConnectionPerCommand(): void
    {
        $pings = function (): void {
            for ($i = 0; $i < self::COMMANDS; $i++) {
                $this->module->ping();
            }
        };

        $start = hrtime(true);
        $pings();
        $perCommand = (hrtime(true) - $start) / 1e6;

        $start = hrtime(true);
        $this->module->session($pings);
        $session = (hrtime(true) - $start) / 1e6;

        fwrite(STDERR, sprintf(
            "\n[hardware] %d pings: %.1f ms with one connection each, %.1f ms in one session\n",
            self::COMMANDS,
            $perCommand,
            $session
        ));

        self::assertLessThan($perCommand, $session);
    }

    public function testHelpIsConsumedCompletelyOnAReusedConnection(): void
    {
        $this->module->session(function (): void {
            self::assertContains('PING', $this->module->supportedCommands());
            // Would read leftover help lines if the reply had not been consumed.
            $this->module->ping();
            $this->module->getInputStates();
        });
    }

    public function testSecondConnectionIsRefusedWhileOpen(): void
    {
        $host = self::env('PORTUNUS_COMM5_HOST');
        $port = self::env('PORTUNUS_COMM5_PORT');
        $second = new TcpTransport($host, $port === '' ? 5000 : (int) $port);

        $this->module->open();

        try {
            try {
                $second->connect();
                $second->close();
                self::fail('Expected the second connection to be refused');
            } catch (DeviceConnectionException) {
                $this->addToAssertionCount(1);
            }

            $this->module->ping(); // the open connection is unaffected
        } finally {
            $this->module->close();
        }
    }
}

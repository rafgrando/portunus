<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Comm5;

use Rafgrando\Portunus\Comm5\DTO\DeviceResponse;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Exceptions\InvalidPinException;
use Rafgrando\Portunus\Exceptions\PortunusExceptionInterface;
use Rafgrando\Portunus\Exceptions\UnsupportedCommandException;
use Rafgrando\Portunus\Transport\Transport;

/**
 * Comm5 MA-5000-2 I/O module (and variants), ASCII protocol over TCP port 5000.
 *
 * Each public command opens a session, reads the greeting, runs the command
 * and closes the connection. NOTIFY, WAIT and NOTIFYFILTER are not supported.
 *
 * The module serves a single TCP client at a time, and an MA-5100-2 stops
 * answering when reconnected within about 1 ms of a close, so every session
 * waits a short delay after closing.
 */
class MaModule
{
    private const HELP_CODE = '400';

    private const HELP_TERMINATOR = '.';

    /** Guards against reading forever if the help terminator never shows up. */
    private const HELP_MAX_LINES = 100;

    private readonly Comm5Protocol $protocol;

    /** @var list<string>|null cached result of help */
    private ?array $supportedCommands = null;

    /**
     * @param int  $defaultPulseSeconds     duration used by pulse() when none is given
     * @param int  $reconnectDelayMs        pause after closing a connection, so the next one is served
     * @param bool $detectSupportedCommands ask help before sending a firmware-dependent command
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly int $defaultPulseSeconds = 1,
        ?Comm5Protocol $protocol = null,
        private readonly int $reconnectDelayMs = 20,
        private readonly bool $detectSupportedCommands = true,
    ) {
        if ($defaultPulseSeconds < 0) {
            throw new InvalidArgumentException('Default pulse duration cannot be negative');
        }

        if ($reconnectDelayMs < 0) {
            throw new InvalidArgumentException('Reconnect delay cannot be negative');
        }

        $this->protocol = $protocol ?? new Comm5Protocol();
    }

    public function output(int $number): MaOutput
    {
        return new MaOutput($this, $number);
    }

    public function input(int $number): MaInput
    {
        return new MaInput($this, $number);
    }

    /**
     * Command names listed by the module's help, upper case. help is sent at
     * most once per instance, on first need.
     *
     * @return list<string>
     */
    public function supportedCommands(): array
    {
        return $this->supportedCommands ??= $this->session(function (): array {
            $this->transport->write("help\r\n");

            return $this->readHelp();
        });
    }

    public function supportsCommand(string $command): bool
    {
        return in_array(strtoupper($command), $this->supportedCommands(), true);
    }

    public function ping(): void
    {
        $this->singleCommand('PING');
    }

    public function getHostname(): string
    {
        return $this->optionalCommand('HOSTNAME')->message;
    }

    public function getMacAddress(): string
    {
        return $this->optionalCommand('MACADDRESS')->message;
    }

    public function getInputCount(): int
    {
        return $this->parseInt($this->optionalCommand('INPUTCOUNT'));
    }

    public function getOutputCount(): int
    {
        return $this->parseInt($this->optionalCommand('OUTPUTCOUNT'));
    }

    public function getFirmwareVersion(): string
    {
        return $this->optionalCommand('FWVERSION')->message;
    }

    /** COUNTER: pulses counted on the input. The device resets the counter after reading. */
    public function getPulseCount(int $input): int
    {
        $this->assertChannel($input, 'Input');

        return $this->parseHex($this->optionalCommand('COUNTER', (string) $input));
    }

    /** OUTPUTS: bitmask of output states; bit 0 is output 1. */
    public function getOutputStates(): int
    {
        return $this->parseHex($this->singleCommand('OUTPUTS'));
    }

    /** OUT: sets every output at once from a 16-bit mask; bit 0 is output 1. */
    public function setOutputStates(int $bitmask): void
    {
        if ($bitmask < 0 || $bitmask > 0xFFFF) {
            throw new InvalidArgumentException("Output bitmask must be between 0 and 65535, got {$bitmask}");
        }

        $this->singleCommand(sprintf('OUT %04X', $bitmask));
    }

    /** QUERY: bitmask of input states; bit 0 is input 1. */
    public function getInputStates(): int
    {
        return $this->parseHex($this->singleCommand('QUERY'));
    }

    /** @internal Use MaOutput::turnOn(). */
    public function setOutput(int $number, bool $on): void
    {
        $this->singleCommand(($on ? 'SET ' : 'RESET ') . $number, $number);
    }

    /** @internal Use MaOutput::isOn(). */
    public function isOutputOn(int $number): bool
    {
        return (($this->getOutputStates() >> ($number - 1)) & 1) === 1;
    }

    /** @internal Use MaInput::isActive(). */
    public function isInputActive(int $number): bool
    {
        return (($this->getInputStates() >> ($number - 1)) & 1) === 1;
    }

    /**
     * Pulses an output: SET, wait, RESET, in a single session.
     *
     * The device has no native pulse command, so this call BLOCKS for the
     * whole duration. RESET is always attempted once SET has been sent.
     *
     * @internal Use MaOutput::pulse().
     */
    public function pulseOutput(int $number, ?int $seconds): void
    {
        $seconds ??= $this->defaultPulseSeconds;

        if ($seconds < 0) {
            throw new InvalidArgumentException("Pulse duration cannot be negative, got {$seconds}");
        }

        $this->session(function () use ($number, $seconds): void {
            $this->transport->write("SET {$number}\r\n");
            $failure = null;

            try {
                $this->expectSuccess($this->transport->readLine(), "SET {$number}", $number);
                usleep($seconds * 1_000_000);
            } catch (\Throwable $e) {
                $failure = $e;
                throw $e;
            } finally {
                try {
                    $this->transport->write("RESET {$number}\r\n");
                    $this->expectSuccess($this->transport->readLine(), "RESET {$number}", $number);
                } catch (PortunusExceptionInterface $e) {
                    // Do not mask the original failure with the cleanup failure.
                    if ($failure === null) {
                        throw $e;
                    }
                }
            }
        });
    }

    /** Runs one command in its own session and returns the parsed response. */
    private function singleCommand(string $command, ?int $outputNumber = null): DeviceResponse
    {
        return $this->session(function () use ($command, $outputNumber): DeviceResponse {
            $this->transport->write($command . "\r\n");

            return $this->expectSuccess($this->transport->readLine(), $command, $outputNumber);
        });
    }

    /**
     * Runs a command that only some firmware versions implement. Without the
     * check, an unsupported command gets no reply and fails after the timeout.
     */
    private function optionalCommand(string $name, ?string $argument = null): DeviceResponse
    {
        if ($this->detectSupportedCommands && !$this->supportsCommand($name)) {
            throw new UnsupportedCommandException($name);
        }

        return $this->singleCommand($argument === null ? $name : "{$name} {$argument}");
    }

    /**
     * Reads the multi-line help reply: a 400 header, one "name[ #]<TAB>description"
     * line per command and a line holding only ".".
     *
     * @return list<string>
     */
    private function readHelp(): array
    {
        $header = $this->protocol->parseResponse($this->transport->readLine());

        if ($header->code !== self::HELP_CODE) {
            throw new DeviceCommandException("Unexpected reply to help: {$header->code} {$header->message}");
        }

        $commands = [];

        for ($i = 0; $i < self::HELP_MAX_LINES; $i++) {
            $line = trim($this->transport->readLine());

            if ($line === self::HELP_TERMINATOR) {
                return $commands;
            }

            if ($line !== '') {
                $commands[] = strtoupper((string) strtok($line, " \t"));
            }
        }

        throw new DeviceCommandException('The help reply has no terminator');
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function session(callable $callback): mixed
    {
        $this->transport->connect();

        try {
            // The greeting is read and ignored.
            $this->transport->readLine();

            return $callback();
        } finally {
            $this->transport->close();
            usleep($this->reconnectDelayMs * 1000);
        }
    }

    private function expectSuccess(string $raw, string $command, ?int $outputNumber): DeviceResponse
    {
        $response = $this->protocol->parseResponse($raw);

        if ($this->protocol->isSuccess($response)) {
            return $response;
        }

        if ($response->code === '410' && $outputNumber !== null) {
            throw new InvalidPinException($outputNumber, $response->code, $response->message);
        }

        throw new DeviceCommandException(
            "Device error {$response->code} for command '{$command}': {$response->message}"
        );
    }

    private function parseHex(DeviceResponse $response): int
    {
        if (!preg_match('/^[0-9A-Fa-f]{1,4}$/', $response->message)) {
            throw new DeviceCommandException("Expected a hex value, device responded '{$response->message}'");
        }

        return (int) hexdec($response->message);
    }

    private function parseInt(DeviceResponse $response): int
    {
        if (!ctype_digit($response->message)) {
            throw new DeviceCommandException("Expected a number, device responded '{$response->message}'");
        }

        return (int) $response->message;
    }

    private function assertChannel(int $number, string $label): void
    {
        if ($number < 1 || $number > 16) {
            throw new InvalidArgumentException("{$label} number must be between 1 and 16, got {$number}");
        }
    }

    /** @internal */
    public function assertOutputNumber(int $number): void
    {
        $this->assertChannel($number, 'Output');
    }

    /** @internal */
    public function assertInputNumber(int $number): void
    {
        $this->assertChannel($number, 'Input');
    }
}

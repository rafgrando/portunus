<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Comm5;

use Rafgrando\Portunus\Comm5\DTO\DeviceResponse;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\DeviceConnectionException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Exceptions\InvalidPinException;
use Rafgrando\Portunus\Exceptions\PortunusExceptionInterface;
use Rafgrando\Portunus\Exceptions\UnsupportedCommandException;
use Rafgrando\Portunus\Transport\Transport;

/**
 * Comm5 MA-5000-2 I/O module (and variants), ASCII protocol over TCP port 5000.
 *
 * By default each public command opens a connection, reads the greeting, runs
 * the command and closes. session() and open() keep one connection for several
 * commands. NOTIFY, WAIT and NOTIFYFILTER are not supported.
 *
 * The module serves a single TCP client at a time, and an MA-5100-2 stops
 * answering when reconnected within about 1 ms of a close, so every close is
 * followed by a short delay.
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

    /** Whether the transport currently holds a greeted connection. */
    private bool $connected = false;

    /** Whether open() was called and close() was not. */
    private bool $manual = false;

    /** Nesting level of session(). */
    private int $sessionDepth = 0;

    /** Set when a scoped session loses its connection: it is not reopened. */
    private bool $sessionLost = false;

    /** Last exception thrown by the transport while exchanging data. */
    private ?\Throwable $linkFailure = null;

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
     * Runs $callback with a single connection: every call to this module (and to
     * its outputs and inputs) inside it reuses that connection. Nested sessions
     * share it and the outermost one closes it, also when the callback throws.
     *
     * There is no retry. If a command fails leaving the connection in an unknown
     * state, the connection is dropped and later commands in the same session
     * throw DeviceConnectionException. While open() is in effect, its
     * connection and recovery rules apply instead and nothing is closed.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function session(callable $callback): mixed
    {
        if ($this->sessionDepth === 0 && !$this->manual) {
            $this->connect();
        }

        $this->sessionDepth++;

        try {
            return $callback();
        } finally {
            if (--$this->sessionDepth === 0) {
                $this->sessionLost = false;

                if (!$this->manual) {
                    $this->disconnect();
                }
            }
        }
    }

    /**
     * Keeps one connection for all following commands, until close().
     *
     * Nothing pings the module in the background: call ping() periodically to
     * notice a dropped link. If an idempotent command fails for lack of a
     * connection or reply, the driver reconnects and repeats it once; if that
     * fails too, the module is left closed. COUNTER and pulse() are not repeated.
     */
    public function open(): void
    {
        if ($this->manual) {
            return;
        }

        if (!$this->connected) {
            $this->connect();
        }

        $this->manual = true;
        $this->sessionLost = false;
    }

    /** Leaves the open() mode. Inside session(), the connection closes when the session ends. */
    public function close(): void
    {
        $this->manual = false;

        if ($this->sessionDepth === 0) {
            $this->disconnect();
        }
    }

    /**
     * Whether open() is in effect. The socket itself may have been dropped after
     * a failure, in which case the next command reconnects.
     */
    public function isOpen(): bool
    {
        return $this->manual;
    }

    /**
     * Command names listed by the module's help, upper case. help is sent at
     * most once per instance, on first need.
     *
     * @return list<string>
     */
    public function supportedCommands(): array
    {
        return $this->supportedCommands ??= $this->execute(function (): array {
            $this->send('help');

            return $this->readHelp();
        });
    }

    public function supportsCommand(string $command): bool
    {
        return in_array(strtoupper($command), $this->supportedCommands(), true);
    }

    public function ping(): void
    {
        $this->acknowledgedCommand('PING');
    }

    public function getHostname(): string
    {
        return $this->optionalCommand('HOSTNAME', self::message(...));
    }

    public function getMacAddress(): string
    {
        return $this->optionalCommand('MACADDRESS', self::message(...));
    }

    public function getInputCount(): int
    {
        return $this->optionalCommand('INPUTCOUNT', $this->parseInt(...));
    }

    public function getOutputCount(): int
    {
        return $this->optionalCommand('OUTPUTCOUNT', $this->parseInt(...));
    }

    public function getFirmwareVersion(): string
    {
        return $this->optionalCommand('FWVERSION', self::message(...));
    }

    /** COUNTER: pulses counted on the input. The device resets the counter after reading. */
    public function getPulseCount(int $input): int
    {
        $this->assertChannel($input, 'Input');

        // Never repeated: reading resets the counter.
        return $this->optionalCommand('COUNTER', $this->parseHex(...), (string) $input, idempotent: false);
    }

    /** OUTPUTS: bitmask of output states; bit 0 is output 1. */
    public function getOutputStates(): int
    {
        return $this->command('OUTPUTS', $this->parseHex(...));
    }

    /** OUT: sets every output at once from a 16-bit mask; bit 0 is output 1. */
    public function setOutputStates(int $bitmask): void
    {
        if ($bitmask < 0 || $bitmask > 0xFFFF) {
            throw new InvalidArgumentException("Output bitmask must be between 0 and 65535, got {$bitmask}");
        }

        $this->acknowledgedCommand(sprintf('OUT %04X', $bitmask));
    }

    /** QUERY: bitmask of input states; bit 0 is input 1. */
    public function getInputStates(): int
    {
        return $this->command('QUERY', $this->parseHex(...));
    }

    /** @internal Use MaOutput::turnOn(). */
    public function setOutput(int $number, bool $on): void
    {
        $this->acknowledgedCommand(($on ? 'SET ' : 'RESET ') . $number, $number);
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
     * Pulses an output: SET, wait, RESET, on a single connection.
     *
     * The device has no native pulse command, so this call BLOCKS for the
     * whole duration. RESET is always attempted once SET has been sent; with a
     * persistent connection the driver reconnects to send it if necessary.
     * A failed pulse is never repeated.
     *
     * @internal Use MaOutput::pulse().
     */
    public function pulseOutput(int $number, ?int $seconds): void
    {
        $seconds ??= $this->defaultPulseSeconds;

        if ($seconds < 0) {
            throw new InvalidArgumentException("Pulse duration cannot be negative, got {$seconds}");
        }

        if ($this->isPersistent()) {
            $this->ensureConnected();
            $this->setWaitReset($number, $seconds);

            return;
        }

        $this->connect();

        try {
            $this->setWaitReset($number, $seconds);
        } finally {
            $this->disconnect();
        }
    }

    private function setWaitReset(int $number, int $seconds): void
    {
        $failure = null;

        try {
            $this->send("SET {$number}");
            $this->acknowledge("SET {$number}", $number);
            usleep($seconds * 1_000_000);
        } catch (\Throwable $e) {
            $failure = $e;

            if ($this->isPersistent() && !$e instanceof InvalidPinException) {
                $this->discard();
            }

            throw $e;
        } finally {
            try {
                $this->isPersistent() ? $this->resetOnPersistentConnection($number) : $this->reset($number);
            } catch (PortunusExceptionInterface $e) {
                // Do not mask the original failure with the cleanup failure.
                if ($failure === null) {
                    throw $e;
                }
            }
        }
    }

    private function reset(int $number): void
    {
        $this->send("RESET {$number}");
        $this->acknowledge("RESET {$number}", $number);
    }

    /**
     * RESET after a pulse on a persistent connection. If the connection is gone
     * or fails, reconnects once to switch the relay off, then reports the first
     * RESET failure.
     */
    private function resetOnPersistentConnection(int $number): void
    {
        $failure = null;

        if ($this->connected) {
            try {
                $this->reset($number);

                return;
            } catch (InvalidPinException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $failure = $e;
                $this->discard();
            }
        }

        try {
            $this->connect();
            $this->reset($number);
        } catch (\Throwable $e) {
            $this->discard();

            throw $failure ?? $e;
        }

        // A scoped session that lost its connection must not carry on with this one.
        if ($this->sessionLost && !$this->manual) {
            $this->disconnect();
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Runs a command that only some firmware versions implement. Without the
     * check, an unsupported command gets no reply and fails after the timeout.
     */
    private function optionalCommand(
        string $name,
        \Closure $parse,
        ?string $argument = null,
        bool $idempotent = true,
    ): mixed {
        if ($this->detectSupportedCommands && !$this->supportsCommand($name)) {
            throw new UnsupportedCommandException($name);
        }

        return $this->command($argument === null ? $name : "{$name} {$argument}", $parse, idempotent: $idempotent);
    }

    /**
     * Reads the multi-line help reply: a 400 header, one "name[ #]<TAB>description"
     * line per command and a line holding only ".".
     *
     * @return list<string>
     */
    private function readHelp(): array
    {
        $header = $this->protocol->parseResponse($this->receive());

        if ($header->code !== self::HELP_CODE) {
            throw new DeviceCommandException("Unexpected reply to help: {$header->code} {$header->message}");
        }

        $commands = [];

        for ($i = 0; $i < self::HELP_MAX_LINES; $i++) {
            $line = trim($this->receive());

            if ($line === self::HELP_TERMINATOR) {
                return $commands;
            }

            if ($line !== '') {
                $commands[] = strtoupper((string) strtok($line, " \t"));
            }
        }

        throw new DeviceCommandException('The help reply has no terminator');
    }

    /** Runs one command and returns its reply as converted by $parse. */
    private function command(
        string $command,
        \Closure $parse,
        ?int $outputNumber = null,
        bool $idempotent = true,
    ): mixed {
        return $this->execute(function () use ($command, $parse, $outputNumber): mixed {
            $this->send($command);

            return $parse($this->expectSuccess($this->receive(), $command, $outputNumber));
        }, $idempotent);
    }

    /** Runs a command whose reply carries no data. */
    private function acknowledgedCommand(string $command, ?int $outputNumber = null): void
    {
        $this->execute(function () use ($command, $outputNumber): void {
            $this->send($command);
            $this->acknowledge($command, $outputNumber);
        });
    }

    private function acknowledge(string $command, ?int $outputNumber): void
    {
        $response = $this->expectSuccess($this->receive(), $command, $outputNumber);

        // On a reused connection, anything but "OK" may be the reply to something else.
        if ($this->isPersistent() && $response->message !== 'OK') {
            throw new DeviceCommandException(
                "Unexpected reply to '{$command}': {$response->code} {$response->message}"
            );
        }
    }

    /**
     * Runs one request/reply exchange according to the current connection mode.
     *
     * @template T
     * @param \Closure(): T $exchange
     * @return T
     */
    private function execute(\Closure $exchange, bool $idempotent = true): mixed
    {
        if (!$this->isPersistent()) {
            $this->connect();

            try {
                return $exchange();
            } finally {
                $this->disconnect();
            }
        }

        $attempts = $this->manual && $idempotent ? 2 : 1;

        for ($attempt = 1;; $attempt++) {
            $connectionProblem = true;

            try {
                $this->ensureConnected();
                $connectionProblem = false;

                return $exchange();
            } catch (InvalidPinException $e) {
                // A complete, expected reply: the connection remains usable.
                throw $e;
            } catch (\Throwable $e) {
                $connectionProblem = $connectionProblem || $e === $this->linkFailure;
                $this->discard();

                if ($connectionProblem && $attempt < $attempts) {
                    continue;
                }

                if ($attempt > 1) {
                    $this->manual = false;
                    $this->sessionLost = $this->sessionDepth > 0;
                }

                throw $e;
            }
        }
    }

    private function isPersistent(): bool
    {
        return $this->manual || $this->sessionDepth > 0;
    }

    private function ensureConnected(): void
    {
        if ($this->connected) {
            return;
        }

        if ($this->sessionLost && !$this->manual) {
            throw new DeviceConnectionException('The session connection was dropped after an earlier failure');
        }

        $this->connect();
    }

    /** Connects and consumes the greeting. */
    private function connect(): void
    {
        $this->transport->connect();

        try {
            // The greeting is read and ignored.
            $this->transport->readLine();
        } catch (\Throwable $e) {
            $this->closeAndPause();

            throw $e;
        }

        $this->connected = true;
    }

    private function disconnect(): void
    {
        if ($this->connected) {
            $this->connected = false;
            $this->closeAndPause();
        }
    }

    /** Drops a connection whose state is unknown. */
    private function discard(): void
    {
        $this->disconnect();

        if ($this->sessionDepth > 0 && !$this->manual) {
            $this->sessionLost = true;
        }
    }

    private function closeAndPause(): void
    {
        $this->transport->close();
        usleep($this->reconnectDelayMs * 1000);
    }

    private function send(string $command): void
    {
        try {
            $this->transport->write($command . "\r\n");
        } catch (\Throwable $e) {
            throw $this->linkFailure = $e;
        }
    }

    private function receive(): string
    {
        try {
            $line = $this->transport->readLine();
        } catch (\Throwable $e) {
            throw $this->linkFailure = $e;
        }

        // A cut-off line leaves the rest in the buffer of a reused connection.
        if ($this->isPersistent() && !str_ends_with($line, "\n")) {
            throw new DeviceCommandException("Incomplete reply from device: '{$line}'");
        }

        return $line;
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

    private static function message(DeviceResponse $response): string
    {
        return $response->message;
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

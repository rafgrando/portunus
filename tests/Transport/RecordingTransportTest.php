<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Transport;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Exceptions\DeviceCommandException;
use Rafgrando\Portunus\Exceptions\InvalidArgumentException;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;
use Rafgrando\Portunus\Transport\RecordingTransport;

final class RecordingTransportTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'portunus');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testRecordsEveryOperationAndForwardsIt(): void
    {
        $inner = (new FakeTransport())->queue("200 Hi\r\n210 OK\r\n");

        (new MaModule(new RecordingTransport($inner, $this->path)))->ping();

        self::assertSame(["PING\r\n"], $inner->written);
        self::assertSame(1, $inner->closeCount);

        $events = $this->events();
        self::assertSame(['connect', 'read', 'write', 'read', 'close'], array_column($events, 'op'));
        self::assertSame(bin2hex("PING\r\n"), $events[2]['hex']);
        self::assertSame('PING\r\n', $events[2]['text']);
        self::assertSame('210 OK\r\n', $events[3]['text']);
        self::assertArrayNotHasKey('requested', $events[3]);
        self::assertArrayNotHasKey('error', $events[3]);

        foreach ($events as $event) {
            self::assertIsFloat($event['t']);
            self::assertGreaterThanOrEqual(0.0, $event['t']);
        }
    }

    public function testEscapesUnprintableBytes(): void
    {
        $transport = new RecordingTransport(new FakeTransport(), $this->path);

        $transport->write("a\\\x00\t\xff~");

        $event = $this->events()[0];
        self::assertSame('a\\\\\x00\t\xff~', $event['text']);
        self::assertSame('615c0009ff7e', $event['hex']);
    }

    public function testReadUpToRecordsRequestedLength(): void
    {
        $transport = new RecordingTransport((new FakeTransport())->queue('abcdef'), $this->path);

        self::assertSame('abc', $transport->readUpTo(4));

        self::assertSame(4, $this->events()[0]['requested']);
    }

    public function testEmptyReadIsRecordedAsError(): void
    {
        $transport = new RecordingTransport(new FakeTransport(), $this->path);

        self::assertSame('', $transport->readUpTo(4));

        self::assertArrayHasKey('error', $this->events()[0]);
    }

    public function testFailedReadIsRecordedAndRethrown(): void
    {
        $transport = new RecordingTransport(new FakeTransport(), $this->path);

        try {
            $transport->readLine();
            self::fail('Expected DeviceCommandException');
        } catch (DeviceCommandException $e) {
            self::assertSame($e->getMessage(), $this->events()[0]['error']);
        }
    }

    public function testAppendsToExistingFile(): void
    {
        (new RecordingTransport(new FakeTransport(), $this->path))->connect();
        (new RecordingTransport(new FakeTransport(), $this->path))->connect();

        self::assertCount(2, $this->events());
    }

    public function testUnwritablePathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecordingTransport(new FakeTransport(), $this->path . '/nope/file.jsonl');
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        $lines = file($this->path, FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);
    }
}

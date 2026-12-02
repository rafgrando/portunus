<?php

declare(strict_types=1);

namespace Rafgrando\Portunus\Tests\Contracts;

use PHPUnit\Framework\TestCase;
use Rafgrando\Portunus\Comm5\MaModule;
use Rafgrando\Portunus\Contracts\Relay;
use Rafgrando\Portunus\Nice\GuaritaIP;
use Rafgrando\Portunus\Nice\ReceiverType;
use Rafgrando\Portunus\Tests\Fakes\FakeTransport;

final class RelayPolymorphismTest extends TestCase
{
    private function openGate(Relay $relay): void
    {
        $relay->pulse(0);
    }

    public function testBothVendorsWorkThroughRelay(): void
    {
        $guaritaTransport = new FakeTransport();
        $guarita = new GuaritaIP($guaritaTransport);

        $maTransport = (new FakeTransport())->queue("200 Welcome\r\n210 OK\r\n210 OK\r\n");
        $module = new MaModule($maTransport);

        $this->openGate($guarita->receiver(ReceiverType::CT, 2)->output(1));
        $this->openGate($module->output(3));

        self::assertSame('005c030201010063', bin2hex($guaritaTransport->written[1]));
        self::assertSame(["SET 3\r\n", "RESET 3\r\n"], $maTransport->written);
    }
}

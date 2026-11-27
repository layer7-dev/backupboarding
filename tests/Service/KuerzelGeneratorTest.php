<?php

namespace App\Tests\Service;

use App\Service\KuerzelGenerator;
use PHPUnit\Framework\TestCase;

/** Wiki-Regel "Name Standard für Kunden": 3–4 Zeichen */
final class KuerzelGeneratorTest extends TestCase
{
    public function testVorschlaege(): void
    {
        $g = new KuerzelGenerator();
        self::assertSame('BRS', $g->erzeuge('Bahn Reisen Sutter'));
        self::assertSame('GEHR', $g->erzeuge('Gehring GmbH'));
        self::assertSame('FANT', $g->erzeuge('Fantasyroom'));
        self::assertSame('MBK', $g->erzeuge('Mercedes-Benz Kestenholz GmbH'));
        self::assertSame('TPU', $g->erzeuge('Testfirma Pulse GmbH'));
        self::assertSame('PHE', $g->erzeuge('Pflegedienst Herbrich GmbH'));
        self::assertSame('FMMS', $g->erzeuge('Flinds Mega Mega Store'));
        self::assertSame('ABCD', $g->erzeuge('Alpha Beta Charlie Delta Echo AG'));
        self::assertSame('ARM', $g->erzeuge('A&R Moden GmbH'));
        self::assertSame('UEBE', $g->erzeuge('Über'));
        self::assertSame('', $g->erzeuge('GmbH'));
    }
}

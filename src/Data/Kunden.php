<?php

namespace App\Data;

/**
 * Feste Beispielkunden – später durch echte Daten (DB/API) ersetzen.
 * Schlüssel ist die Kundennummer.
 */
final class Kunden
{
    private const META = [
        ['label' => 'SLA', 'value' => 'Silber', 'tone' => 'warn'],
        ['label' => 'Datenstand', 'value' => 'vor 2 Min.', 'tone' => 'ok'],
        ['label' => 'Compass-Status', 'value' => 'OK', 'tone' => 'ok'],
        ['label' => 'Integrationen', 'value' => '23 / 23 OK', 'tone' => 'ok'],
    ];

    /** @return array<string, array> */
    public static function alle(): array
    {
        return [
            '11436' => [
                'name' => 'Woods Super Duper Shop',
                'status' => 'Aktiv',
                'kundennr' => '11436',
                'land' => 'DE',
                'standort' => 'Schopfheim (HQ)',
                'provider' => 'Provider offen',
                'sprache' => 'Deutsch',
                'verantwortlich' => null,
                'meta' => self::META,
            ],
            '11437' => [
                'name' => 'Flinds Mega Mega Store',
                'status' => 'Aktiv',
                'kundennr' => '11437',
                'land' => 'CH',
                'standort' => 'Basel (HQ)',
                'provider' => 'Provider offen',
                'sprache' => 'Deutsch',
                'verantwortlich' => null,
                'meta' => self::META,
            ],
            '11438' => [
                'name' => 'Pixel Druck Haus',
                'status' => 'Aktiv',
                'kundennr' => '11438',
                'land' => 'CH',
                'standort' => 'Zürich (HQ)',
                'provider' => 'Provider offen',
                'sprache' => 'Deutsch',
                'verantwortlich' => null,
                'meta' => self::META,
            ],
            '11439' => [
                'name' => 'Testfirma Pulse GmbH',
                'status' => 'Aktiv',
                'kundennr' => '11439',
                'land' => 'DE',
                'standort' => 'Lörrach (HQ)',
                'provider' => 'Provider offen',
                'sprache' => 'Deutsch',
                'verantwortlich' => null,
                'meta' => self::META,
            ],
        ];
    }

    public static function finde(string $kundennr): ?array
    {
        return self::alle()[$kundennr] ?? null;
    }
}

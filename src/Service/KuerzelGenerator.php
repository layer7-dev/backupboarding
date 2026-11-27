<?php

namespace App\Service;

/**
 * Erzeugt aus einem Firmennamen ein Kundenkürzel (A–Z, 0–9, 2–10 Zeichen).
 *
 * Regeln:
 *  - Rechtsformen wie GmbH, AG, KG … werden ignoriert
 *  - Umlaute werden umgeschrieben (Ä → AE, ß → SS), Akzente entfernt
 *  - mehrere Wörter (getrennt durch Leerzeichen, Bindestrich, & …): Anfangsbuchstaben
 *    z. B. "Mercedes-Benz Kestenholz GmbH" → "MBK"
 *  - nur ein Wort: die ersten drei Zeichen, z. B. "Fantasyroom GmbH" → "FAN"
 *
 * Die Logik ist in assets/controllers/kuerzel_controller.js gespiegelt (Live-Vorschlag im Browser).
 */
final class KuerzelGenerator
{
    private const RECHTSFORMEN = [
        'GMBH', 'AG', 'KG', 'OHG', 'GBR', 'UG', 'SE', 'EK', 'EV', 'MBH', 'CO', 'KGAA',
        'SA', 'SARL', 'SAGL', 'SRL', 'SPA', 'LTD', 'LLC', 'INC', 'PLC', 'BV', 'NV',
        'GENOSSENSCHAFT', 'HAFTUNGSBESCHRAENKT', 'UND', 'AND',
    ];

    public function erzeuge(?string $firma): string
    {
        $text = strtr(mb_strtoupper(trim((string) $firma)), ['Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ẞ' => 'SS', 'ß' => 'SS']);
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: '';

        $woerter = preg_split('/[^A-Z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $woerter = array_values(array_filter($woerter, fn (string $w) => !in_array($w, self::RECHTSFORMEN, true)));

        if ([] === $woerter) {
            return '';
        }

        $kuerzel = 1 === count($woerter)
            ? substr($woerter[0], 0, 3)
            : implode('', array_map(fn (string $w) => $w[0], $woerter));

        return substr($kuerzel, 0, 10);
    }
}

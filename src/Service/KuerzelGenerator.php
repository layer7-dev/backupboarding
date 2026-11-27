<?php

namespace App\Service;

/**
 * Schlägt aus einem Firmennamen ein Kundenkürzel vor (A–Z, 0–9, 3–4 Zeichen, Wiki-Regel
 * "Name Standard für Kunden"). Massgeblich ist das Kürzel aus der Kundendoku (Tanss) – das hier
 * ist nur ein Vorschlag; zusammengesetzte Wörter (Pflegedienst → PD) erkennt er nicht.
 *
 * Regeln:
 *  - Rechtsformen wie GmbH, AG, KG … werden ignoriert
 *  - Umlaute werden umgeschrieben (Ä → AE, ß → SS), Akzente entfernt
 *  - mehrere Wörter (getrennt durch Leerzeichen, Bindestrich, & …): Anfangsbuchstaben, höchstens 4,
 *    z. B. "Mercedes-Benz Kestenholz GmbH" → "MBK"; bei nur zwei Wörtern mit dem nächsten
 *    Buchstaben des letzten Worts auf 3 aufgefüllt, z. B. "Testfirma Pulse GmbH" → "TPU"
 *  - nur ein Wort: die ersten vier Zeichen, z. B. "Gehring" → "GEHR"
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

        if (1 === count($woerter)) {
            return substr($woerter[0], 0, 4);
        }

        $kuerzel = implode('', array_map(fn (string $w) => $w[0], $woerter));
        if (2 === strlen($kuerzel)) {
            // Zwei Wörter: auf 3 Zeichen auffüllen (nächster Buchstabe des letzten, sonst des ersten Worts)
            $kuerzel .= $woerter[1][1] ?? $woerter[0][1] ?? '';
        }

        return substr($kuerzel, 0, 4);
    }
}

<?php

namespace App\Hetzner;

/**
 * Erzeugt Passwörter nach der Hetzner Storage-Box-Richtlinie:
 * 12–128 Zeichen, mind. ein Gross-, ein Kleinbuchstabe, eine Ziffer und ein Sonderzeichen.
 * Mehrdeutige Zeichen (0/O, 1/l/I) werden weggelassen, damit das Abtippen klappt.
 */
final class PasswortGenerator
{
    private const GROSS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const KLEIN = 'abcdefghijkmnopqrstuvwxyz';
    private const ZIFFERN = '23456789';
    private const SONDER = '!$%/()=?+#-.,;:*@_';

    public function erzeuge(int $laenge = 24): string
    {
        $gruppen = [self::GROSS, self::KLEIN, self::ZIFFERN, self::SONDER];
        $alle = implode('', $gruppen);

        // aus jeder Gruppe mindestens ein Zeichen, Rest zufällig
        $zeichen = array_map($this->zufall(...), $gruppen);
        while (count($zeichen) < $laenge) {
            $zeichen[] = $this->zufall($alle);
        }

        // Reihenfolge kryptografisch sicher mischen (Fisher-Yates)
        for ($i = count($zeichen) - 1; $i > 0; --$i) {
            $j = random_int(0, $i);
            [$zeichen[$i], $zeichen[$j]] = [$zeichen[$j], $zeichen[$i]];
        }

        return implode('', $zeichen);
    }

    private function zufall(string $vorrat): string
    {
        return $vorrat[random_int(0, strlen($vorrat) - 1)];
    }
}

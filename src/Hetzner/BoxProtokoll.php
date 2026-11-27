<?php

namespace App\Hetzner;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hängt angelegte Storage Boxes mit Zugangsdaten an eine Textdatei an.
 * Achtung: enthält Passwörter im Klartext – nur für Testboxen gedacht.
 */
final class BoxProtokoll
{
    public function __construct(
        #[Autowire(env: 'HETZNER_PROTOKOLL')]
        private readonly string $datei,
    ) {
    }

    public function schreibe(string $firma, array $box, string $passwort, string $share): void
    {
        $eintrag = sprintf(
            "%s | ANGELEGT | Firma: %s | Box: %s (ID %d, %s, %s) | Server: %s | Benutzer: %s | Passwort: %s | SMB-Share: %s\n",
            $this->jetzt(),
            $firma,
            $box['name'],
            $box['id'],
            strtoupper($box['storage_box_type']['name'] ?? '?'),
            $box['location']['name'] ?? '?',
            $box['server'],
            $box['username'],
            $passwort,
            $share,
        );

        $this->haengeAn($eintrag);
    }

    public function schreibeLoeschung(string $firma, array $box): void
    {
        $this->haengeAn(sprintf(
            "%s | GELÖSCHT | Firma: %s | Box: %s (ID %d) | Server: %s\n",
            $this->jetzt(),
            $firma,
            $box['name'],
            $box['id'],
            $box['server'] ?? '?',
        ));
    }

    private function jetzt(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich')))->format('Y-m-d H:i:s');
    }

    private function haengeAn(string $eintrag): void
    {
        $neu = !is_file($this->datei);
        if (false === file_put_contents($this->datei, $eintrag, FILE_APPEND | LOCK_EX)) {
            throw new \RuntimeException('Protokoll konnte nicht geschrieben werden: '.$this->datei);
        }
        if ($neu) {
            chmod($this->datei, 0600);
        }
    }
}

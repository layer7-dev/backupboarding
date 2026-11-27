<?php

namespace App\Service;

use App\Hetzner\BoxProtokoll;
use App\Hetzner\HetznerException;
use App\Hetzner\StorageBoxClient;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Die Schritte beim Offboarding – umgekehrte Reihenfolge wie beim Anlegen.
 *
 * Echt umgesetzt: Entfernen aus VBR (nur von dieser App angelegte Objekte; mit VBR_SCHREIBEN=0
 * nur als Probe, siehe VbrEinbindung), Löschen der Hetzner Storage Box und die Abschlussprüfung.
 * VSPC: Tenant und Company entfernen (nur von dieser App angelegte; mit VSPC_SCHREIBEN=0 als Probe).
 * Pulse: eigene Lizenz entziehen und löschen (mit PULSE_SCHREIBEN=0 als Probe); die Pulse-Company
 * kann die API nicht löschen – dazu ein Hinweis, auch in der Abschlussprüfung.
 *
 * Gelöscht wird nur, wenn vorher der Box-Name bestätigt wurde (Freigabe in der Session)
 * und die Box per Label zu diesem Kunden gehört.
 */
final class OffboardingAblauf
{
    /** Session-Schlüssel pro Kunde, damit sich Abläufe verschiedener Kunden nicht vermischen */
    private static function freigabeKey(string $kundennr): string
    {
        return 'offboarding_freigabe_'.$kundennr;
    }

    private static function statusKey(string $kundennr): string
    {
        return 'offboarding_status_'.$kundennr;
    }

    private const SCHRITTE = ['pulse', 'vspc_tenant', 'vspc_company', 'cloudconnect', 'hetzner', 'abschluss'];

    public function __construct(
        private readonly StorageBoxClient $storageBoxen,
        private readonly BoxProtokoll $protokoll,
        private readonly VbrEinbindung $vbr,
        private readonly VspcEinbindung $vspc,
        private readonly PulseEinbindung $pulse,
    ) {
    }

    /** Box-Name wurde bestätigt: Löschen für genau diese Box freigeben */
    public function gebeFrei(SessionInterface $session, string $kundennr, array $box): void
    {
        $session->set(self::freigabeKey($kundennr), ['id' => $box['id'], 'name' => $box['name'], 'server' => $box['server']]);
        $session->remove(self::statusKey($kundennr));
    }

    public function freigabe(SessionInterface $session, string $kundennr): ?array
    {
        return $session->get(self::freigabeKey($kundennr));
    }

    /** Nach Abschluss oder Abbruch: Freigabe und Fortschritt verwerfen */
    public function beende(SessionInterface $session, string $kundennr): void
    {
        $session->remove(self::freigabeKey($kundennr));
        $session->remove(self::statusKey($kundennr));
    }

    public function schritte(array $freigabe): array
    {
        $name = htmlspecialchars($freigabe['name']);

        return [
            'pulse' => 'Pulse: Lizenz entziehen und löschen (nur wenn von dieser App angelegt); die Pulse-Company danach von Hand in VCSP Pulse deaktivieren',
            'vspc_tenant' => 'Cloud-Connect-Tenant in der VSPC entfernen (nur wenn von dieser App angelegt; Backup-Dateien bleiben bis zum Löschen der Box)',
            'vspc_company' => 'Company in der VSPC entfernen (nur wenn von dieser App angelegt und ohne Tenant)',
            'cloudconnect' => "Repository <strong>$name</strong> und sein Credential aus VBR entfernen (nur wenn von dieser App angelegt)",
            'hetzner' => "Hetzner: Storage Box <strong>$name</strong> endgültig löschen",
            'abschluss' => 'Abschlussprüfung: Box bei Hetzner nicht mehr vorhanden',
        ];
    }

    public function status(SessionInterface $session, string $kundennr): array
    {
        $gespeichert = $session->get(self::statusKey($kundennr), []);

        return array_map(fn ($s) => $gespeichert[$s] ?? ['zustand' => 'offen'], array_combine(self::SCHRITTE, self::SCHRITTE));
    }

    public function istBekannt(string $schritt): bool
    {
        return in_array($schritt, self::SCHRITTE, true);
    }

    public function fuehreAus(string $schritt, SessionInterface $session, string $kundennr, string $firma): array
    {
        $freigabe = $this->freigabe($session, $kundennr);
        if (null === $freigabe) {
            return ['zustand' => 'fehler', 'meldung' => 'Keine bestätigte Freigabe zum Löschen. Bitte das Offboarding neu starten.'];
        }

        $gespeichert = $session->get(self::statusKey($kundennr), []);
        if ('erledigt' === ($gespeichert[$schritt]['zustand'] ?? null)) {
            return $gespeichert[$schritt];
        }

        foreach (self::SCHRITTE as $vorher) {
            if ($vorher === $schritt) {
                break;
            }
            if ('erledigt' !== ($gespeichert[$vorher]['zustand'] ?? null)) {
                return ['zustand' => 'fehler', 'meldung' => 'Der vorherige Schritt ist noch nicht erledigt.'];
            }
        }

        $ergebnis = match ($schritt) {
            'pulse' => $this->pulse->entferne((int) $freigabe['id'], $kundennr),
            'vspc_tenant' => $this->vspc->entferneTenant((int) $freigabe['id'], $kundennr),
            'vspc_company' => $this->vspc->entferneCompany((int) $freigabe['id'], $kundennr),
            'cloudconnect' => $this->vbr->entferne((int) $freigabe['id'], $kundennr),
            'hetzner' => $this->loescheBox($freigabe, $kundennr, $firma),
            'abschluss' => $this->pruefeGeloescht($freigabe, (string) ($gespeichert['pulse']['pulse_hinweis'] ?? '')),
            default => ['zustand' => 'erledigt', 'demo' => true, 'info' => 'Es wurde nichts entfernt'],
        };

        $gespeichert[$schritt] = $ergebnis;
        $session->set(self::statusKey($kundennr), $gespeichert);

        // Alles durch: Freigabe verbrauchen, damit sie nicht für etwas anderes wiederverwendet wird
        if ('abschluss' === $schritt && 'erledigt' === $ergebnis['zustand']) {
            $this->beende($session, $kundennr);
        }

        return $ergebnis;
    }

    private function loescheBox(array $freigabe, string $kundennr, string $firma): array
    {
        set_time_limit(300);

        try {
            $box = $this->storageBoxen->hole($freigabe['id']);
            if (null === $box) {
                return ['zustand' => 'erledigt', 'info' => 'Box war bei Hetzner bereits gelöscht'];
            }
            // Sicherheitsnetz: nur die bestätigte Box dieses Kunden löschen
            if ($box['name'] !== $freigabe['name'] || !KundenBackup::gehoertZu($box, $kundennr)) {
                return ['zustand' => 'fehler', 'meldung' => sprintf('Box %s (ID %d) passt nicht zur Freigabe oder gehört nicht zu diesem Kunden. Es wurde nichts gelöscht.', $box['name'], $box['id'])];
            }

            $this->storageBoxen->loesche($box['id']);
        } catch (HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        $ergebnis = ['zustand' => 'erledigt', 'info' => sprintf('%s (ID %d) gelöscht', $box['name'], $box['id'])];
        try {
            $this->protokoll->schreibeLoeschung($firma, $box);
        } catch (\Exception $e) {
            $ergebnis['warnung'] = $e->getMessage();
        }

        return $ergebnis;
    }

    private function pruefeGeloescht(array $freigabe, string $pulseHinweis = ''): array
    {
        try {
            $box = $this->storageBoxen->hole($freigabe['id']);
        } catch (HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return null === $box
            ? ['zustand' => 'erledigt', 'info' => 'Hetzner meldet die Box als nicht mehr vorhanden'] + ('' !== $pulseHinweis ? ['hinweis' => 'Noch offen:'.$pulseHinweis] : [])
            : ['zustand' => 'fehler', 'meldung' => sprintf('Die Box %s ist bei Hetzner noch vorhanden (Status: %s).', $box['name'], $box['status'] ?? '?')];
    }
}

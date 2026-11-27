<?php

namespace App\Service;

use App\Dto\OnboardingDaten;
use App\Hetzner\BoxProtokoll;
use App\Hetzner\HetznerException;
use App\Hetzner\PasswortGenerator;
use App\Hetzner\StorageBoxClient;
use App\Vbr\VbrException;
use App\Vspc\VspcClient;
use App\Vspc\VspcException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Die Schritte beim Anlegen eines Veeam-Backups.
 *
 * Echt umgesetzt: Hetzner (Vorabprüfung des Namens und Anlegen der Storage Box) und VBR
 * (Credential + SMB-Repository; mit VBR_SCHREIBEN=0 nur als Probe, siehe VbrEinbindung).
 * VSPC: Company, Tenant und Backup-Ressource (mit VSPC_SCHREIBEN=0 nur als Probe, siehe VspcEinbindung).
 * Pulse: Tenant anlegen/mappen, Lizenz erstellen und zuweisen (mit PULSE_SCHREIBEN=0 nur als Probe, siehe PulseEinbindung).
 *
 * Der Fortschritt liegt in der Session (ohne Passwörter), damit ein Schritt nie doppelt läuft.
 */
final class OnboardingAblauf
{
    /** Session-Schlüssel des Fortschritts, pro Kunde */
    private function statusKey(string $kundennr): string
    {
        return 'onboarding_status_'.$kundennr;
    }

    public function setzeZurueck(SessionInterface $session, string $kundennr): void
    {
        $session->remove($this->statusKey($kundennr));
    }

    public function __construct(
        private readonly StorageBoxClient $storageBoxen,
        private readonly PasswortGenerator $passwortGenerator,
        private readonly BoxProtokoll $protokoll,
        private readonly KundenBackup $kundenBackup,
        private readonly VbrEinbindung $vbr,
        private readonly VspcClient $vspc,
        private readonly VspcEinbindung $vspcEinbindung,
        private readonly PulseEinbindung $pulse,
    ) {
    }

    /** Schritte in Ausführungsreihenfolge mit Beschreibung (HTML aus eigenen, escapten Werten) */
    public function schritte(OnboardingDaten $daten, string $boxLabel): array
    {
        $k = htmlspecialchars((string) $daten->kuerzel);
        $praefix = htmlspecialchars($daten->boxPraefix());

        return [
            'vorabpruefung' => "Vorabprüfung: existiert das Kürzel <strong>$k</strong> schon in VSPC, Cloud Connect, Pulse oder bei Hetzner?",
            'hetzner' => 'Hetzner: Storage Box <strong>'.$praefix.'-‹Nr.›</strong> ('.htmlspecialchars($boxLabel).') anlegen, Passwort erzeugen, SMB aktivieren, Zugang als Credential in VBR hinterlegen',
            'cloudconnect' => 'Box als SMB-Repository in VBR einbinden',
            'vspc_company' => 'VSPC: Company und Cloud-Connect-Tenant anlegen (Login <strong>'.htmlspecialchars(VspcEinbindung::login($daten)).'</strong>, gleiches Passwort)',
            'vspc_tenant' => 'VSPC: Box dem Tenant als Backup-Ressource zuweisen (Kontingent = Box-Grösse)',
            'pulse' => 'Pulse: Company in VCSP Pulse anlegen und mappen, Lizenz ('.htmlspecialchars((string) $daten->edition).', '.$daten->punkteTotal().' Punkte) erstellen und zuweisen',
            'zugangsdaten' => 'Zugangsdaten am Bildschirm anzeigen (für KeePass)',
        ];
    }

    /** Gespeicherter Zustand je Schritt für dieses Kürzel ('offen', wenn noch nicht gelaufen) */
    public function status(SessionInterface $session, string $kundennr, OnboardingDaten $daten): array
    {
        $gespeichert = $this->gespeichert($session, $kundennr, $daten);
        $status = [];
        foreach (array_keys($this->schritte($daten, '')) as $schritt) {
            $status[$schritt] = $gespeichert[$schritt] ?? ['zustand' => 'offen'];
        }

        return $status;
    }

    public function istBekannt(string $schritt): bool
    {
        return in_array($schritt, ['vorabpruefung', 'hetzner', 'cloudconnect', 'vspc_company', 'vspc_tenant', 'pulse', 'zugangsdaten'], true);
    }

    /**
     * Führt einen Schritt aus. Bereits erledigte Schritte werden nicht wiederholt.
     *
     * @return array{zustand: string, info?: string, meldung?: string, demo?: bool, zugangsdaten?: array}
     */
    public function fuehreAus(string $schritt, SessionInterface $session, string $kundennr, OnboardingDaten $daten): array
    {
        $gespeichert = $this->gespeichert($session, $kundennr, $daten);
        if ('erledigt' === ($gespeichert[$schritt]['zustand'] ?? null)) {
            return $gespeichert[$schritt] + ['wiederholt' => true];
        }

        // Eine einmal angelegte Box nie ein zweites Mal anlegen, auch wenn danach etwas schiefging.
        // Fehlte nur das VBR-Credential: ein inzwischen von Hand angelegtes, markiertes übernehmen.
        if ('hetzner' === $schritt && isset($gespeichert['hetzner']['id'])) {
            if (!empty($gespeichert['hetzner']['vbr_credential_offen'])) {
                $gespeichert['hetzner'] = $this->uebernimmCredential($gespeichert['hetzner']);
                $session->set($this->statusKey($kundennr), ['kuerzel' => $daten->kuerzel, 'schritte' => $gespeichert]);
            }

            return $gespeichert['hetzner'];
        }

        // Reihenfolge erzwingen: alle vorherigen Schritte müssen erledigt sein
        foreach (array_keys($this->schritte($daten, '')) as $vorher) {
            if ($vorher === $schritt) {
                break;
            }
            if ('erledigt' !== ($gespeichert[$vorher]['zustand'] ?? null)) {
                return ['zustand' => 'fehler', 'meldung' => 'Der vorherige Schritt ist noch nicht erledigt.'];
            }
        }

        $ergebnis = match ($schritt) {
            'vorabpruefung' => $this->vorabpruefung($daten),
            'hetzner' => $this->legeStorageBoxAn($kundennr, $daten),
            'cloudconnect' => $this->vbr->legeRepositoryAn(
                (int) $gespeichert['hetzner']['id'],
                (string) $gespeichert['hetzner']['box'],
                (string) $gespeichert['hetzner']['server'],
                $gespeichert['hetzner']['vbr_credential'] ?? null,
                $kundennr,
            ),
            'vspc_company' => $this->vspcEinbindung->legeCompanyUndTenantAn($gespeichert['hetzner'], $kundennr, $daten, $this->passwortGenerator->erzeuge()),
            'vspc_tenant' => $this->vspcEinbindung->weiseBackupRessourceZu(
                $gespeichert['hetzner'] + ['vbr_repository' => $gespeichert['cloudconnect']['id'] ?? null],
                $gespeichert['vspc_company'],
            ),
            'pulse' => $this->pulse->richteEin($gespeichert['hetzner'], $gespeichert['vspc_company'], $daten),
            'zugangsdaten' => ['zustand' => 'erledigt', 'info' => 'Zugangsdaten angezeigt und in Boxen.txt protokolliert'],
            default => ['zustand' => 'erledigt', 'demo' => true, 'info' => 'Es wurde nichts angelegt'],
        };

        // Passwort nie in der Session speichern
        $gespeichert[$schritt] = array_diff_key($ergebnis, ['zugangsdaten' => true]);
        $session->set($this->statusKey($kundennr), ['kuerzel' => $daten->kuerzel, 'schritte' => $gespeichert]);

        return $ergebnis;
    }

    private function gespeichert(SessionInterface $session, string $kundennr, OnboardingDaten $daten): array
    {
        $status = $session->get($this->statusKey($kundennr), []);

        // Fortschritt gilt nur für das Kürzel, mit dem er entstanden ist
        return ($status['kuerzel'] ?? null) === $daten->kuerzel ? ($status['schritte'] ?? []) : [];
    }

    private function vorabpruefung(OnboardingDaten $daten): array
    {
        $praefix = $daten->boxPraefix();
        try {
            $vorhanden = array_values(array_filter(
                array_column($this->storageBoxen->listeAlle(), 'name'),
                fn (string $name) => $name === $praefix || str_starts_with($name, $praefix.'-'),
            ));
        } catch (HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        if ([] !== $vorhanden) {
            return ['zustand' => 'fehler', 'meldung' => sprintf('Bei Hetzner gibt es schon eine Box zum Kürzel %s: %s', $daten->kuerzel, implode(', ', $vorhanden))];
        }

        // VBR nur lesend prüfen; ist VBR nicht erreichbar, lieber abbrechen als blind weitermachen
        try {
            $konflikte = $this->vbr->konflikte($praefix);
        } catch (VbrException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => 'VBR konnte nicht geprüft werden: '.$e->getMessage()];
        }
        if ([] !== $konflikte) {
            return ['zustand' => 'fehler', 'meldung' => sprintf('In VBR gibt es schon Einträge zum Kürzel %s: %s', $daten->kuerzel, implode(', ', $konflikte))];
        }

        // VSPC (Company, Tenant, Login) und Pulse ebenfalls nur lesend prüfen
        try {
            $konflikte = $this->vspc->konflikte((string) $daten->kuerzel, (string) $daten->firma);
        } catch (VspcException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => 'VSPC konnte nicht geprüft werden: '.$e->getMessage()];
        }
        if ([] !== $konflikte) {
            return ['zustand' => 'fehler', 'meldung' => sprintf('In der VSPC gibt es schon Einträge zu %s / %s: %s', $daten->kuerzel, $daten->firma, implode(', ', $konflikte))];
        }

        return ['zustand' => 'erledigt', 'info' => 'Hetzner, VBR, VSPC und Pulse geprüft: frei'];
    }

    private function legeStorageBoxAn(string $kundennr, OnboardingDaten $daten): array
    {
        // Anlegen und Warten auf Hetzner kann länger dauern als das PHP-Standardlimit
        set_time_limit(300);

        $passwort = $this->passwortGenerator->erzeuge();
        try {
            // Hetzner vergibt die Boxnummer (ID) erst beim Anlegen, darum danach umbenennen
            $labels = $this->kundenBackup->labels($kundennr, $daten);
            $box = $this->storageBoxen->legeAn($daten->boxPraefix(), (string) $daten->boxGroesse, $passwort, $labels);
        } catch (HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        $ergebnis = ['zustand' => 'erledigt', 'id' => $box['id'], 'server' => $box['server'], 'benutzer' => $box['username']];
        try {
            $box = $this->storageBoxen->benenneUm($box['id'], $daten->boxName($box['id']));
        } catch (HetznerException|HttpClientException $e) {
            // Box existiert, nur der Name passt nicht: trotzdem Zugangsdaten zeigen, aber als Fehler melden
            $ergebnis['zustand'] = 'fehler';
            $ergebnis['meldung'] = sprintf('Box %s (ID %d) wurde angelegt, aber das Umbenennen ist fehlgeschlagen: %s', $box['name'], $box['id'], $e->getMessage());
        }

        $share = sprintf('\\\\%s\\backup', $box['server']);
        $ergebnis['box'] = $box['name'];
        $ergebnis['info'] = sprintf('%s · %s · Benutzer %s', $box['name'], $box['server'], $box['username']);
        $ergebnis['zugangsdaten'] = [
            'box' => $box['name'],
            'server' => $box['server'],
            'benutzer' => $box['username'],
            'passwort' => $passwort,
            'share' => $share,
        ];

        try {
            $this->protokoll->schreibe((string) $daten->firma, $box, $passwort, $share);
        } catch (\Exception $e) {
            $ergebnis['warnung'] = $e->getMessage().' Zugangsdaten bitte von dieser Seite übernehmen.';
        }

        // Das Passwort ist nur jetzt bekannt, darum das VBR-Credential gleich hier anlegen
        if ('erledigt' === $ergebnis['zustand']) {
            $credential = $this->vbr->legeCredentialAn($box, $passwort, $kundennr);
            if ('fehler' === $credential['zustand']) {
                $ergebnis['zustand'] = 'fehler';
                $ergebnis['meldung'] = $credential['meldung'];
                $ergebnis['vbr_credential_offen'] = true;
            } elseif (isset($credential['id'])) {
                $ergebnis['vbr_credential'] = $credential['id'];
            } else {
                $ergebnis += array_intersect_key($credential, ['probe' => true, 'hinweis' => true]);
            }
        }

        return $ergebnis;
    }

    /** Übernimmt ein von Hand angelegtes, markiertes Credential, nachdem das automatische Anlegen scheiterte */
    private function uebernimmCredential(array $hetzner): array
    {
        try {
            $id = $this->vbr->findeCredential(['id' => $hetzner['id'], 'username' => $hetzner['benutzer']]);
        } catch (VbrException|HetznerException|HttpClientException $e) {
            return ['meldung' => 'VBR: '.$e->getMessage()] + $hetzner;
        }
        if (null === $id) {
            return $hetzner;
        }
        unset($hetzner['vbr_credential_offen'], $hetzner['meldung']);

        return ['zustand' => 'erledigt', 'vbr_credential' => $id] + $hetzner;
    }
}

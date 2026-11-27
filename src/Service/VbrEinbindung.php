<?php

namespace App\Service;

use App\Hetzner\HetznerException;
use App\Hetzner\StorageBoxClient;
use App\Vbr\VbrClient;
use App\Vbr\VbrException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Bindet Hetzner-Boxen als SMB-Repository in VBR ein und entfernt sie wieder – PRODUKTIVSYSTEM.
 *
 * - Mit VBR_SCHREIBEN=0 (Standard) wird nichts gesendet; die Schritte melden als "Probe",
 *   was sie anlegen bzw. löschen würden.
 * - Angelegte Objekte tragen die Markierung [backupboarding] in der Beschreibung, ihre IDs
 *   stehen zusätzlich als Labels an der Hetzner-Box.
 * - Entfernt wird nur, was über diese Labels zur Box gehört UND markiert ist (Prüfung in VbrClient).
 *
 * Alle Methoden geben ein Schritt-Ergebnis zurück: ['zustand' => 'erledigt'|'fehler', ...].
 */
final class VbrEinbindung
{
    public function __construct(
        private readonly VbrClient $vbr,
        private readonly KundenBackup $kundenBackup,
        private readonly StorageBoxClient $storageBoxen,
    ) {
    }

    public static function sharePfad(string $server): string
    {
        return sprintf('\\\\%s\\backup', $server);
    }

    private static function beschreibung(string $boxName, string $kundennr): string
    {
        return sprintf('%s · Kunde %s', $boxName, $kundennr);
    }

    /**
     * Nur lesend: gibt es in VBR schon Repositories oder Credentials zu diesem Box-Präfix?
     *
     * @return list<string> gefundene Konflikte (leer = frei)
     */
    public function konflikte(string $praefix): array
    {
        $konflikte = [];
        foreach ($this->vbr->repositories() as $r) {
            $name = (string) ($r['name'] ?? '');
            if ($name === $praefix || str_starts_with($name, $praefix.'-')) {
                $konflikte[] = 'Repository '.$name;
            }
        }
        foreach ($this->vbr->credentials() as $c) {
            if (preg_match('/(^|[^A-Z0-9-])'.preg_quote($praefix, '/').'(-|\b)/', (string) ($c['description'] ?? ''))) {
                $konflikte[] = sprintf('Credential %s (%s)', $c['username'] ?? '?', $c['description']);
            }
        }

        return $konflikte;
    }

    /** Onboarding: Credential für die neue Box anlegen (Passwort ist nur jetzt bekannt) */
    public function legeCredentialAn(array $box, string $passwort, string $kundennr): array
    {
        $spec = $this->vbr->credentialSpec($box['username'], self::beschreibung($box['name'], $kundennr));
        if (!$this->vbr->darfSchreiben()) {
            return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf('Probe – würde in VBR anlegen: Credential „%s“, Beschreibung „%s“', $spec['username'], $spec['description'])];
        }

        try {
            $credential = $this->vbr->legeCredentialAn($spec, $passwort);
            $this->kundenBackup->merkeVbrId($box['id'], KundenBackup::LABEL_VBR_CREDENTIAL, $credential['id']);
        } catch (VbrException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => sprintf(
                'Box %s ist angelegt, aber das VBR-Credential nicht: %s. Bitte in VBR von Hand anlegen (Benutzer %s, Beschreibung „%s“) und den Schritt wiederholen.',
                $box['name'], $e->getMessage(), $spec['username'], $spec['description'],
            )];
        }

        return ['zustand' => 'erledigt', 'id' => $credential['id']];
    }

    /**
     * Onboarding, falls das Credential beim ersten Versuch scheiterte: ein von Hand angelegtes,
     * markiertes Credential für diesen Box-Benutzer übernehmen.
     */
    public function findeCredential(array $box): ?string
    {
        foreach ($this->vbr->credentials() as $c) {
            if (($c['username'] ?? null) === $box['username'] && VbrClient::istVonDieserApp($c)) {
                $this->kundenBackup->merkeVbrId($box['id'], KundenBackup::LABEL_VBR_CREDENTIAL, $c['id']);

                return $c['id'];
            }
        }

        return null;
    }

    /** Eine frische Hetzner-Box ist für VBR erst nach einigen Minuten per SMB erreichbar */
    private const WARTEN_AUF_SHARE_SEKUNDEN = 300;
    private const WARTEN_AUF_SHARE_ABSTAND = 20;

    /** Onboarding: SMB-Repository für die Box anlegen */
    public function legeRepositoryAn(int $boxId, string $boxName, string $server, ?string $credentialId, string $kundennr): array
    {
        set_time_limit(self::WARTEN_AUF_SHARE_SEKUNDEN + 300);
        try {
            if (null !== $this->vbr->findeRepository($boxName)) {
                return ['zustand' => 'fehler', 'meldung' => sprintf('In VBR gibt es schon ein Repository %s. Es wurde nichts angelegt.', $boxName)];
            }
            $spec = $this->vbr->smbRepositorySpec($boxName, self::sharePfad($server), $credentialId ?? '‹ID des neuen Credentials›', self::beschreibung($boxName, $kundennr));

            if (!$this->vbr->darfSchreiben()) {
                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf(
                    'Probe – würde in VBR anlegen: SMB-Repository „%s“ auf %s, 4 Tasks, Per-VM, Gateway automatisch, Beschreibung „%s“',
                    $spec['name'], $spec['share']['sharePath'], $spec['description'],
                )];
            }
            if (null === $credentialId) {
                return ['zustand' => 'fehler', 'meldung' => 'Kein VBR-Credential zur Box bekannt. Es wurde nichts angelegt.'];
            }

            $repo = $this->legeAnSobaldErreichbar($spec);
            $this->kundenBackup->merkeVbrId($boxId, KundenBackup::LABEL_VBR_REPOSITORY, $repo['id']);
        } catch (VbrException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'id' => $repo['id'], 'info' => sprintf('Repository %s angelegt', $boxName)];
    }

    /**
     * VBR lehnt das Repository ab, solange die neue Box noch nicht per SMB erreichbar ist
     * ("Cannot connect to share …"). Dann in Abständen erneut versuchen; jeder andere Fehler bricht sofort ab.
     * Bei dieser Ablehnung legt VBR nichts an, ein neuer Versuch ist also gefahrlos.
     */
    private function legeAnSobaldErreichbar(array $spec): array
    {
        $ende = time() + self::WARTEN_AUF_SHARE_SEKUNDEN;
        while (true) {
            try {
                return $this->vbr->legeRepositoryAn($spec);
            } catch (VbrException $e) {
                if (!str_contains($e->getMessage(), 'Cannot connect to share') || time() + self::WARTEN_AUF_SHARE_ABSTAND > $ende) {
                    throw $e;
                }
            }
            sleep(self::WARTEN_AUF_SHARE_ABSTAND);
        }
    }

    /**
     * Offboarding: Repository und Credential der Box entfernen – nur Objekte, deren IDs an der
     * Box stehen und die als von dieser App angelegt markiert sind. Backup-Dateien auf der Box
     * löscht VBR dabei nicht (die Box selbst wird im nächsten Schritt gelöscht).
     */
    public function entferne(int $boxId, string $kundennr): array
    {
        set_time_limit(300);
        try {
            $box = $this->storageBoxen->hole($boxId);
            if (null === $box) {
                return ['zustand' => 'erledigt', 'info' => 'Box gibt es nicht mehr – in VBR nichts entfernt'];
            }
            if (!KundenBackup::gehoertZu($box, $kundennr)) {
                return ['zustand' => 'fehler', 'meldung' => 'Box gehört nicht zu diesem Kunden. Es wurde nichts entfernt.'];
            }

            $repoId = $box['labels'][KundenBackup::LABEL_VBR_REPOSITORY] ?? null;
            $credId = $box['labels'][KundenBackup::LABEL_VBR_CREDENTIAL] ?? null;
            if (null === $repoId && null === $credId) {
                return ['zustand' => 'erledigt', 'hinweis' => 'Box hat keine von dieser App angelegten VBR-Objekte – in VBR wurde nichts entfernt. Ein von Hand angelegtes Repository bitte von Hand entfernen.'];
            }

            $plan = [];
            if (null !== $repoId) {
                $repo = $this->vbr->repository($repoId);
                $this->pruefeVorab($repo, $repoId, 'name', $box['name'], 'Repository');
                $plan[] = 'Repository „'.$repo['name'].'“';
            }
            if (null !== $credId) {
                $cred = $this->vbr->credential($credId);
                $this->pruefeVorab($cred, $credId, 'username', $box['username'], 'Credential');
                $plan[] = 'Credential „'.$cred['username'].'“';
            }

            if (!$this->vbr->darfSchreiben()) {
                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => 'Probe – würde in VBR entfernen: '.implode(' und ', $plan)];
            }

            // Erst das Repository (es verwendet das Credential), dann das Credential
            if (null !== $repoId) {
                $this->vbr->loescheRepository($repoId, $box['name']);
            }
            if (null !== $credId) {
                $this->vbr->loescheCredential($credId, $box['username']);
            }
        } catch (VbrException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'info' => 'Aus VBR entfernt: '.implode(' und ', $plan)];
    }

    /** Dieselbe Prüfung wie beim Löschen, damit auch die Probe ehrlich meldet, ob gelöscht werden dürfte */
    private function pruefeVorab(array $objekt, string $id, string $feld, string $erwartet, string $art): void
    {
        if (($objekt['id'] ?? null) !== $id || ($objekt[$feld] ?? null) !== $erwartet) {
            throw new VbrException(sprintf('VBR: %s %s passt nicht zu %s – nichts entfernt.', $art, $id, $erwartet));
        }
        if (!VbrClient::istVonDieserApp($objekt)) {
            throw new VbrException(sprintf('VBR: %s %s wurde nicht von dieser App angelegt – nichts entfernt.', $art, $erwartet));
        }
    }
}

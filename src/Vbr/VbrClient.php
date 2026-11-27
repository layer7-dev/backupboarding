<?php

namespace App\Vbr;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Zugriff auf die Veeam Backup & Replication REST API (Port 9419) – PRODUKTIVSYSTEM.
 *
 * Anmeldung per OAuth2 (grant_type=password) mit dem Dienstkonto aus .env.local.
 * Das Zugriffstoken gilt nur kurz und wird bei Bedarf neu geholt.
 * Zertifikat: siehe vbr.client in config/packages/framework.yaml (Public-Key-Pinning).
 *
 * Schutzregeln:
 *  - Schreiben nur, wenn VBR_SCHREIBEN=1 (sonst VbrException, die Abläufe zeigen vorher eine Probe an).
 *  - Alles, was diese App anlegt, bekommt eine Beschreibung mit MARKIERUNG am Anfang.
 *  - Gelöscht wird nur ein Objekt, dessen ID, Name und Markierung passen. Alles andere
 *    (z. B. die von Hand angelegten Kunden-Repos) kann über diese Klasse nicht gelöscht werden.
 */
final class VbrClient
{
    /** Anfang der Beschreibung aller Objekte, die diese App in VBR anlegt */
    public const MARKIERUNG = '[backupboarding]';

    private ?string $token = null;
    private int $tokenGueltigBis = 0;

    public function __construct(
        #[Autowire(service: 'vbr.client')]
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'VBR_USERNAME')]
        private readonly string $benutzer,
        #[Autowire(env: 'VBR_PASSWORD')]
        private readonly string $passwort,
        #[Autowire(env: 'bool:VBR_SCHREIBEN')]
        private readonly bool $schreiben,
    ) {
    }

    /** Ob Schreibzugriffe erlaubt sind (VBR_SCHREIBEN=1). Sonst laufen die Schritte als Probe. */
    public function darfSchreiben(): bool
    {
        return $this->schreiben;
    }

    public static function istVonDieserApp(array $objekt): bool
    {
        return str_starts_with((string) ($objekt['description'] ?? ''), self::MARKIERUNG);
    }

    // ---- lesen -------------------------------------------------------------

    /** Version und Name des Backup-Servers */
    public function serverInfo(): array
    {
        return $this->get('api/v1/serverInfo');
    }

    /** @return list<array> Backup-Repositories (inkl. SMB, Scale-Out separat) */
    public function repositories(): array
    {
        return $this->alle('api/v1/backupInfrastructure/repositories');
    }

    /** Vollständige Einstellungen eines Repositories */
    public function repository(string $id): array
    {
        return $this->get('api/v1/backupInfrastructure/repositories/'.rawurlencode($id));
    }

    /** @return list<array> Hinterlegte Zugangsdaten (ohne Passwörter) */
    public function credentials(): array
    {
        return $this->alle('api/v1/credentials');
    }

    public function credential(string $id): array
    {
        return $this->get('api/v1/credentials/'.rawurlencode($id));
    }

    /** @return list<array> Verwaltete Server (Gateway-/Mount-Server-Kandidaten) */
    public function verwalteteServer(): array
    {
        return $this->alle('api/v1/backupInfrastructure/managedServers');
    }

    /** Ein Repository über seinen exakten Namen, null wenn es keins gibt */
    public function findeRepository(string $name): ?array
    {
        foreach ($this->repositories() as $r) {
            if (($r['name'] ?? null) === $name) {
                return $r;
            }
        }

        return null;
    }

    // ---- Daten für neue Objekte (auch für die Probe-Anzeige) ----------------

    /** Credential-Daten für den SMB-Zugang einer Hetzner-Box (ohne Passwort) */
    public function credentialSpec(string $boxBenutzer, string $beschreibung): array
    {
        return [
            'type' => 'Standard',
            'username' => $boxBenutzer,
            'description' => self::MARKIERUNG.' '.$beschreibung,
        ];
    }

    /**
     * SMB-Repository-Daten, Einstellungen wie bei den bestehenden STBX-Repos (Stand 2026-11-27):
     * 4 Tasks, kein Bandbreitenlimit, Per-VM-Dateien, Gateway automatisch, Mount-Server = Backup-Server.
     */
    public function smbRepositorySpec(string $name, string $sharePfad, string $credentialsId, string $beschreibung): array
    {
        return [
            'type' => 'Smb',
            'name' => $name,
            'description' => self::MARKIERUNG.' '.$beschreibung,
            'share' => [
                'sharePath' => $sharePfad,
                'credentialsId' => $credentialsId,
                'gatewayServer' => ['autoSelectEnabled' => true, 'gatewayServerIds' => []],
            ],
            'repository' => [
                'taskLimitEnabled' => true,
                'maxTaskCount' => 4,
                'readWriteLimitEnabled' => false,
                'readWriteRate' => 0,
                'advancedSettings' => [
                    'RotatedDriveCleanupMode' => 'Disabled',
                    'alignDataBlocks' => true,
                    'decompressBeforeStoring' => false,
                    'rotatedDrives' => false,
                    'perVmBackup' => true,
                ],
            ],
            'mountServer' => [
                'mountServerId' => $this->backupServerId(),
                'writeCacheFolder' => 'C:\\ProgramData\\Veeam\\Backup\\IRCache\\',
                'vPowerNFSEnabled' => true,
                'vPowerNFSPortSettings' => ['mountPort' => 1063, 'vPowerNFSPort' => 2049],
            ],
        ];
    }

    /** ID des Backup-Servers selbst (einziger Windows-Host) – dient als Mount-Server */
    public function backupServerId(): string
    {
        $windows = array_values(array_filter($this->verwalteteServer(), fn (array $s) => 'WindowsHost' === ($s['type'] ?? null)));
        if (1 !== count($windows)) {
            throw new VbrException(sprintf('VBR: Mount-Server nicht eindeutig (%d Windows-Server). Bitte Einstellung prüfen.', count($windows)));
        }

        return $windows[0]['id'];
    }

    // ---- schreiben (nur mit VBR_SCHREIBEN=1) --------------------------------

    /** Legt ein Credential an und gibt es zurück (mit id) */
    public function legeCredentialAn(array $spec, string $passwort): array
    {
        $this->pruefeSchreiben($spec['description'] ?? null);

        return $this->auswerten($this->client->request('POST', 'api/v1/credentials', [
            'auth_bearer' => $this->token(),
            'json' => $spec + ['password' => $passwort],
        ]));
    }

    /** Legt ein Repository an, wartet auf VBR und gibt das neue Repository zurück */
    public function legeRepositoryAn(array $spec, int $wartezeitSekunden = 180): array
    {
        $this->pruefeSchreiben($spec['description'] ?? null);
        if (null !== $this->findeRepository($spec['name'])) {
            throw new VbrException(sprintf('VBR: Repository %s gibt es schon – nichts angelegt.', $spec['name']));
        }

        $sitzung = $this->auswerten($this->client->request('POST', 'api/v1/backupInfrastructure/repositories', [
            'auth_bearer' => $this->token(),
            'json' => $spec,
        ]));
        $this->warteAufSitzung($sitzung, $wartezeitSekunden);

        return $this->findeRepository($spec['name'])
            ?? throw new VbrException(sprintf('VBR meldet Erfolg, aber Repository %s ist nicht zu finden.', $spec['name']));
    }

    /** Löscht ein Repository – nur wenn ID, Name und Markierung passen. Backup-Dateien bleiben liegen. */
    public function loescheRepository(string $id, string $erwarteterName, int $wartezeitSekunden = 180): void
    {
        $repo = $this->repository($id);
        $this->pruefeLoeschbar($repo, $id, 'name', $erwarteterName, 'Repository');

        $antwort = $this->client->request('DELETE', 'api/v1/backupInfrastructure/repositories/'.rawurlencode($id), ['auth_bearer' => $this->token()]);
        $daten = 204 === $antwort->getStatusCode() ? [] : $this->auswerten($antwort);
        if (isset($daten['sessionType']) || isset($daten['state'])) {
            $this->warteAufSitzung($daten, $wartezeitSekunden);
        }
    }

    /** Löscht ein Credential – nur wenn ID, Benutzer und Markierung passen */
    public function loescheCredential(string $id, string $erwarteterBenutzer): void
    {
        $credential = $this->credential($id);
        $this->pruefeLoeschbar($credential, $id, 'username', $erwarteterBenutzer, 'Credential');

        $antwort = $this->client->request('DELETE', 'api/v1/credentials/'.rawurlencode($id), ['auth_bearer' => $this->token()]);
        if (204 !== $antwort->getStatusCode()) {
            $this->auswerten($antwort);
        }
    }

    private function pruefeSchreiben(?string $beschreibung): void
    {
        if (!$this->schreiben) {
            throw new VbrException('VBR: Schreiben ist ausgeschaltet (VBR_SCHREIBEN=0).');
        }
        if (!str_starts_with((string) $beschreibung, self::MARKIERUNG)) {
            throw new VbrException('VBR: neue Objekte müssen als von dieser App angelegt markiert sein.');
        }
    }

    /** Schutz vor dem Löschen fremder Objekte */
    private function pruefeLoeschbar(array $objekt, string $id, string $feld, string $erwartet, string $art): void
    {
        $this->pruefeSchreiben(self::MARKIERUNG);
        if (($objekt['id'] ?? null) !== $id || ($objekt[$feld] ?? null) !== $erwartet) {
            throw new VbrException(sprintf('VBR: %s %s passt nicht zu %s – nichts gelöscht.', $art, $id, $erwartet));
        }
        if (!self::istVonDieserApp($objekt)) {
            throw new VbrException(sprintf('VBR: %s %s wurde nicht von dieser App angelegt – nichts gelöscht.', $art, $erwartet));
        }
    }

    /** Wartet, bis eine VBR-Sitzung (asynchroner Auftrag) beendet ist */
    private function warteAufSitzung(array $sitzung, int $wartezeitSekunden): void
    {
        $id = $sitzung['id'] ?? throw new VbrException('VBR: Auftrag ohne Sitzungs-ID');
        $ende = time() + $wartezeitSekunden;
        while ('Stopped' !== ($sitzung['state'] ?? null)) {
            if (time() >= $ende) {
                throw new VbrException(sprintf('VBR hat den Auftrag nach %d Sekunden nicht abgeschlossen. Bitte in der Konsole prüfen (Sitzung %s).', $wartezeitSekunden, $id));
            }
            sleep(2);
            $sitzung = $this->get('api/v1/sessions/'.rawurlencode($id));
        }

        $ergebnis = $sitzung['result']['result'] ?? 'Unknown';
        if ('Success' !== $ergebnis && 'Warning' !== $ergebnis) {
            throw new VbrException(sprintf('VBR: Auftrag fehlgeschlagen (%s): %s', $ergebnis, $sitzung['result']['message'] ?? 'keine Meldung'));
        }
    }

    // ---- intern ------------------------------------------------------------

    private function get(string $pfad, array $query = []): array
    {
        $antwort = $this->client->request('GET', $pfad, [
            'auth_bearer' => $this->token(),
            'query' => $query,
        ]);

        return $this->auswerten($antwort);
    }

    /** Alle Einträge einer Liste, folgt der Paginierung (skip/limit) */
    private function alle(string $pfad): array
    {
        $eintraege = [];
        $skip = 0;
        do {
            $daten = $this->get($pfad, ['skip' => $skip, 'limit' => 200]);
            $seite = $daten['data'] ?? [];
            array_push($eintraege, ...$seite);
            $skip += count($seite);
            $total = $daten['pagination']['total'] ?? $skip;
        } while ($skip < $total && [] !== $seite);

        return $eintraege;
    }

    private function token(): string
    {
        if (null !== $this->token && time() < $this->tokenGueltigBis) {
            return $this->token;
        }
        if ('' === $this->benutzer || '' === $this->passwort) {
            throw new VbrException('VBR: VBR_USERNAME/VBR_PASSWORD fehlen in .env.local');
        }

        $daten = $this->auswerten($this->client->request('POST', 'api/oauth2/token', [
            'body' => [
                'grant_type' => 'password',
                'username' => $this->benutzer,
                'password' => $this->passwort,
            ],
        ]));
        if (empty($daten['access_token'])) {
            throw new VbrException('VBR: Anmeldung lieferte kein Zugriffstoken');
        }
        $this->token = $daten['access_token'];
        // 60 s Puffer, damit das Token nicht mitten in einer Anfrage abläuft
        $this->tokenGueltigBis = time() + max(60, (int) ($daten['expires_in'] ?? 900) - 60);

        return $this->token;
    }

    private function auswerten(ResponseInterface $antwort): array
    {
        $status = $antwort->getStatusCode();
        $daten = $antwort->toArray(false);
        if ($status >= 300) {
            throw new VbrException(sprintf('VBR API: %s (%d)', $daten['message'] ?? $daten['error_description'] ?? $daten['errorCode'] ?? 'unbekannter Fehler', $status));
        }

        return $daten;
    }
}

<?php

namespace App\Vbr;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Zugriff auf die Veeam Backup & Replication REST API (Port 9419).
 *
 * Anmeldung per OAuth2 (grant_type=password) mit dem Dienstkonto aus .env.local.
 * Das Zugriffstoken gilt nur kurz und wird bei Bedarf neu geholt.
 * Zertifikat: siehe vbr.client in config/packages/framework.yaml (Public-Key-Pinning).
 */
final class VbrClient
{
    private ?string $token = null;
    private int $tokenGueltigBis = 0;

    public function __construct(
        #[Autowire(service: 'vbr.client')]
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'VBR_USERNAME')]
        private readonly string $benutzer,
        #[Autowire(env: 'VBR_PASSWORD')]
        private readonly string $passwort,
    ) {
    }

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

    /** @return list<array> Hinterlegte Zugangsdaten (ohne Passwörter) */
    public function credentials(): array
    {
        return $this->alle('api/v1/credentials');
    }

    /** @return list<array> Verwaltete Server (Gateway-/Mount-Server-Kandidaten) */
    public function verwalteteServer(): array
    {
        return $this->alle('api/v1/backupInfrastructure/managedServers');
    }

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

    private function auswerten(\Symfony\Contracts\HttpClient\ResponseInterface $antwort): array
    {
        $status = $antwort->getStatusCode();
        $daten = $antwort->toArray(false);
        if ($status >= 300) {
            throw new VbrException(sprintf('VBR API: %s (%d)', $daten['message'] ?? $daten['error_description'] ?? $daten['errorCode'] ?? 'unbekannter Fehler', $status));
        }

        return $daten;
    }
}

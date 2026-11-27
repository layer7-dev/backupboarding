<?php

namespace App\Vspc;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lesender Zugriff auf die Veeam Service Provider Console (REST API v3).
 */
final class VspcClient
{
    public function __construct(
        #[Autowire(service: 'vspc.client')]
        private readonly HttpClientInterface $client,
    ) {
    }

    /**
     * Letzte Aktivität der Cloud-Connect-Tenants je Repository-Name (= Box-Name).
     *
     * Weg: Backup-Ressource (Tenant ↔ Repository-UID) → Repository-Name; Tenant → lastActive.
     * Liegen mehrere Tenants auf einem Repository, zählt die jüngste Aktivität.
     *
     * @return array<string, array{tenant: string, letzteAktivitaet: ?\DateTimeImmutable}>
     */
    public function aktivitaetJeRepository(): array
    {
        $tenants = [];
        $repositories = [];
        foreach ($this->alle('infrastructure/sites') as $site) {
            foreach ($this->alle('infrastructure/sites/'.$site['siteUid'].'/tenants') as $t) {
                $tenants[$t['instanceUid']] = [
                    'tenant' => $t['name'],
                    'letzteAktivitaet' => empty($t['lastActive']) ? null : new \DateTimeImmutable($t['lastActive']),
                ];
            }
            foreach ($this->alle('infrastructure/backupServers/'.$site['backupServerUid'].'/repositories') as $r) {
                $repositories[$r['instanceUid']] = $r['name'];
            }
        }

        $ergebnis = [];
        foreach ($this->alle('infrastructure/sites/tenants/backupResources') as $ressource) {
            $tenant = $tenants[$ressource['tenantUid']] ?? null;
            $repo = $repositories[$ressource['repositoryUid']] ?? null;
            if (null === $tenant || null === $repo) {
                continue;
            }
            $bisher = $ergebnis[$repo]['letzteAktivitaet'] ?? null;
            if (!isset($ergebnis[$repo]) || ($tenant['letzteAktivitaet'] && (!$bisher || $tenant['letzteAktivitaet'] > $bisher))) {
                $ergebnis[$repo] = $tenant;
            }
        }

        return $ergebnis;
    }

    /** Alle Einträge einer Liste, folgt der Paginierung (limit/offset) */
    private function alle(string $pfad): array
    {
        $eintraege = [];
        $offset = 0;
        do {
            $antwort = $this->client->request('GET', $pfad, ['query' => ['limit' => 500, 'offset' => $offset]]);
            $daten = $antwort->toArray(false);
            if ($antwort->getStatusCode() >= 300) {
                throw new VspcException(sprintf('VSPC API: %s (%d)', $daten['errors'][0]['message'] ?? 'unbekannter Fehler', $antwort->getStatusCode()));
            }
            array_push($eintraege, ...$daten['data']);
            $offset += count($daten['data']);
            $total = $daten['meta']['pagingInfo']['total'] ?? $offset;
        } while ($offset < $total && [] !== $daten['data']);

        return $eintraege;
    }
}

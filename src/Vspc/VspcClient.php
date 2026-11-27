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

    /**
     * Nur lesend: gibt es zu Kürzel oder Firmenname schon etwas in VSPC/Cloud Connect/Pulse?
     * Geprüft werden (Gross-/Kleinschreibung egal):
     *  - Company mit gleichem Namen
     *  - Cloud-Connect-Tenant mit Namen = Kürzel (so heissen die Tenants bisher)
     *  - Portal-Benutzer mit Namen = Kürzel (Company-Login)
     *  - Pulse-Company mit gleichem Namen
     *
     * @return list<string> gefundene Konflikte (leer = frei)
     */
    public function konflikte(string $kuerzel, string $firma): array
    {
        $kuerzel = mb_strtolower($kuerzel);
        $firma = mb_strtolower(trim($firma));
        $konflikte = [];

        foreach ($this->alle('organizations/companies') as $c) {
            if (mb_strtolower(trim($c['name'])) === $firma) {
                $konflikte[] = 'Company „'.$c['name'].'“';
            }
        }
        foreach ($this->alle('infrastructure/sites/tenants') as $t) {
            if (mb_strtolower($t['name']) === $kuerzel) {
                $konflikte[] = 'Cloud-Connect-Tenant „'.$t['name'].'“';
            }
        }
        foreach ($this->alle('users') as $u) {
            if (mb_strtolower($u['userName']) === $kuerzel) {
                $konflikte[] = 'Portal-Benutzer „'.$u['userName'].'“ ('.$u['role'].')';
            }
        }
        foreach ($this->alle('pulse/tenants') as $p) {
            if (mb_strtolower(trim($p['name'])) === $firma) {
                $konflikte[] = 'Pulse-Company „'.$p['name'].'“';
            }
        }

        return array_values(array_unique($konflikte));
    }

    /** Die eine Cloud-Connect-Site (veeam.l7cloud.io); bei mehreren lieber abbrechen als raten */
    public function site(): array
    {
        $sites = $this->alle('infrastructure/sites');
        if (1 !== count($sites)) {
            throw new VspcException(sprintf('VSPC: %d Sites gefunden, erwartet genau eine.', count($sites)));
        }

        return $sites[0];
    }

    /** UID des Abo-Plans "Default subscription plan" */
    public function standardAboPlan(): string
    {
        foreach ($this->alle('subscriptionPlans') as $plan) {
            if ('Default subscription plan' === $plan['name']) {
                return $plan['instanceUid'];
            }
        }
        throw new VspcException('VSPC: Abo-Plan „Default subscription plan“ nicht gefunden.');
    }

    /** Kennt die VSPC das Repository schon? (Sie übernimmt neue VBR-Repos erst nach einer Weile) */
    public function kenntRepository(string $backupServerUid, string $repositoryUid): bool
    {
        foreach ($this->alle('infrastructure/backupServers/'.rawurlencode($backupServerUid).'/repositories') as $r) {
            if ($r['instanceUid'] === $repositoryUid) {
                return true;
            }
        }

        return false;
    }

    /** Der eine Pulse-Vertrag (Rental); bei mehreren lieber abbrechen als raten */
    public function pulseVertrag(): array
    {
        $vertraege = $this->alle('pulse/contracts');
        if (1 !== count($vertraege)) {
            throw new VspcException(sprintf('Pulse: %d Verträge gefunden, erwartet genau einer.', count($vertraege)));
        }

        return $vertraege[0];
    }

    /** Ein Pulse-Produkt mit seinen Workloads (Punkte je Instanz = multiplier) */
    public function pulseProdukt(string $productId): array
    {
        foreach ($this->alle('pulse/products') as $produkt) {
            if ($produkt['productId'] === $productId) {
                return $produkt;
            }
        }
        throw new VspcException(sprintf('Pulse: Produkt %s nicht gefunden.', $productId));
    }

    /** Die Pulse-Company, auf die eine Company gemappt ist, oder null */
    public function pulseTenantDerCompany(string $companyUid): ?array
    {
        foreach ($this->alle('pulse/tenants') as $t) {
            if (($t['mappedMasterOrganizationUid'] ?? null) === $companyUid || in_array($companyUid, $t['mergedOrganizationUids'] ?? [], true)) {
                return $t;
            }
        }

        return null;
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

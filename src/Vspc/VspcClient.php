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
     * Backup-Jobs der Kunden-VBRs, die in die Cloud (auf eine STBX-Box) sichern, je Box-Name.
     * Quelle: die VSPC kennt die Jobs aller an sie angebundenen Kunden-VBRs; Ziel steht in "destination"
     * (z. B. "veeam.l7cloud.io\STBX-IMS-642614"). Der zentrale VBR liefert diese Stati nicht über die API.
     *
     * @return array<string, list<array{name: string, status: string, typ: string, letzterLauf: ?string, ende: ?string, server: string, serverStatus: string}>>
     */
    public function cloudJobsJeRepository(): array
    {
        $server = [];
        foreach ($this->alle('infrastructure/backupServers') as $b) {
            $server[$b['instanceUid']] = ['name' => $b['name'], 'status' => $b['status'] ?? 'Unknown'];
        }

        $ergebnis = [];
        foreach ($this->alle('infrastructure/backupServers/jobs') as $j) {
            if (!preg_match('/STBX-[A-Za-z0-9]+-\d+/', (string) ($j['destination'] ?? ''), $treffer)) {
                continue;
            }
            $ergebnis[$treffer[0]][] = [
                'name' => (string) $j['name'],
                'status' => (string) ($j['status'] ?? 'None'),
                'typ' => (string) ($j['type'] ?? ''),
                'letzterLauf' => $j['lastRun'] ?? null,
                'ende' => $j['lastEndTime'] ?? null,
                'server' => $server[$j['backupServerUid']]['name'] ?? '?',
                'serverStatus' => $server[$j['backupServerUid']]['status'] ?? 'Unknown',
            ];
        }

        return $ergebnis;
    }

    /**
     * Nur lesend: gibt es zu Kürzel oder Firmenname schon etwas in VSPC/Cloud Connect/Pulse?
     * Geprüft werden (Gross-/Kleinschreibung egal):
     *  - Company mit gleichem Namen
     *  - Cloud-Connect-Tenant mit Namen = Kürzel (so heissen die Tenants bisher)
     *  - Portal-Benutzer mit Namen = Kürzel (Company-Login)
     *  - Pulse-Company mit gleichem Namen, sofern sie schon gemappt ist (ungemappte wird übernommen)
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
        // Eine ungemappte Pulse-Company gleichen Namens ist kein Konflikt: sie wird übernommen
        foreach ($this->alle('pulse/tenants') as $p) {
            if (mb_strtolower(trim($p['name'])) === $firma && 'NotMapped' !== ($p['mappingStatus'] ?? null)) {
                $konflikte[] = 'Pulse-Company „'.$p['name'].'“ ('.($p['mappingStatus'] ?? '?').')';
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

    /**
     * Ungemappte Pulse-Company mit genau diesem Namen (Gross-/Kleinschreibung egal), die beim Onboarding
     * übernommen werden kann. Bei mehreren gleichnamigen lieber abbrechen als raten.
     */
    public function ungemapptePulseCompany(string $firma): ?array
    {
        $firma = mb_strtolower(trim($firma));
        $treffer = array_values(array_filter(
            $this->alle('pulse/tenants'),
            fn (array $p) => mb_strtolower(trim($p['name'])) === $firma && 'NotMapped' === ($p['mappingStatus'] ?? null),
        ));
        if (count($treffer) > 1) {
            throw new VspcException(sprintf('Pulse: %d ungemappte Companies „%s“ – bitte von Hand mappen.', count($treffer), $treffer[0]['name']));
        }

        return $treffer[0] ?? null;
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

<?php

namespace App\Vspc;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Schreibender Zugriff auf die VSPC (REST API v3, VSPC 9.2) – PRODUKTIVSYSTEM.
 *
 * Schutzregeln (wie bei VbrClient):
 *  - Schreiben nur, wenn VSPC_SCHREIBEN=1, sonst VspcException.
 *  - Neue Companies tragen MARKIERUNG am Anfang der Notizen, neue Tenants am Anfang der Beschreibung.
 *  - Gelöscht wird nur ein Objekt, dessen ID, Name und Markierung passen.
 *  - Eine Company wird nur gelöscht, wenn ihr kein Tenant mehr zugeordnet ist
 *    (Veeam-Empfehlung; sonst würden Agenten der Tenants mit entfernt).
 *  - Beim Löschen: deleteBackups=false und removeAllAgents=false – die Daten verschwinden
 *    ohnehin mit der Hetzner-Box, beim Kunden wird nichts deinstalliert.
 */
final class VspcSchreiber
{
    public const MARKIERUNG = '[backupboarding]';

    public function __construct(
        #[Autowire(service: 'vspc_schreiben.client')]
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'bool:VSPC_SCHREIBEN')]
        private readonly bool $schreiben,
    ) {
    }

    public function darfSchreiben(): bool
    {
        return $this->schreiben;
    }

    public static function istMarkiert(?string $text): bool
    {
        return str_starts_with((string) $text, self::MARKIERUNG);
    }

    // ---- lesen (mit dem schreibenden Token, für die Prüfungen vor dem Ändern) ----

    public function company(string $uid): array
    {
        return $this->anfrage('GET', 'organizations/companies/'.rawurlencode($uid));
    }

    /** Organisationsdaten einer Company (enthält die Notizen mit der Markierung) */
    public function organisation(string $uid): array
    {
        return $this->anfrage('GET', 'organizations/'.rawurlencode($uid));
    }

    public function tenant(string $uid): array
    {
        return $this->anfrage('GET', 'infrastructure/sites/tenants/'.rawurlencode($uid));
    }

    /** @return list<array> der Company zugeordnete Cloud-Connect-Tenants */
    public function tenantsDerCompany(string $companyUid): array
    {
        return $this->anfrage('GET', 'organizations/companies/'.rawurlencode($companyUid).'/siteResources', ['query' => ['limit' => 500]]);
    }

    // ---- schreiben -------------------------------------------------------------

    /** Legt eine Company an; Passwort kommt nur hier dazu und wird nirgends gespeichert */
    public function legeCompanyAn(array $spec, string $passwort): array
    {
        $this->pruefeSchreiben($spec['organizationInput']['notes'] ?? null);
        $spec['ownerCredentials']['password'] = $passwort;

        return $this->anfrage('POST', 'organizations/companies', ['json' => $spec]);
    }

    public function legeTenantAn(string $siteUid, array $spec, string $passwort): array
    {
        $this->pruefeSchreiben($spec['description'] ?? null);
        $spec['credentials']['password'] = $passwort;

        return $this->anfrage('POST', 'infrastructure/sites/'.rawurlencode($siteUid).'/tenants', ['json' => $spec]);
    }

    public function legeBackupRessourceAn(string $tenantUid, array $spec): array
    {
        $tenant = $this->tenant($tenantUid);
        if (!self::istMarkiert($tenant['description'] ?? null)) {
            throw new VspcException('VSPC: Tenant wurde nicht von dieser App angelegt – keine Ressource zugewiesen.');
        }
        $this->pruefeSchreiben(self::MARKIERUNG);

        return $this->anfrage('POST', 'infrastructure/sites/tenants/'.rawurlencode($tenantUid).'/backupResources', ['json' => $spec]);
    }

    /** Löscht einen Tenant (Backup-Dateien bleiben liegen) – nur wenn ID, Name und Markierung passen */
    public function loescheTenant(string $uid, string $erwarteterName): void
    {
        $this->pruefeTenantLoeschbar($this->tenant($uid), $uid, $erwarteterName);
        $this->pruefeSchreiben(self::MARKIERUNG);

        $this->anfrage('DELETE', 'infrastructure/sites/tenants/'.rawurlencode($uid), ['query' => ['deleteBackups' => 'false']]);
    }

    /** Löscht eine Company – nur wenn markiert, Login passt und kein Tenant mehr zugeordnet ist */
    public function loescheCompany(string $uid, string $erwarteterLogin): void
    {
        $this->pruefeCompanyLoeschbar($uid, $erwarteterLogin, true);
        $this->pruefeSchreiben(self::MARKIERUNG);

        $this->anfrage('DELETE', 'organizations/companies/'.rawurlencode($uid), ['query' => ['removeAllAgents' => 'false']]);
    }

    // ---- Prüfungen (auch für die Probe, damit sie ehrlich meldet) -----------------

    public function pruefeTenantLoeschbar(array $tenant, string $uid, string $erwarteterName): void
    {
        if (($tenant['instanceUid'] ?? null) !== $uid || mb_strtolower((string) ($tenant['name'] ?? '')) !== mb_strtolower($erwarteterName)) {
            throw new VspcException(sprintf('VSPC: Tenant %s passt nicht zu „%s“ – nichts entfernt.', $uid, $erwarteterName));
        }
        if (!self::istMarkiert($tenant['description'] ?? null)) {
            throw new VspcException(sprintf('VSPC: Tenant „%s“ wurde nicht von dieser App angelegt – nichts entfernt.', $erwarteterName));
        }
    }

    /** @param bool $ohneTenants true: zusätzlich verlangen, dass kein Tenant mehr zugeordnet ist */
    public function pruefeCompanyLoeschbar(string $uid, string $erwarteterLogin, bool $ohneTenants): array
    {
        $company = $this->company($uid);
        $organisation = $this->organisation($uid);
        if (($company['instanceUid'] ?? null) !== $uid || mb_strtolower((string) ($company['ownerCredentials']['userName'] ?? '')) !== mb_strtolower($erwarteterLogin)) {
            throw new VspcException(sprintf('VSPC: Company %s passt nicht zum Login „%s“ – nichts entfernt.', $uid, $erwarteterLogin));
        }
        if (!self::istMarkiert($organisation['notes'] ?? null)) {
            throw new VspcException(sprintf('VSPC: Company „%s“ wurde nicht von dieser App angelegt – nichts entfernt.', $company['name'] ?? $uid));
        }
        if ($ohneTenants && [] !== $tenants = $this->tenantsDerCompany($uid)) {
            throw new VspcException(sprintf('VSPC: Company „%s“ hat noch %d Tenant(s) – nichts entfernt.', $company['name'], count($tenants)));
        }

        return $company;
    }

    private function pruefeSchreiben(?string $markierung): void
    {
        if (!$this->schreiben) {
            throw new VspcException('VSPC: Schreiben ist ausgeschaltet (VSPC_SCHREIBEN=0).');
        }
        if (!self::istMarkiert($markierung)) {
            throw new VspcException('VSPC: neue Objekte müssen als von dieser App angelegt markiert sein.');
        }
    }

    // ---- intern ----------------------------------------------------------------

    /**
     * Sendet eine Anfrage und gibt "data" zurück. Antwortet die VSPC mit 202, läuft der Auftrag
     * asynchron: dann über /asyncActions warten und das Ergebnis holen.
     */
    private function anfrage(string $methode, string $pfad, array $optionen = [], int $wartezeitSekunden = 300): array
    {
        $optionen['headers']['X-Request-id'] = self::uuid();
        $antwort = $this->client->request($methode, $pfad, $optionen);

        if (202 === $antwort->getStatusCode()) {
            $ort = $antwort->getHeaders(false)['location'][0] ?? '';
            $aktion = basename(parse_url($ort, \PHP_URL_PATH) ?: $optionen['headers']['X-Request-id']);

            return $this->warteAufAktion($aktion, $wartezeitSekunden);
        }

        return $this->auswerten($antwort);
    }

    private function warteAufAktion(string $aktion, int $wartezeitSekunden): array
    {
        $ende = time() + $wartezeitSekunden;
        do {
            sleep(3);
            $status = $this->auswerten($this->client->request('GET', 'asyncActions/'.rawurlencode($aktion)));
            $zustand = strtolower((string) ($status['status'] ?? ''));
            if ('succeed' === $zustand) {
                $ergebnis = $this->client->request('GET', 'asyncActions/'.rawurlencode($aktion).'/result');

                return 204 === $ergebnis->getStatusCode() ? [] : $this->auswerten($ergebnis);
            }
            if ('failed' === $zustand || 'canceled' === $zustand) {
                $fehler = $this->client->request('GET', 'asyncActions/'.rawurlencode($aktion).'/result')->toArray(false);
                throw new VspcException(sprintf('VSPC: Auftrag %s (%s)', $zustand, $fehler['errors'][0]['message'] ?? 'keine Meldung'));
            }
        } while (time() < $ende);

        throw new VspcException(sprintf('VSPC hat den Auftrag nach %d Sekunden nicht abgeschlossen. Bitte in der VSPC prüfen (Aktion %s).', $wartezeitSekunden, $aktion));
    }

    private function auswerten(ResponseInterface $antwort): array
    {
        $status = $antwort->getStatusCode();
        if (204 === $status) {
            return [];
        }
        $daten = $antwort->toArray(false);
        if ($status >= 300) {
            throw new VspcException(sprintf('VSPC API: %s (%d)', $daten['errors'][0]['message'] ?? $daten['error']['message'] ?? 'unbekannter Fehler', $status));
        }

        return $daten['data'] ?? $daten;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

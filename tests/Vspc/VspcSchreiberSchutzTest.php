<?php

namespace App\Tests\Vspc;

use App\Vspc\VspcException;
use App\Vspc\VspcSchreiber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Schutzregeln des VspcSchreiber gegen eine simulierte VSPC (kein Netzwerk).
 * Protokolliert, welche Anfragen gesendet worden wären.
 */
final class VspcSchreiberSchutzTest extends TestCase
{
    private const TENANT = '841afd7e-5c58-45a1-b1a7-ef4fab6ee182';
    private const COMPANY = '340860bd-bbf5-4dda-8b5d-b7e41ae022ae';

    /** @var list<string> */
    private array $gesendet = [];

    /**
     * @param string $markierung Beschreibung des Tenants bzw. Notizen der Company
     * @param int    $tenants    Anzahl der Company zugeordneten Tenants
     */
    private function schreiber(bool $schreiben, string $markierung, int $tenants = 0): VspcSchreiber
    {
        $antworten = function (string $methode, string $url) use ($markierung, $tenants): MockResponse {
            $pfad = parse_url($url, \PHP_URL_PATH);
            $query = (string) parse_url($url, \PHP_URL_QUERY);
            $this->gesendet[] = $methode.' '.$pfad.('' !== $query && 'GET' !== $methode ? '?'.$query : '');
            $json = fn (array $d) => new MockResponse(json_encode(['data' => $d]));

            return match (true) {
                'DELETE' === $methode => new MockResponse('', ['http_code' => 204]),
                'POST' === $methode => $json(['instanceUid' => 'neu']),
                str_ends_with($pfad, '/tenants/'.self::TENANT) => $json(['instanceUid' => self::TENANT, 'name' => 'dra', 'description' => $markierung]),
                str_ends_with($pfad, '/companies/'.self::COMPANY.'/siteResources') => $json(array_fill(0, $tenants, ['tenantUid' => 'x'])),
                str_ends_with($pfad, '/companies/'.self::COMPANY) => $json(['instanceUid' => self::COMPANY, 'name' => 'IMS Connector System GmbH', 'ownerCredentials' => ['userName' => 'ims']]),
                str_ends_with($pfad, '/organizations/'.self::COMPANY) => $json(['instanceUid' => self::COMPANY, 'notes' => $markierung]),
                default => $json([]),
            };
        };

        return new VspcSchreiber(new MockHttpClient($antworten, 'https://vspc.test:10443/api/v3/'), $schreiben);
    }

    private function aenderungen(): array
    {
        return array_values(array_filter($this->gesendet, fn (string $a) => !str_starts_with($a, 'GET')));
    }

    private function erwarteAbbruch(callable $aktion): void
    {
        try {
            $aktion();
            self::fail('Hätte abbrechen müssen');
        } catch (VspcException) {
        }
        self::assertSame([], $this->aenderungen(), 'Es darf nichts geändert worden sein');
    }

    public function testFremderTenantWirdNieGeloescht(): void
    {
        $vspc = $this->schreiber(true, 'Created by layer7 GmbH in Veeam Service Provider Console at 9/30/2026 5:12 PM');
        $this->erwarteAbbruch(fn () => $vspc->loescheTenant(self::TENANT, 'dra'));
    }

    public function testTenantMitFalschemNamenWirdNichtGeloescht(): void
    {
        $vspc = $this->schreiber(true, '[backupboarding] Kunde 1 · STBX-DRA-1');
        $this->erwarteAbbruch(fn () => $vspc->loescheTenant(self::TENANT, 'anders'));
    }

    public function testFremdeCompanyWirdNieGeloescht(): void
    {
        $vspc = $this->schreiber(true, '');
        $this->erwarteAbbruch(fn () => $vspc->loescheCompany(self::COMPANY, 'ims'));
    }

    public function testCompanyMitTenantWirdNichtGeloescht(): void
    {
        $vspc = $this->schreiber(true, '[backupboarding] Kunde 1 · STBX-IMS-1', 1);
        $this->erwarteAbbruch(fn () => $vspc->loescheCompany(self::COMPANY, 'ims'));
    }

    public function testCompanyMitFalschemLoginWirdNichtGeloescht(): void
    {
        $vspc = $this->schreiber(true, '[backupboarding] Kunde 1 · STBX-IMS-1');
        $this->erwarteAbbruch(fn () => $vspc->loescheCompany(self::COMPANY, 'anders'));
    }

    public function testOhneSchreibschalterWirdNichtsGeaendert(): void
    {
        $vspc = $this->schreiber(false, '[backupboarding] Kunde 1 · STBX-DRA-1');
        $this->erwarteAbbruch(fn () => $vspc->loescheTenant(self::TENANT, 'dra'));
        $this->erwarteAbbruch(fn () => $vspc->loescheCompany(self::COMPANY, 'ims'));
        $this->erwarteAbbruch(fn () => $vspc->legeCompanyAn(['organizationInput' => ['name' => 'X', 'notes' => '[backupboarding] x'], 'ownerCredentials' => ['userName' => 'x']], 'geheim'));
    }

    public function testUnmarkierteCompanyWirdNichtAngelegt(): void
    {
        $vspc = $this->schreiber(true, '');
        $this->erwarteAbbruch(fn () => $vspc->legeCompanyAn(['organizationInput' => ['name' => 'X', 'notes' => 'ohne'], 'ownerCredentials' => ['userName' => 'x']], 'geheim'));
    }

    public function testFremderTenantBekommtKeineRessource(): void
    {
        $vspc = $this->schreiber(true, 'Created by layer7 GmbH');
        $this->erwarteAbbruch(fn () => $vspc->legeBackupRessourceAn(self::TENANT, ['repositoryUid' => 'r']));
    }

    public function testEigenerTenantWirdOhneBackupsGeloescht(): void
    {
        $this->schreiber(true, '[backupboarding] Kunde 1 · STBX-DRA-1')->loescheTenant(self::TENANT, 'DRA');
        self::assertSame(['DELETE /api/v3/infrastructure/sites/tenants/'.self::TENANT.'?deleteBackups=false'], $this->aenderungen());
    }

    public function testEigeneCompanyWirdOhneAgentenGeloescht(): void
    {
        $this->schreiber(true, '[backupboarding] Kunde 1 · STBX-IMS-1')->loescheCompany(self::COMPANY, 'ims');
        self::assertSame(['DELETE /api/v3/organizations/companies/'.self::COMPANY.'?removeAllAgents=false'], $this->aenderungen());
    }
}

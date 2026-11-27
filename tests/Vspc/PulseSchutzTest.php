<?php

namespace App\Tests\Vspc;

use App\Service\PulseEinbindung;
use App\Vspc\VspcException;
use App\Vspc\VspcSchreiber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Schutzregeln für Pulse gegen eine simulierte VSPC (kein Netzwerk): Lizenzen kosten Geld.
 */
final class PulseSchutzTest extends TestCase
{
    private const LIZENZ = '789c3764-c75d-7dad-5d59-3728dde1b7ae';
    private const COMPANY = '340860bd-bbf5-4dda-8b5d-b7e41ae022ae';
    private const ANDERE = '11111111-2222-3333-4444-555555555555';

    /** @var list<string> */
    private array $gesendet = [];

    private function schreiber(bool $vspc, bool $pulse, string $lizenzText, ?string $zugewiesen, string $companyNotiz = '[backupboarding] Kunde 1'): VspcSchreiber
    {
        $antworten = function (string $methode, string $url) use ($lizenzText, $zugewiesen, $companyNotiz): MockResponse {
            $pfad = parse_url($url, \PHP_URL_PATH);
            $query = (string) parse_url($url, \PHP_URL_QUERY);
            $this->gesendet[] = $methode.' '.$pfad.('GET' !== $methode && '' !== $query ? '?'.$query : '');
            $json = fn (array $d) => new MockResponse(json_encode(['data' => $d]));

            return match (true) {
                'GET' !== $methode => $json(['instanceUid' => 'neu']),
                str_ends_with($pfad, '/pulse/licenses/'.self::LIZENZ) => $json(['instanceUid' => self::LIZENZ, 'description' => $lizenzText, 'assignedCompanyUid' => $zugewiesen, 'assignStatus' => 'Assigned']),
                str_ends_with($pfad, '/organizations/companies/'.self::COMPANY) => $json(['instanceUid' => self::COMPANY, 'name' => 'X']),
                str_ends_with($pfad, '/organizations/'.self::COMPANY) => $json(['instanceUid' => self::COMPANY, 'notes' => $companyNotiz]),
                default => $json([]),
            };
        };

        return new VspcSchreiber(new MockHttpClient($antworten, 'https://vspc.test:10443/api/v3/'), $vspc, $pulse);
    }

    private function erwarteAbbruch(callable $aktion): void
    {
        try {
            $aktion();
            self::fail('Hätte abbrechen müssen');
        } catch (VspcException) {
        }
        self::assertSame([], array_values(array_filter($this->gesendet, fn ($a) => !str_starts_with($a, 'GET'))), 'Es darf nichts geändert worden sein');
    }

    public function testFremdeLizenzWirdNieEntzogenOderGeloescht(): void
    {
        $vspc = $this->schreiber(true, true, 'Unger & Co. KG 2024-01-19 08:47', self::COMPANY);
        $this->erwarteAbbruch(fn () => $vspc->entzieheLizenz(self::LIZENZ, self::COMPANY));
        $this->erwarteAbbruch(fn () => $vspc->loescheLizenz(self::LIZENZ, self::COMPANY));
    }

    public function testEigeneLizenzEinerAnderenCompanyBleibt(): void
    {
        $vspc = $this->schreiber(true, true, '[backupboarding] X 2026-11-27 12:00', self::ANDERE);
        $this->erwarteAbbruch(fn () => $vspc->loescheLizenz(self::LIZENZ, self::COMPANY));
        $this->erwarteAbbruch(fn () => $vspc->weiseLizenzZu(self::LIZENZ, self::COMPANY));
    }

    public function testOhnePulseSchalterWirdNichtsGesendet(): void
    {
        $vspc = $this->schreiber(true, false, '[backupboarding] X 2026-11-27 12:00', self::COMPANY);
        $this->erwarteAbbruch(fn () => $vspc->legeLizenzAn(['description' => '[backupboarding] X']));
        $this->erwarteAbbruch(fn () => $vspc->entzieheLizenz(self::LIZENZ, self::COMPANY));
        $this->erwarteAbbruch(fn () => $vspc->legePulseTenantAn(self::COMPANY));
    }

    public function testPulseBrauchtAuchDenVspcSchalter(): void
    {
        $vspc = $this->schreiber(false, true, '[backupboarding] X 2026-11-27 12:00', self::COMPANY);
        $this->erwarteAbbruch(fn () => $vspc->legeLizenzAn(['description' => '[backupboarding] X']));
    }

    public function testUnmarkierteLizenzWirdNichtAngelegt(): void
    {
        $vspc = $this->schreiber(true, true, '', null);
        $this->erwarteAbbruch(fn () => $vspc->legeLizenzAn(['description' => 'Firma 2026-11-27 12:00']));
    }

    public function testFremdeCompanyBekommtKeinenPulseTenantUndKeineLizenz(): void
    {
        $vspc = $this->schreiber(true, true, '[backupboarding] X 2026-11-27 12:00', null, 'Bestandskunde');
        $this->erwarteAbbruch(fn () => $vspc->legePulseTenantAn(self::COMPANY));
        $this->erwarteAbbruch(fn () => $vspc->weiseLizenzZu(self::LIZENZ, self::COMPANY));
    }

    public function testEigeneLizenzWirdEntzogenUndGeloescht(): void
    {
        $vspc = $this->schreiber(true, true, '[backupboarding] X 2026-11-27 12:00', self::COMPANY);
        $vspc->entzieheLizenz(self::LIZENZ, self::COMPANY);
        $vspc->loescheLizenz(self::LIZENZ, self::COMPANY);
        self::assertSame([
            'POST /api/v3/pulse/licenses/'.self::LIZENZ.'/revoke',
            'DELETE /api/v3/pulse/licenses/'.self::LIZENZ,
        ], array_values(array_filter($this->gesendet, fn ($a) => !str_starts_with($a, 'GET'))));
    }

    public function testPulseCompanyNeuOderVorhandeneUebernehmen(): void
    {
        $vspc = $this->schreiber(true, true, '', null);
        $vspc->legePulseTenantAn(self::COMPANY);
        $vspc->legePulseTenantAn(self::COMPANY, true);
        self::assertSame([
            'POST /api/v3/pulse/tenants?companyUid='.self::COMPANY.'&rewriteExisting=false',
            'POST /api/v3/pulse/tenants?companyUid='.self::COMPANY.'&rewriteExisting=true',
        ], array_values(array_filter($this->gesendet, fn ($a) => !str_starts_with($a, 'GET'))));
    }

    public function testNurUngemapptePulseCompanyGleichenNamensWirdUebernommen(): void
    {
        $tenants = [
            ['instanceUid' => 'a', 'name' => 'Fantasyroom', 'mappingStatus' => 'NotMapped'],
            ['instanceUid' => 'b', 'name' => 'Unger & Co. KG', 'mappingStatus' => 'Mapped'],
            ['instanceUid' => 'c', 'name' => 'Putrino', 'mappingStatus' => 'FailedToMap'],
        ];
        $client = new MockHttpClient(fn () => new MockResponse(json_encode(['data' => $tenants, 'meta' => ['pagingInfo' => ['total' => 3]]])), 'https://vspc.test/api/v3/');
        $vspc = new \App\Vspc\VspcClient($client);

        self::assertSame('a', $vspc->ungemapptePulseCompany(' fantasyroom ')['instanceUid']);
        self::assertNull($vspc->ungemapptePulseCompany('Unger & Co. KG'));
        self::assertNull($vspc->ungemapptePulseCompany('Putrino'));
        self::assertNull($vspc->ungemapptePulseCompany('Fantasy'));
    }

    public function testAblaufdatumWieImPortal(): void
    {
        $zh = new \DateTimeZone('Europe/Zurich');
        self::assertSame('2027-02-15', PulseEinbindung::ablaufdatum(new \DateTimeImmutable('2026-11-27', $zh))->format('Y-m-d'));
        self::assertSame('2027-01-15', PulseEinbindung::ablaufdatum(new \DateTimeImmutable('2026-10-31', $zh))->format('Y-m-d'));
        self::assertSame('2027-03-15', PulseEinbindung::ablaufdatum(new \DateTimeImmutable('2026-12-01', $zh))->format('Y-m-d'));
    }
}

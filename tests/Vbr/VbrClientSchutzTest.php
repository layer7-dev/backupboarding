<?php

namespace App\Tests\Vbr;

use App\Vbr\VbrClient;
use App\Vbr\VbrException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Schutzregeln des VbrClient gegen einen simulierten VBR-Server (kein Netzwerk).
 * Es wird mitprotokolliert, welche Anfragen gesendet worden wären – ein DELETE oder POST
 * auf ein fremdes Objekt darf nie dabei sein.
 */
final class VbrClientSchutzTest extends TestCase
{
    private const REPO_ID = '815a9c3f-4cad-4a2b-bdd0-66e50c3836ae';
    private const CRED_ID = 'e1a36d3d-7d26-445d-bd71-08430d10b0d7';

    /** @var list<string> gesendete Anfragen "METHODE pfad" */
    private array $gesendet = [];

    /** VBR-Simulation: Token, ein Repository und ein Credential mit wählbarer Beschreibung */
    private function client(bool $schreiben, string $beschreibung): VbrClient
    {
        $antworten = function (string $methode, string $url) use ($beschreibung): MockResponse {
            $pfad = parse_url($url, \PHP_URL_PATH);
            $this->gesendet[] = $methode.' '.$pfad;

            return match (true) {
                str_ends_with($pfad, '/oauth2/token') => new MockResponse(json_encode(['access_token' => 't', 'expires_in' => 900])),
                'DELETE' === $methode => new MockResponse('', ['http_code' => 204]),
                'POST' === $methode => new MockResponse(json_encode(['id' => 'neu']), ['http_code' => 201]),
                str_ends_with($pfad, '/repositories/'.self::REPO_ID) => new MockResponse(json_encode(['id' => self::REPO_ID, 'name' => 'STBX-DRA-662202', 'description' => $beschreibung])),
                str_ends_with($pfad, '/credentials/'.self::CRED_ID) => new MockResponse(json_encode(['id' => self::CRED_ID, 'username' => 'u680205', 'description' => $beschreibung])),
                default => new MockResponse(json_encode(['data' => [], 'pagination' => ['total' => 0]])),
            };
        };

        return new VbrClient(new MockHttpClient($antworten, 'https://vbr.test:9419/'), 'benutzer', 'passwort', $schreiben);
    }

    private function geloescht(): array
    {
        return array_values(array_filter($this->gesendet, fn (string $a) => str_starts_with($a, 'DELETE')));
    }

    public function testFremdesRepositoryWirdNieGeloescht(): void
    {
        $vbr = $this->client(true, 'Created by WIN-4PNOTPG2M8H\Administrator at 30.09.2026 16:53.');
        try {
            $vbr->loescheRepository(self::REPO_ID, 'STBX-DRA-662202');
            self::fail('Fremdes Repository hätte gelöscht werden können');
        } catch (VbrException $e) {
            self::assertStringContainsString('nicht von dieser App angelegt', $e->getMessage());
        }
        self::assertSame([], $this->geloescht());
    }

    public function testFremdesCredentialWirdNieGeloescht(): void
    {
        $vbr = $this->client(true, 'STBX-DRA-662202 - u680205');
        $this->expectException(VbrException::class);
        try {
            $vbr->loescheCredential(self::CRED_ID, 'u680205');
        } finally {
            self::assertSame([], $this->geloescht());
        }
    }

    public function testMarkierungMussAmAnfangStehen(): void
    {
        $vbr = $this->client(true, 'Kunde XY [backupboarding]');
        $this->expectException(VbrException::class);
        try {
            $vbr->loescheRepository(self::REPO_ID, 'STBX-DRA-662202');
        } finally {
            self::assertSame([], $this->geloescht());
        }
    }

    public function testFalscherNameVerhindertLoeschen(): void
    {
        $vbr = $this->client(true, '[backupboarding] STBX-DRA-662202 · Kunde 1');
        $this->expectException(VbrException::class);
        try {
            $vbr->loescheRepository(self::REPO_ID, 'STBX-ANDERS-1');
        } finally {
            self::assertSame([], $this->geloescht());
        }
    }

    public function testOhneSchreibschalterWirdNichtsGeloescht(): void
    {
        $vbr = $this->client(false, '[backupboarding] STBX-DRA-662202 · Kunde 1');
        $this->expectException(VbrException::class);
        try {
            $vbr->loescheRepository(self::REPO_ID, 'STBX-DRA-662202');
        } finally {
            self::assertSame([], $this->geloescht());
        }
    }

    public function testOhneSchreibschalterWirdNichtsAngelegt(): void
    {
        $vbr = $this->client(false, '');
        try {
            $vbr->legeCredentialAn($vbr->credentialSpec('u1', 'STBX-X-1 · Kunde 1'), 'geheim');
            self::fail('Credential hätte angelegt werden können');
        } catch (VbrException) {
        }
        self::assertSame([], array_filter($this->gesendet, fn (string $a) => str_starts_with($a, 'POST /api/v1')));
    }

    public function testUnmarkiertesObjektWirdNichtAngelegt(): void
    {
        $vbr = $this->client(true, '');
        $this->expectException(VbrException::class);
        $vbr->legeCredentialAn(['type' => 'Standard', 'username' => 'u1', 'description' => 'ohne Markierung'], 'geheim');
    }

    public function testMarkiertesEigenesRepositoryWirdGeloescht(): void
    {
        $vbr = $this->client(true, '[backupboarding] STBX-DRA-662202 · Kunde 1');
        $vbr->loescheRepository(self::REPO_ID, 'STBX-DRA-662202');
        self::assertSame(['DELETE /api/v1/backupInfrastructure/repositories/'.self::REPO_ID], $this->geloescht());
    }
}

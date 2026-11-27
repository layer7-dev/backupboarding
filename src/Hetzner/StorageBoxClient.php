<?php

namespace App\Hetzner;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Zugriff auf die Hetzner API für Storage Boxes (https://api.hetzner.com/v1).
 */
final class StorageBoxClient
{
    public function __construct(
        #[Autowire(service: 'hetzner.client')]
        private readonly HttpClientInterface $client,
        #[Autowire(env: 'HETZNER_STANDORT')]
        private readonly string $standort,
    ) {
    }

    /** Alle Storage Boxes des Projekts, sortiert nach Name (nur lesend, folgt der Paginierung) */
    public function listeAlle(): array
    {
        $boxen = [];
        $seite = 1;
        do {
            $daten = $this->lies($this->client->request('GET', 'storage_boxes', ['query' => ['page' => $seite, 'per_page' => 50, 'sort' => 'name']]));
            array_push($boxen, ...$daten['storage_boxes']);
            $seite = $daten['meta']['pagination']['next_page'] ?? null;
        } while (null !== $seite);

        return $boxen;
    }

    /** Storage Boxes, deren Labels zum Selektor passen, z. B. "app=backupboarding,kundennr=11436" (nur lesend) */
    public function listeMitLabels(string $labelSelector): array
    {
        return $this->lies($this->client->request('GET', 'storage_boxes', ['query' => ['label_selector' => $labelSelector, 'per_page' => 50]]))['storage_boxes'];
    }

    /** Eine Storage Box über ihre ID, null wenn es sie nicht (mehr) gibt (nur lesend) */
    public function hole(int $id): ?array
    {
        $antwort = $this->client->request('GET', 'storage_boxes/'.$id);
        if (404 === $antwort->getStatusCode()) {
            return null;
        }

        return $this->lies($antwort)['storage_box'];
    }

    /** Löscht eine Storage Box endgültig und wartet, bis Hetzner fertig ist */
    public function loesche(int $id, int $wartezeitSekunden = 120): void
    {
        $daten = $this->lies($this->client->request('DELETE', 'storage_boxes/'.$id));
        $this->warteAufAction($daten['action']['id'], $wartezeitSekunden);
    }

    /** Benennt eine Storage Box um und gibt sie zurück */
    public function benenneUm(int $id, string $name): array
    {
        return $this->lies($this->client->request('PUT', 'storage_boxes/'.$id, ['json' => ['name' => $name]]))['storage_box'];
    }

    /**
     * Ergänzt Labels einer Storage Box. Hetzner ersetzt beim PUT alle Labels,
     * darum werden die bestehenden vorher gelesen und mitgeschickt.
     */
    public function ergaenzeLabels(int $id, array $labels): array
    {
        $box = $this->hole($id) ?? throw new HetznerException(sprintf('Box %d nicht gefunden', $id));

        return $this->lies($this->client->request('PUT', 'storage_boxes/'.$id, ['json' => [
            'labels' => (object) ($labels + ($box['labels'] ?? [])),
        ]]))['storage_box'];
    }

    /** Sucht eine Storage Box über ihren exakten Namen (nur lesend) */
    public function findeNachName(string $name): ?array
    {
        $daten = $this->lies($this->client->request('GET', 'storage_boxes', ['query' => ['name' => $name]]));

        return $daten['storage_boxes'][0] ?? null;
    }

    /**
     * Legt eine Storage Box an (nur SMB aktiv) und wartet, bis Hetzner sie fertig eingerichtet hat.
     *
     * @return array die angelegte Storage Box
     */
    public function legeAn(string $name, string $typ, string $passwort, array $labels = [], int $wartezeitSekunden = 120): array
    {
        $daten = $this->lies($this->client->request('POST', 'storage_boxes', ['json' => [
            'name' => $name,
            'labels' => (object) $labels,
            'storage_box_type' => strtolower($typ),
            'location' => $this->standort,
            'password' => $passwort,
            'access_settings' => [
                'samba_enabled' => true,
                'ssh_enabled' => false,
                'webdav_enabled' => false,
                'zfs_enabled' => false,
                'reachable_externally' => true,
            ],
        ]]));

        $this->warteAufAction($daten['action']['id'], $wartezeitSekunden);

        return $this->lies($this->client->request('GET', 'storage_boxes/'.$daten['storage_box']['id']))['storage_box'];
    }

    private function warteAufAction(int $id, int $wartezeitSekunden): void
    {
        $ende = time() + $wartezeitSekunden;
        do {
            $action = $this->lies($this->client->request('GET', 'storage_boxes/actions/'.$id))['action'];
            if ('success' === $action['status']) {
                return;
            }
            if ('error' === $action['status']) {
                throw new HetznerException('Hetzner meldet einen Fehler: '.($action['error']['message'] ?? 'unbekannt'));
            }
            sleep(2);
        } while (time() < $ende);

        throw new HetznerException(sprintf('Hetzner hat den Auftrag nach %d Sekunden noch nicht abgeschlossen. Bitte in der Hetzner Console prüfen.', $wartezeitSekunden));
    }

    private function lies(ResponseInterface $antwort): array
    {
        $daten = $antwort->toArray(false);
        if ($antwort->getStatusCode() >= 300) {
            $fehler = $daten['error'] ?? [];
            throw new HetznerException(sprintf('Hetzner API: %s (%s)', $fehler['message'] ?? 'unbekannter Fehler', $fehler['code'] ?? $antwort->getStatusCode()));
        }

        return $daten;
    }
}

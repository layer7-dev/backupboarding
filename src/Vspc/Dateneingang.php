<?php

namespace App\Vspc;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Ergänzt Boxen um den letzten Dateneingang aus Cloud Connect (letzte Aktivität des Tenants).
 *
 * Die VSPC-Daten werden 5 Minuten zwischengespeichert. Ist die VSPC nicht erreichbar,
 * bleiben die Seiten nutzbar und zeigen "unbekannt".
 */
final class Dateneingang
{
    /** Ab diesen Stunden ohne Dateneingang wird gewarnt bzw. ist es kritisch */
    public const WARN_STUNDEN = 24;
    public const KRITISCH_STUNDEN = 72;

    public function __construct(
        private readonly VspcClient $vspc,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Fügt jeder Box (aus BoxAnsicht) den Schlüssel "dateneingang" hinzu:
     *  - null: VSPC nicht erreichbar
     *  - ['zugeordnet' => false]: kein Cloud-Connect-Tenant auf diesem Repository
     *  - ['zugeordnet' => true, 'tenant', 'zeit', 'stunden', 'stufe' (ok|warn|kritisch|nie)]
     */
    public function ergaenze(array $boxen): array
    {
        $jeRepository = $this->laden();

        return array_map(function (array $box) use ($jeRepository) {
            $box['dateneingang'] = null === $jeRepository ? null : $this->bewerte($jeRepository[$box['name']] ?? null);

            return $box;
        }, $boxen);
    }

    public function ergaenzeEine(array $box): array
    {
        return $this->ergaenze([$box])[0];
    }

    private function laden(): ?array
    {
        try {
            $daten = $this->cache->get('vspc_aktivitaet_je_repository', function (ItemInterface $item) {
                $item->expiresAfter(300);

                return array_map(
                    fn (array $a) => ['tenant' => $a['tenant'], 'zeit' => $a['letzteAktivitaet']?->format(\DATE_ATOM)],
                    $this->vspc->aktivitaetJeRepository(),
                );
            });
        } catch (VspcException|HttpClientException $e) {
            $this->logger->warning('VSPC nicht erreichbar: {meldung}', ['meldung' => $e->getMessage()]);

            return null;
        }

        return $daten;
    }

    private function bewerte(?array $eintrag): array
    {
        if (null === $eintrag) {
            return ['zugeordnet' => false];
        }
        if (null === $eintrag['zeit']) {
            return ['zugeordnet' => true, 'tenant' => $eintrag['tenant'], 'zeit' => null, 'stunden' => null, 'stufe' => 'nie'];
        }

        $zeit = new \DateTimeImmutable($eintrag['zeit']);
        $stunden = (int) floor((time() - $zeit->getTimestamp()) / 3600);

        return [
            'zugeordnet' => true,
            'tenant' => $eintrag['tenant'],
            'zeit' => $zeit,
            'stunden' => $stunden,
            'stufe' => $stunden >= self::KRITISCH_STUNDEN ? 'kritisch' : ($stunden >= self::WARN_STUNDEN ? 'warn' : 'ok'),
        ];
    }
}

<?php

namespace App\Vspc;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Ergänzt eine Box um den Status der Backup-Jobs, die beim Kunden auf diese Box sichern
 * (Erfolgreich, Warnung, Fehlgeschlagen …), aus der VSPC. 5 Minuten zwischengespeichert;
 * ist die VSPC nicht erreichbar, steht "unbekannt" da.
 */
final class BackupJobs
{
    public function __construct(
        private readonly VspcClient $vspc,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Schlüssel "jobs": null = VSPC nicht erreichbar, [] = keine Jobs bekannt,
     * sonst Liste mit name, status, stufe (ok|warn|kritisch|laeuft|unbekannt), letzterLauf (DateTime|null),
     * server, serverErreichbar
     */
    public function ergaenzeEine(array $box): array
    {
        $jeRepository = $this->laden();
        $box['jobs'] = null === $jeRepository ? null : array_map(self::bewerte(...), $jeRepository[$box['name']] ?? []);

        return $box;
    }

    private function laden(): ?array
    {
        try {
            return $this->cache->get('vspc_cloud_jobs_je_repository', function (ItemInterface $item) {
                $item->expiresAfter(300);

                return $this->vspc->cloudJobsJeRepository();
            });
        } catch (VspcException|HttpClientException $e) {
            $this->logger->warning('VSPC nicht erreichbar: {meldung}', ['meldung' => $e->getMessage()]);

            return null;
        }
    }

    private static function bewerte(array $job): array
    {
        return [
            'name' => $job['name'],
            'status' => $job['status'],
            'stufe' => match ($job['status']) {
                'Success' => 'ok',
                'Warning' => 'warn',
                'Failed' => 'kritisch',
                'Running' => 'laeuft',
                default => 'unbekannt',
            },
            'letzterLauf' => $job['letzterLauf'] ? new \DateTimeImmutable($job['letzterLauf']) : null,
            'server' => $job['server'],
            'serverErreichbar' => 'Inaccessible' !== $job['serverStatus'],
        ];
    }
}

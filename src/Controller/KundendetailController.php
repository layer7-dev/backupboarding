<?php

namespace App\Controller;

use App\Data\Kunden;
use App\Hetzner\HetznerException;
use App\Service\KundenBackup;
use App\Vspc\BackupJobs;
use App\Vspc\Dateneingang;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

final class KundendetailController extends AbstractController
{
    #[Route('/', name: 'app_kundenliste')]
    public function liste(): Response
    {
        return $this->render('kundendetail/liste.html.twig', ['kunden' => Kunden::alle()]);
    }

    #[Route('/kunden/{kundennr}', name: 'app_kundendetail', requirements: ['kundennr' => '\d+'])]
    public function index(string $kundennr, KundenBackup $kundenBackup, Dateneingang $dateneingang, BackupJobs $backupJobs): Response
    {
        $kunde = Kunden::finde($kundennr) ?? throw $this->createNotFoundException('Unbekannter Kunde.');

        // Das Veeam-Backup des Kunden steckt in der per Label zugeordneten Hetzner-Box
        $backup = null;
        $backupFehler = null;
        try {
            $backup = $kundenBackup->finde($kunde['kundennr']);
            if (null !== $backup) {
                $backup = $backupJobs->ergaenzeEine($dateneingang->ergaenzeEine($backup));
            }
        } catch (HetznerException|HttpClientException $e) {
            $backupFehler = $e->getMessage();
        }

        $kacheln = [
            'Betriebsstatus' => [
                'Gesamt-Health' => 'Gut',
                'Offene Findings' => '0',
                'Überfällige Aktionen' => '0',
            ],
            'Quellen' => [
                'Quellen aktuell' => '23 / 23',
                'Älteste Quelle (P95)' => '5 Min.',
                'Records (24h)' => '412.305',
            ],
            'Risiken' => [
                'Kritische Findings' => '0',
                'Hohe Risiken' => '0',
                'Akzeptierte Risiken' => '1',
            ],
            'Verträge' => [
                'Aktive Verträge' => '3',
                'Leistungsscheine' => '5',
                'Nächste Laufzeitende' => '31.12.2026',
            ],
        ];

        $tabs = ['Übersicht', 'Assets', 'Datacenter', 'Backup', 'Hosting', 'Personen', 'IdentityAccounts',
            'Lizenzen', 'Public IPs', 'Verträge', 'Security', 'Monitoring', 'Timeline'];

        return $this->render('kundendetail/index.html.twig', [
            'kunde' => $kunde,
            'backup' => $backup,
            'backupFehler' => $backupFehler,
            'kacheln' => $kacheln,
            'tabs' => $tabs,
            'aktiverTab' => 'Backup',
        ]);
    }
}

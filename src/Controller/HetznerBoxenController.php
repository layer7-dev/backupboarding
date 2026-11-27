<?php

namespace App\Controller;

use App\Hetzner\BoxAnsicht;
use App\Hetzner\HetznerException;
use App\Hetzner\StorageBoxClient;
use App\Vspc\Dateneingang;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Übersicht aller Hetzner Storage Boxes (nur lesend).
 */
final class HetznerBoxenController extends AbstractController
{
    #[Route('/infrastruktur/hetzner-boxen', name: 'app_hetzner_boxen', methods: ['GET'])]
    public function index(StorageBoxClient $storageBoxen, Dateneingang $dateneingang): Response
    {
        $fehler = null;
        $boxen = [];

        try {
            $boxen = $dateneingang->ergaenze(array_map(BoxAnsicht::aufbereiten(...), $storageBoxen->listeAlle()));
        } catch (HetznerException|HttpClientException $e) {
            $fehler = $e->getMessage();
        }

        return $this->render('hetzner_boxen/index.html.twig', [
            'boxen' => $boxen,
            'fehler' => $fehler,
            'kennzahlen' => $this->kennzahlen($boxen),
        ]);
    }

    /** Wenige, schnell erfassbare Kennzahlen über alle Boxen */
    private function kennzahlen(array $boxen): array
    {
        $belegt = array_sum(array_column($boxen, 'belegt'));
        $kapazitaet = array_sum(array_column($boxen, 'kapazitaet'));
        $prozent = $kapazitaet > 0 ? $belegt / $kapazitaet * 100 : 0;

        return [
            'anzahl' => count($boxen),
            'kapazitaet' => $kapazitaet,
            'prozent' => $prozent,
            'stufe' => $prozent >= 90 ? 'kritisch' : ($prozent >= 75 ? 'warn' : 'ok'),
            // Boxen, um die man sich kümmern sollte: fast voll (ab 75 %), nicht aktiv
            // oder ohne Dateneingang seit mindestens 24 Stunden
            'auffaellig' => count(array_filter($boxen, fn (array $b) => 'ok' !== $b['stufe'] || 'active' !== $b['status']
                || in_array($b['dateneingang']['stufe'] ?? null, ['warn', 'kritisch', 'nie'], true))),
        ];
    }
}

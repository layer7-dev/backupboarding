<?php

namespace App\Controller;

use App\Data\Kunden;
use App\Hetzner\HetznerException;
use App\Service\KundenBackup;
use App\Service\OffboardingAblauf;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

#[Route('/kunden/{kundennr}/offboarding', requirements: ['kundennr' => '\d+'])]
final class OffboardingController extends AbstractController
{
    private const BESTAETIGEN_TOKEN = 'offboarding_bestaetigen';
    private const SCHRITT_TOKEN = 'offboarding_schritt';

    /** Bestätigung: der Box-Name muss eingetippt werden, bevor irgendetwas gelöscht wird */
    #[Route('', name: 'app_offboarding', methods: ['GET', 'POST'])]
    public function bestaetigen(string $kundennr, Request $request, KundenBackup $kundenBackup, OffboardingAblauf $ablauf): Response
    {
        $kunde = $this->kunde($kundennr);

        try {
            $box = $kundenBackup->finde($kunde['kundennr']);
        } catch (HetznerException|HttpClientException $e) {
            $this->addFlash('warnung', 'Hetzner nicht erreichbar: '.$e->getMessage());

            return $this->redirectToRoute('app_kundendetail', ['kundennr' => $kundennr]);
        }
        if (null === $box) {
            $this->addFlash('warnung', 'Für diesen Kunden gibt es kein Backup, das entfernt werden könnte.');

            return $this->redirectToRoute('app_kundendetail', ['kundennr' => $kundennr]);
        }

        $fehler = null;
        $eingabe = '';
        if ($request->isMethod('POST')) {
            $eingabe = trim($request->getPayload()->getString('box_name'));
            if (!$this->isCsrfTokenValid(self::BESTAETIGEN_TOKEN, $request->getPayload()->getString('_token'))) {
                $fehler = 'Die Sitzung ist abgelaufen. Bitte erneut bestätigen.';
            } elseif ($eingabe !== $box['name']) {
                $fehler = 'Der eingegebene Name stimmt nicht mit dem Box-Namen überein. Es wurde nichts gelöscht.';
            } else {
                $ablauf->gebeFrei($request->getSession(), $kundennr, $box);

                return $this->redirectToRoute('app_offboarding_fortschritt', ['kundennr' => $kundennr]);
            }
        }

        return $this->render('offboarding/bestaetigen.html.twig', [
            'kunde' => $kunde,
            'box' => $box,
            'fehler' => $fehler,
            'eingabe' => $eingabe,
            'tokenId' => self::BESTAETIGEN_TOKEN,
        ], new Response(status: null !== $fehler ? 422 : 200));
    }

    #[Route('/fortschritt', name: 'app_offboarding_fortschritt', methods: ['GET'])]
    public function fortschritt(string $kundennr, Request $request, OffboardingAblauf $ablauf): Response
    {
        $kunde = $this->kunde($kundennr);
        $freigabe = $ablauf->freigabe($request->getSession(), $kundennr);
        if (null === $freigabe) {
            return $this->redirectToRoute('app_offboarding', ['kundennr' => $kundennr]);
        }

        return $this->render('offboarding/fortschritt.html.twig', [
            'kunde' => $kunde,
            'freigabe' => $freigabe,
            'schritte' => $ablauf->schritte($freigabe),
            'status' => $ablauf->status($request->getSession(), $kundennr),
            'tokenId' => self::SCHRITT_TOKEN,
        ]);
    }

    #[Route('/schritt/{schritt}', name: 'app_offboarding_schritt', methods: ['POST'])]
    public function schritt(string $kundennr, string $schritt, Request $request, OffboardingAblauf $ablauf): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::SCHRITT_TOKEN, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['zustand' => 'fehler', 'meldung' => 'Ungültiges CSRF-Token. Bitte die Seite neu laden.'], 403);
        }
        if (!$ablauf->istBekannt($schritt)) {
            return $this->json(['zustand' => 'fehler', 'meldung' => 'Unbekannter Schritt.'], 404);
        }

        $kunde = $this->kunde($kundennr);

        return $this->json($ablauf->fuehreAus($schritt, $request->getSession(), $kunde['kundennr'], $kunde['name']));
    }

    private function kunde(string $kundennr): array
    {
        return Kunden::finde($kundennr) ?? throw $this->createNotFoundException('Unbekannter Kunde.');
    }
}

<?php

namespace App\Controller;

use App\Data\Kunden;
use App\Data\VeeamLizenzen;
use App\Dto\OnboardingDaten;
use App\Form\OnboardingType;
use App\Service\KuerzelGenerator;
use App\Service\OnboardingAblauf;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/kunden/{kundennr}/onboarding', requirements: ['kundennr' => '\d+'])]
final class OnboardingController extends AbstractController
{
    /** CSRF-Token-ID für die einzelnen Schritt-Aufrufe der Fortschrittsseite */
    private const SCHRITT_TOKEN = 'onboarding_schritt';

    #[Route('', name: 'app_onboarding', methods: ['GET', 'POST'])]
    public function formular(string $kundennr, Request $request, KuerzelGenerator $kuerzelGenerator, OnboardingAblauf $ablauf): Response
    {
        $kunde = $this->kunde($kundennr);
        $session = $request->getSession();

        // ?neu=1 (Button auf der Kundenseite) beginnt eine frische Erfassung
        if ($request->query->getBoolean('neu')) {
            $session->remove($this->datenKey($kundennr));
            $ablauf->setzeZurueck($session, $kundennr);
        }

        // Bei "Zurück" die bisherigen Eingaben wieder anzeigen, sonst aus Kundendaten vorbelegen
        $daten = $this->daten($request, $kundennr);
        if (null === $daten) {
            $daten = new OnboardingDaten();
            $daten->firma = $kunde['name'];
            $daten->land = $kunde['land'];
            $daten->kuerzel = $kuerzelGenerator->erzeuge($kunde['name']);
        }

        $form = $this->createForm(OnboardingType::class, $daten);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $session->set($this->datenKey($kundennr), $daten);

            // Weiterleiten statt direkt rendern (nötig für Turbo, verhindert doppeltes Absenden)
            return $this->redirectToRoute('app_onboarding_zusammenfassung', ['kundennr' => $kundennr]);
        }

        return $this->render('onboarding/formular.html.twig', [
            'kunde' => $kunde,
            'form' => $form,
            'editionen' => VeeamLizenzen::EDITIONEN,
            'typen' => VeeamLizenzen::TYPEN,
            'unbestaetigt' => VeeamLizenzen::UNBESTAETIGT,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/zusammenfassung', name: 'app_onboarding_zusammenfassung', methods: ['GET'])]
    public function zusammenfassung(string $kundennr, Request $request): Response
    {
        $kunde = $this->kunde($kundennr);
        $daten = $this->daten($request, $kundennr);
        if (null === $daten) {
            return $this->redirectToRoute('app_onboarding', ['kundennr' => $kundennr]);
        }

        return $this->render('onboarding/zusammenfassung.html.twig', [
            'kunde' => $kunde,
            'daten' => $daten,
            'landName' => Countries::getName($daten->land, 'de'),
            'boxLabel' => $this->boxLabel($daten),
        ]);
    }

    #[Route('/anlegen', name: 'app_onboarding_anlegen', methods: ['POST'])]
    public function anlegen(string $kundennr, Request $request): Response
    {
        $this->kunde($kundennr);
        if (!$this->isCsrfTokenValid('submit', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        if (null === $this->daten($request, $kundennr)) {
            return $this->redirectToRoute('app_onboarding', ['kundennr' => $kundennr]);
        }

        return $this->redirectToRoute('app_onboarding_fortschritt', ['kundennr' => $kundennr]);
    }

    #[Route('/fortschritt', name: 'app_onboarding_fortschritt', methods: ['GET'])]
    public function fortschritt(string $kundennr, Request $request, OnboardingAblauf $ablauf): Response
    {
        $kunde = $this->kunde($kundennr);
        $daten = $this->daten($request, $kundennr);
        if (null === $daten) {
            return $this->redirectToRoute('app_onboarding', ['kundennr' => $kundennr]);
        }

        return $this->render('onboarding/fortschritt.html.twig', [
            'kunde' => $kunde,
            'daten' => $daten,
            'schritte' => $ablauf->schritte($daten, $this->boxLabel($daten)),
            'status' => $ablauf->status($request->getSession(), $kundennr, $daten),
            'tokenId' => self::SCHRITT_TOKEN,
        ]);
    }

    /** Führt einen einzelnen Schritt aus; wird von der Fortschrittsseite nacheinander aufgerufen */
    #[Route('/schritt/{schritt}', name: 'app_onboarding_schritt', methods: ['POST'])]
    public function schritt(string $kundennr, string $schritt, Request $request, OnboardingAblauf $ablauf): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::SCHRITT_TOKEN, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['zustand' => 'fehler', 'meldung' => 'Ungültiges CSRF-Token. Bitte die Seite neu laden.'], 403);
        }

        $this->kunde($kundennr);
        $daten = $this->daten($request, $kundennr);
        if (null === $daten) {
            return $this->json(['zustand' => 'fehler', 'meldung' => 'Keine Onboarding-Daten in der Sitzung. Bitte neu erfassen.'], 409);
        }
        if (!$ablauf->istBekannt($schritt)) {
            return $this->json(['zustand' => 'fehler', 'meldung' => 'Unbekannter Schritt.'], 404);
        }

        return $this->json($ablauf->fuehreAus($schritt, $request->getSession(), $kundennr, $daten));
    }

    private function kunde(string $kundennr): array
    {
        return Kunden::finde($kundennr) ?? throw $this->createNotFoundException('Unbekannter Kunde.');
    }

    /** Eingaben liegen pro Kunde in der Session (ohne Passwörter) */
    private function datenKey(string $kundennr): string
    {
        return 'onboarding_daten_'.$kundennr;
    }

    private function daten(Request $request, string $kundennr): ?OnboardingDaten
    {
        $daten = $request->getSession()->get($this->datenKey($kundennr));

        return $daten instanceof OnboardingDaten ? $daten : null;
    }

    private function boxLabel(OnboardingDaten $daten): string
    {
        return (string) array_search($daten->boxGroesse, OnboardingType::BOX_GROESSEN, true);
    }
}

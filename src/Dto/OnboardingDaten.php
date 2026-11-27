<?php

namespace App\Dto;

use App\Data\VeeamLizenzen;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Eingaben für das Veeam-Onboarding eines Kunden.
 */
final class OnboardingDaten
{
    #[Assert\NotBlank(message: 'Bitte die Firma angeben.')]
    #[Assert\Length(max: 100)]
    public ?string $firma = null;

    #[Assert\NotBlank(message: 'Bitte ein Land wählen.')]
    #[Assert\Country]
    public ?string $land = null;

    #[Assert\NotBlank(message: 'Bitte ein Kürzel angeben.')]
    #[Assert\Regex(
        pattern: '/^[A-Z0-9]{2,10}$/',
        message: 'Nur Grossbuchstaben A–Z und Ziffern, 2 bis 10 Zeichen (keine Umlaute, Leer- oder Sonderzeichen).',
    )]
    public ?string $kuerzel = null;

    #[Assert\NotBlank(message: 'Bitte eine Box-Grösse wählen.')]
    public ?string $boxGroesse = null;

    #[Assert\NotBlank(message: 'Bitte eine Edition wählen.')]
    #[Assert\Choice(callback: [self::class, 'editionen'], message: 'Unbekannte Edition.')]
    public ?string $edition = null;

    #[Assert\NotNull(message: 'Bitte eine Anzahl angeben (0 wenn keine).')]
    #[Assert\Range(min: 0, max: 10000)]
    public ?int $anzahlVm = 0;

    #[Assert\NotNull(message: 'Bitte eine Anzahl angeben (0 wenn keine).')]
    #[Assert\Range(min: 0, max: 10000)]
    public ?int $anzahlServer = 0;

    #[Assert\NotNull(message: 'Bitte eine Anzahl angeben (0 wenn keine).')]
    #[Assert\Range(min: 0, max: 10000)]
    public ?int $anzahlWorkstation = 0;

    public static function editionen(): array
    {
        return array_keys(VeeamLizenzen::EDITIONEN);
    }

    #[Assert\Callback]
    public function pruefeWorkloads(ExecutionContextInterface $context): void
    {
        if ($this->anzahlWorkloads() < 1) {
            $context->buildViolation('Mindestens ein Workload (VM, Server oder Workstation) ist nötig.')
                ->atPath('anzahlVm')
                ->addViolation();
        }
    }

    /** Namensanfang der Hetzner Storage Box; vollständig: STBX-KÜRZEL-BOXNUMMER (Boxnummer = Hetzner-ID) */
    public function boxPraefix(): string
    {
        return 'STBX-'.($this->kuerzel ?? '');
    }

    /** Vollständiger Box-Name, sobald die Hetzner-ID bekannt ist */
    public function boxName(int $boxNummer): string
    {
        return $this->boxPraefix().'-'.$boxNummer;
    }

    /** Anzahl je Workload-Typ, Schlüssel wie in VeeamLizenzen::TYPEN */
    public function anzahlen(): array
    {
        return [
            'vm' => $this->anzahlVm ?? 0,
            'server' => $this->anzahlServer ?? 0,
            'workstation' => $this->anzahlWorkstation ?? 0,
        ];
    }

    /** Aufstellung je Typ: Anzahl, Punkte pro Instanz, Summe */
    public function punkteAufstellung(): array
    {
        $zeilen = [];
        foreach ($this->anzahlen() as $typ => $anzahl) {
            $proInstanz = VeeamLizenzen::punkte((string) $this->edition, $typ);
            $zeilen[$typ] = [
                'label' => VeeamLizenzen::TYPEN[$typ],
                'anzahl' => $anzahl,
                'proInstanz' => $proInstanz,
                'summe' => $anzahl * $proInstanz,
                'unbestaetigt' => in_array($typ, VeeamLizenzen::UNBESTAETIGT, true),
            ];
        }

        return $zeilen;
    }

    /** Anzahl Geräte (VM, Server, Workstation) */
    public function anzahlWorkloads(): int
    {
        return ($this->anzahlVm ?? 0) + ($this->anzahlServer ?? 0) + ($this->anzahlWorkstation ?? 0);
    }

    public function punkteTotal(): int
    {
        return array_sum(array_column($this->punkteAufstellung(), 'summe'));
    }
}

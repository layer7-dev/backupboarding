<?php

namespace App\Service;

use App\Dto\OnboardingDaten;
use App\Hetzner\BoxAnsicht;
use App\Hetzner\StorageBoxClient;

/**
 * Verbindet Kunden mit ihren Backup-Boxen über Hetzner-Labels.
 * So braucht es keine eigene Datenbank: die Box selbst weiss, zu welchem Kunden sie gehört.
 */
final class KundenBackup
{
    /** Label, an dem die von dieser App angelegten Boxen erkennbar sind */
    private const APP_LABEL = 'backupboarding';

    public function __construct(private readonly StorageBoxClient $storageBoxen)
    {
    }

    /** Labels für eine neue Box */
    public function labels(string $kundennr, OnboardingDaten $daten): array
    {
        return [
            'app' => self::APP_LABEL,
            'kundennr' => self::labelWert($kundennr),
            'kuerzel' => self::labelWert((string) $daten->kuerzel),
            'edition' => self::labelWert((string) $daten->edition),
            // Gebuchte Workloads und Lizenzpunkte, damit die Kundenseite sie ohne Datenbank anzeigen kann
            'anzahl_vm' => (string) ($daten->anzahlVm ?? 0),
            'anzahl_server' => (string) ($daten->anzahlServer ?? 0),
            'anzahl_workstation' => (string) ($daten->anzahlWorkstation ?? 0),
            'punkte' => (string) $daten->punkteTotal(),
        ];
    }

    /** Label-Schlüssel, unter denen die IDs der VBR-Objekte an der Box stehen */
    public const LABEL_VBR_CREDENTIAL = 'vbr_credential';
    public const LABEL_VBR_REPOSITORY = 'vbr_repository';
    public const LABEL_VSPC_COMPANY = 'vspc_company';
    public const LABEL_VSPC_TENANT = 'vspc_tenant';
    public const LABEL_PULSE_TENANT = 'pulse_tenant';
    public const LABEL_PULSE_LIZENZ = 'pulse_lizenz';

    /** Merkt sich an der Box die ID eines in VBR angelegten Objekts */
    public function merkeVbrId(int $boxId, string $label, string $vbrId): void
    {
        $this->storageBoxen->ergaenzeLabels($boxId, [$label => self::labelWert($vbrId)]);
    }

    /** Die Backup-Box des Kunden (aufbereitet für die Anzeige) oder null */
    public function finde(string $kundennr): ?array
    {
        $boxen = $this->storageBoxen->listeMitLabels(sprintf('app=%s,kundennr=%s', self::APP_LABEL, self::labelWert($kundennr)));

        return [] === $boxen ? null : BoxAnsicht::aufbereiten($boxen[0]);
    }

    /** Prüft, ob eine Box (ID) zu diesem Kunden gehört und von dieser App angelegt wurde */
    public static function gehoertZu(array $box, string $kundennr): bool
    {
        return self::APP_LABEL === ($box['labels']['app'] ?? null)
            && self::labelWert($kundennr) === ($box['labels']['kundennr'] ?? null);
    }

    /** Hetzner-Labelwerte: max. 63 Zeichen, nur A–Z a–z 0–9 - _ . (Leerzeichen werden zu _) */
    private static function labelWert(string $wert): string
    {
        $wert = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($wert));

        return trim(substr($wert, 0, 63), '._-');
    }
}

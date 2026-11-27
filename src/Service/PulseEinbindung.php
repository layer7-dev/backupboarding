<?php

namespace App\Service;

use App\Data\VeeamLizenzen;
use App\Dto\OnboardingDaten;
use App\Hetzner\HetznerException;
use App\Hetzner\StorageBoxClient;
use App\Vspc\VspcClient;
use App\Vspc\VspcException;
use App\Vspc\VspcSchreiber;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Pulse über die VSPC: Pulse-Company anlegen/mappen, Lizenz erstellen und zuweisen – PRODUKTIVSYSTEM.
 * Lizenzen kosten Geld: Schreiben nur mit VSPC_SCHREIBEN=1 UND PULSE_SCHREIBEN=1, sonst Probe.
 *
 * Aufbau wie bei den bestehenden Kunden (gelesen 2026-11-27):
 *  - Rental, Einzelkunde, automatisches Reporting an, der eine Vertrag
 *  - Produkt nach Edition (intern die v11-IDs, wie das Pulse-Portal sie vergibt)
 *  - Beschreibung "Firma JJJJ-MM-TT hh:mm" (hier mit Markierung davor)
 *  - Ablaufdatum: wie im Portal vorbelegt, der 15. des dritten Folgemonats
 *    (Pulse verlängert automatisch reportete Lizenzen selbst)
 *
 * Die Pulse-Company lässt sich nicht löschen, nur in VCSP Pulse deaktivieren (nicht über die API);
 * das Offboarding gibt dazu einen Hinweis. Deaktivierte Einträge verschwinden nach dem Sync aus der VSPC.
 */
final class PulseEinbindung
{
    public const PRODUKTE = [
        'VBR Standard' => 'VBR_STD_11_0_0',
        'VBR Enterprise' => 'VBR_ENT_11_0_0',
        'VBR Enterprise Plus' => 'VBR_PLS_11_0_0',
    ];

    private const WARTEN_SEKUNDEN = 300;
    private const WARTEN_ABSTAND = 5;

    public function __construct(
        private readonly VspcClient $vspc,
        private readonly VspcSchreiber $schreiber,
        private readonly KundenBackup $kundenBackup,
        private readonly StorageBoxClient $storageBoxen,
    ) {
    }

    /** Ablaufdatum wie im Pulse-Portal vorbelegt: 15. des dritten Folgemonats */
    public static function ablaufdatum(\DateTimeImmutable $heute): \DateTimeImmutable
    {
        $monat = $heute->modify('first day of +3 months');

        return new \DateTimeImmutable($monat->format('Y-m-15').'T00:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * Lizenz-Spezifikation aus den Onboarding-Daten. Die Punkte je Instanz müssen mit denen der App
     * übereinstimmen – sonst Abbruch, damit nie eine andere Menge Punkte bestellt wird als angezeigt.
     */
    public function lizenzSpec(OnboardingDaten $daten, \DateTimeImmutable $jetzt): array
    {
        $productId = self::PRODUKTE[(string) $daten->edition] ?? throw new VspcException(sprintf('Pulse: kein Produkt für Edition „%s“.', $daten->edition));
        $produkt = $this->vspc->pulseProdukt($productId);
        $workloadsImProdukt = array_column($produkt['workloads'], null, 'name');

        $workloads = [];
        foreach ($daten->anzahlen() as $typ => $anzahl) {
            if ($anzahl < 1) {
                continue;
            }
            $name = VeeamLizenzen::TYPEN[$typ];
            $workload = $workloadsImProdukt[$name] ?? throw new VspcException(sprintf('Pulse: Produkt %s hat keinen Workload „%s“.', $productId, $name));
            $erwartet = VeeamLizenzen::punkte((string) $daten->edition, $typ);
            if ((float) $workload['multiplier'] !== (float) $erwartet) {
                throw new VspcException(sprintf('Pulse: %s kostet bei %s %s Punkte, die App rechnet mit %d – nichts angelegt.', $name, $productId, $workload['multiplier'], $erwartet));
            }
            $workloads[] = ['workloadId' => $workload['workloadId'], 'count' => $anzahl];
        }
        if ([] === $workloads) {
            throw new VspcException('Pulse: keine Workloads – keine Lizenz nötig.');
        }

        return [
            'productId' => $productId,
            'contractId' => $this->vspc->pulseVertrag()['contractId'],
            'description' => sprintf('%s %s %s', VspcSchreiber::MARKIERUNG, $daten->firma, $jetzt->format('Y-m-d H:i')),
            'expirationDate' => self::ablaufdatum($jetzt)->format(\DATE_ATOM),
            'isAutomaticReportingEnabled' => true,
            'workloads' => $workloads,
        ];
    }

    /**
     * Onboarding: Pulse-Company aus der Company anlegen (mappt automatisch), Lizenz erstellen, zuweisen.
     * Wiederholbar: was schon an der Box vermerkt ist, wird nicht ein zweites Mal angelegt.
     */
    public function richteEin(array $hetzner, array $vspc, OnboardingDaten $daten): array
    {
        set_time_limit(3 * self::WARTEN_SEKUNDEN + 120);
        try {
            $spec = $this->lizenzSpec($daten, new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich')));
            if (!$this->schreiber->darfPulseSchreiben() || !empty($vspc['probe']) || empty($vspc['company'])) {
                $ungemappt = $this->vspc->ungemapptePulseCompany((string) $daten->firma);

                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf(
                    'Probe – würde in Pulse abgleichen (Sync Now), %s und eine Lizenz zuweisen: %s, %s, %d Punkte, automatisches Reporting, Ablauf %s, Beschreibung „%s“',
                    null !== $ungemappt
                        ? sprintf('die vorhandene, ungemappte Pulse-Company „%s“ übernehmen und mappen', $ungemappt['name'])
                        : sprintf('die Company „%s“ anlegen (wie „Create Company → In VCSP Pulse“)', $daten->firma),
                    $spec['productId'], self::workloadText($spec), $daten->punkteTotal(),
                    substr($spec['expirationDate'], 0, 10), $spec['description'],
                )];
            }

            $boxId = (int) $hetzner['id'];
            $labels = $this->storageBoxen->hole($boxId)['labels'] ?? [];
            $companyUid = $vspc['company'];

            // 1. Pulse-Company: eine vorhandene, ungemappte gleichen Namens übernehmen, sonst neu anlegen;
            //    danach auf das Mapping warten
            $tenantUid = $labels[KundenBackup::LABEL_PULSE_TENANT] ?? null;
            if (null === $tenantUid) {
                if (null !== $vorhanden = $this->vspc->pulseTenantDerCompany($companyUid)) {
                    $tenantUid = $vorhanden['instanceUid'];
                } else {
                    $pulseKonflikte = array_filter(
                        $this->vspc->konflikte((string) $daten->kuerzel, (string) $daten->firma),
                        fn (string $k) => str_starts_with($k, 'Pulse'),
                    );
                    if ([] !== $pulseKonflikte) {
                        return ['zustand' => 'fehler', 'meldung' => 'In Pulse gibt es inzwischen: '.implode(', ', $pulseKonflikte).'. Es wurde nichts angelegt.'];
                    }
                    $ungemappt = $this->vspc->ungemapptePulseCompany((string) $daten->firma);
                    $tenantUid = $this->legePulseCompanyAn($companyUid, null !== $ungemappt);
                    if (null !== $ungemappt && null !== $tenantUid && $tenantUid !== $ungemappt['instanceUid']) {
                        return ['zustand' => 'fehler', 'meldung' => sprintf('Pulse: statt der vorhandenen Company „%s“ wurde %s gemappt. Bitte in der VSPC unter Pulse prüfen.', $ungemappt['name'], $tenantUid)];
                    }
                    $uebernommen = null !== $ungemappt;
                }
                if (null === $tenantUid) {
                    return ['zustand' => 'fehler', 'meldung' => 'Pulse-Company wurde angelegt, aber ohne ID gemeldet. Bitte in der VSPC unter Pulse prüfen.'];
                }
                $this->kundenBackup->merkeVbrId($boxId, KundenBackup::LABEL_PULSE_TENANT, $tenantUid);
            }
            $this->warte(fn () => $this->schreiber->pulseTenant($tenantUid)['mappingStatus'] ?? '', 'Mapped', ['FailedToMap'], 'Mapping der Pulse-Company');

            // 2. Lizenz anlegen
            $lizenzUid = $labels[KundenBackup::LABEL_PULSE_LIZENZ] ?? null;
            if (null === $lizenzUid) {
                $lizenzUid = $this->schreiber->legeLizenzAn($spec)['instanceUid'] ?? null;
                if (null === $lizenzUid) {
                    return ['zustand' => 'fehler', 'meldung' => 'Lizenz wurde angelegt, aber ohne ID gemeldet. Bitte in der VSPC unter Pulse prüfen, nicht wiederholen.'];
                }
                $this->kundenBackup->merkeVbrId($boxId, KundenBackup::LABEL_PULSE_LIZENZ, $lizenzUid);
            }

            // 3. Der Company zuweisen
            if ('Assigned' !== ($this->schreiber->lizenz($lizenzUid)['assignStatus'] ?? null)) {
                $this->schreiber->weiseLizenzZu($lizenzUid, $companyUid);
            }
            $this->warte(fn () => $this->schreiber->lizenz($lizenzUid)['assignStatus'] ?? '', 'Assigned', ['FailedToAssign'], 'Zuweisen der Lizenz');
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => 'Pulse: '.$e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'info' => sprintf((!empty($uebernommen) ? 'Vorhandene ' : '').'Pulse-Company gemappt, Lizenz %s (%s, %d Punkte) zugewiesen', $spec['productId'], self::workloadText($spec), $daten->punkteTotal())];
    }

    /** Offboarding: eigene Lizenz entziehen und löschen; zur Pulse-Company nur ein Hinweis */
    public function entferne(int $boxId, string $kundennr): array
    {
        set_time_limit(2 * self::WARTEN_SEKUNDEN + 120);
        try {
            $box = $this->storageBoxen->hole($boxId) ?? throw new HetznerException('Box gibt es nicht mehr – Pulse-IDs unbekannt, nichts entfernt.');
            if (!KundenBackup::gehoertZu($box, $kundennr)) {
                throw new HetznerException('Box gehört nicht zu diesem Kunden. Es wurde nichts entfernt.');
            }
            $labels = $box['labels'];
            $lizenzUid = $labels[KundenBackup::LABEL_PULSE_LIZENZ] ?? null;
            $companyUid = $labels[KundenBackup::LABEL_VSPC_COMPANY] ?? null;
            $tenantHinweis = $this->tenantHinweis($labels[KundenBackup::LABEL_PULSE_TENANT] ?? null);

            if (null === $lizenzUid) {
                return ['zustand' => 'erledigt', 'pulse_hinweis' => $tenantHinweis, 'hinweis' => 'Box hat keine von dieser App angelegte Pulse-Lizenz – in Pulse wurde nichts entfernt. Eine von Hand angelegte Lizenz bitte von Hand entziehen.'.$tenantHinweis];
            }
            $lizenz = $this->schreiber->lizenz($lizenzUid);
            $this->schreiber->pruefeLizenzLoeschbar($lizenz, $lizenzUid, $companyUid);

            if (!$this->schreiber->darfPulseSchreiben()) {
                return ['zustand' => 'erledigt', 'probe' => true, 'pulse_hinweis' => $tenantHinweis, 'hinweis' => sprintf('Probe – würde in Pulse die Lizenz „%s“ entziehen und löschen.%s', $lizenz['description'], $tenantHinweis)];
            }

            if (in_array($lizenz['assignStatus'] ?? '', ['Assigned', 'Assigning', 'FailedToRevoke', 'FailedToAssign'], true)) {
                $this->schreiber->entzieheLizenz($lizenzUid, $companyUid);
                $this->warte(fn () => $this->schreiber->lizenz($lizenzUid)['assignStatus'] ?? '', 'NotAssigned', ['FailedToRevoke'], 'Entziehen der Lizenz');
            }
            $this->schreiber->loescheLizenz($lizenzUid, $companyUid);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'pulse_hinweis' => $tenantHinweis, 'info' => sprintf('Lizenz „%s“ entzogen und gelöscht', $lizenz['description']), 'hinweis' => ltrim($tenantHinweis)];
    }

    /**
     * Das Pulse-Plugin kennt eine neue VSPC-Company erst nach seinem Abgleich: darum vorher immer
     * den Abgleich anstossen ("Sync Now"). Meldet die VSPC trotzdem 404 "Cannot find Company",
     * bis zu WARTEN_SEKUNDEN alle 15 Sekunden erneut versuchen.
     */
    private function legePulseCompanyAn(string $companyUid, bool $vorhandeneUebernehmen): ?string
    {
        $this->schreiber->synchronisierePulse();
        $ende = time() + self::WARTEN_SEKUNDEN;
        while (true) {
            try {
                return $this->schreiber->legePulseTenantAn($companyUid, $vorhandeneUebernehmen)['instanceUid'] ?? null;
            } catch (VspcException $e) {
                if (!str_contains($e->getMessage(), '(404)') || time() >= $ende) {
                    throw $e;
                }
            }
            sleep(15);
        }
    }

    private function tenantHinweis(?string $tenantUid): string
    {
        if (null === $tenantUid) {
            return '';
        }
        try {
            $name = $this->schreiber->pulseTenant($tenantUid)['name'] ?? $tenantUid;
        } catch (VspcException|HttpClientException) {
            $name = $tenantUid;
        }

        return sprintf(' Pulse-Company „%s“ bitte von Hand deaktivieren: propartner.veeam.com → „Pulse aufrufen“ → „Bei VCSP Pulse anmelden“ → Kunde öffnen → „Deactivate Customer Record“, danach in der VSPC im Pulse-Plugin „Sync Now“ (löschen geht nicht, auch nicht über die API).', $name);
    }

    /** Wartet, bis $status() den Zielwert liefert; bei einem Fehlerwert oder nach Ablauf: Exception */
    private function warte(callable $status, string $ziel, array $fehler, string $was): void
    {
        $ende = time() + self::WARTEN_SEKUNDEN;
        while (($aktuell = $status()) !== $ziel) {
            if (in_array($aktuell, $fehler, true)) {
                throw new VspcException(sprintf('%s fehlgeschlagen (%s). Bitte in der VSPC unter Pulse prüfen.', $was, $aktuell));
            }
            if (time() >= $ende) {
                throw new VspcException(sprintf('%s nach %d Minuten nicht abgeschlossen (Status %s). Bitte später den Schritt wiederholen.', $was, self::WARTEN_SEKUNDEN / 60, $aktuell));
            }
            sleep(self::WARTEN_ABSTAND);
        }
    }

    private static function workloadText(array $spec): string
    {
        return implode(', ', array_map(fn (array $w) => $w['count'].'× '.strstr($w['workloadId'], '_', true), $spec['workloads']));
    }
}

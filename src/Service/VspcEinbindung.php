<?php

namespace App\Service;

use App\Dto\OnboardingDaten;
use App\Hetzner\HetznerException;
use App\Hetzner\StorageBoxClient;
use App\Vspc\VspcClient;
use App\Vspc\VspcException;
use App\Vspc\VspcSchreiber;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Countries;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Company und Cloud-Connect-Tenant in der VSPC anlegen und wieder entfernen – PRODUKTIVSYSTEM.
 *
 * Aufbau wie bei den bestehenden Kunden (gelesen 2026-11-27):
 *  - Company: Agenten- und Server-Verwaltung ein, ohne Limit (wie 47 von 61 Kunden)
 *  - Company: Name = Firma, Land, "Default subscription plan", Login = Kürzel klein, keine E-Mail
 *  - Tenant: Name = Kürzel klein, gleiches Passwort wie der Company-Login, 1 Task,
 *    Standalone-Gateways, der Company zugeordnet
 *  - Backup-Ressource: das STBX-Repository der Box, Kontingent = Box-Grösse, WAN-Beschleuniger an
 *
 * Mit VSPC_SCHREIBEN=0 (Standard) wird nichts gesendet; die Schritte melden als "Probe", was sie täten.
 * IDs von Company und Tenant stehen als Labels an der Hetzner-Box; entfernt wird nur, was dort steht
 * UND markiert ist (Prüfung in VspcSchreiber).
 */
final class VspcEinbindung
{
    /** Neue VBR-Repositories kennt die VSPC erst nach ihrem nächsten Abgleich */
    private const WARTEN_AUF_REPO_SEKUNDEN = 600;
    private const WARTEN_AUF_REPO_ABSTAND = 15;

    public function __construct(
        private readonly VspcClient $vspc,
        private readonly VspcSchreiber $schreiber,
        private readonly KundenBackup $kundenBackup,
        private readonly StorageBoxClient $storageBoxen,
        #[Autowire(env: 'VSPC_WAN_BESCHLEUNIGER')]
        private readonly string $wanBeschleuniger,
    ) {
    }

    public static function login(OnboardingDaten $daten): string
    {
        return mb_strtolower((string) $daten->kuerzel);
    }

    private static function markierung(string $boxName, string $kundennr): string
    {
        return sprintf('%s Kunde %s · %s', VspcSchreiber::MARKIERUNG, $kundennr, $boxName);
    }

    /**
     * Onboarding: Company und zugeordneten Tenant anlegen (beide brauchen dasselbe Passwort,
     * das nur in diesem Aufruf bekannt ist). Gibt bei Erfolg die Zugangsdaten zur Anzeige zurück.
     */
    public function legeCompanyUndTenantAn(array $hetzner, string $kundennr, OnboardingDaten $daten, string $passwort): array
    {
        set_time_limit(900);
        $login = self::login($daten);
        $markierung = self::markierung((string) $hetzner['box'], $kundennr);

        try {
            $site = $this->vspc->site();
            $companySpec = [
                'organizationInput' => [
                    'name' => (string) $daten->firma,
                    'countryName' => Countries::getName((string) $daten->land, 'en'),
                    'locationAdmin0Code' => mb_strtolower((string) $daten->land),
                    'notes' => $markierung,
                ],
                'ownerCredentials' => ['userName' => $login],
                'subscriptionPlanUid' => $this->vspc->standardAboPlan(),
                'isRestAccessEnabled' => false,
                'isAlarmDetectEnabled' => false,
                // Wie bei den meisten Kunden: Agenten- und Server-Verwaltung erlaubt, ohne Limit
                // (in der VSPC-Liste Spalte "Backup Resources" = Assigned)
                'companyServices' => ['remoteServices' => [
                    'isBackupResourcesEnabled' => true,
                    'backupAgentsManagement' => ['isHardQuotaEnabled' => false, 'workstationAgentsQuota' => null, 'serverAgentsQuota' => null],
                    'backupServersManagement' => ['backupServerQuota' => null],
                ]],
            ];
            $tenantSpec = [
                'credentials' => ['userName' => $login],
                'description' => $markierung,
                'maxConcurrentTask' => 1,
                'gatewaySelectionType' => 'StandaloneGateways',
                'gatewayPoolsUids' => [],
                'isGatewayFailoverEnabled' => false,
                'isLeaseExpirationEnabled' => false,
                'isThrottlingEnabled' => false,
                'isBackupProtectionEnabled' => false,
            ];

            if (!$this->schreiber->darfSchreiben()) {
                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf(
                    'Probe – würde in der VSPC anlegen: Company „%s“ (%s, Default-Abo-Plan, Login „%s“, keine E-Mail) und Tenant „%s“ auf Site %s (1 Task, Standalone-Gateway), beide markiert „%s“',
                    $companySpec['organizationInput']['name'], $companySpec['organizationInput']['countryName'], $login, $login, $site['siteName'], $markierung,
                )];
            }

            // Erneut prüfen, unmittelbar vor dem Anlegen
            if ([] !== $konflikte = $this->vspc->konflikte((string) $daten->kuerzel, (string) $daten->firma)) {
                return ['zustand' => 'fehler', 'meldung' => 'In der VSPC gibt es inzwischen: '.implode(', ', $konflikte).'. Es wurde nichts angelegt.'];
            }

            $company = $this->schreiber->legeCompanyAn($companySpec, $passwort);
            $this->kundenBackup->merkeVbrId((int) $hetzner['id'], KundenBackup::LABEL_VSPC_COMPANY, $company['instanceUid']);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => 'VSPC-Company: '.$e->getMessage()];
        }

        $zugang = ['vspc_login' => $login, 'vspc_passwort' => $passwort];
        try {
            $tenant = $this->schreiber->legeTenantAn($site['siteUid'], $tenantSpec + ['assignedForCompany' => $company['instanceUid']], $passwort);
            $this->kundenBackup->merkeVbrId((int) $hetzner['id'], KundenBackup::LABEL_VSPC_TENANT, $tenant['instanceUid']);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'zugangsdaten' => $zugang, 'meldung' => sprintf(
                'Company „%s“ ist angelegt, der Tenant nicht: %s. Bitte Tenant „%s“ mit dem angezeigten Passwort von Hand anlegen und der Company zuordnen (Beschreibung „%s“).',
                $daten->firma, $e->getMessage(), $login, $markierung,
            )];
        }

        return [
            'zustand' => 'erledigt',
            'company' => $company['instanceUid'],
            'tenant' => $tenant['instanceUid'],
            'site' => $site['siteUid'],
            'backupServer' => $site['backupServerUid'],
            'info' => sprintf('Company „%s“ und Tenant „%s“ angelegt', $daten->firma, $login),
            'zugangsdaten' => $zugang,
        ];
    }

    /** Onboarding: die Box (als VBR-Repository) dem Tenant als Backup-Ressource zuweisen */
    public function weiseBackupRessourceZu(array $hetzner, array $vspc): array
    {
        set_time_limit(self::WARTEN_AUF_REPO_SEKUNDEN + 300);
        try {
            $box = $this->storageBoxen->hole((int) $hetzner['id']) ?? throw new HetznerException('Box nicht mehr vorhanden');
            $repositoryUid = $hetzner['vbr_repository'] ?? ($box['labels'][KundenBackup::LABEL_VBR_REPOSITORY] ?? null);
            $spec = [
                'repositoryUid' => $repositoryUid ?? '‹ID des neuen VBR-Repositorys›',
                'cloudRepositoryName' => $box['name'],
                'storageQuota' => (int) $box['storage_box_type']['size'],
                'isServersQuotaUnlimited' => true,
                'isWorkstationsQuotaUnlimited' => true,
                'isVmsQuotaUnlimited' => true,
                'isWanAccelerationEnabled' => true,
                'wanAcceleratorUid' => $this->wanBeschleuniger,
                'isDefault' => true,
            ];

            if (!$this->schreiber->darfSchreiben() || !empty($vspc['probe'])) {
                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf(
                    'Probe – würde dem Tenant „%s“ zuweisen: Repository „%s“, Kontingent %s, Server/Workstations/VMs unbegrenzt, WAN-Beschleuniger an',
                    $box['labels']['kuerzel'] ?? '?', $spec['cloudRepositoryName'], self::groesse($spec['storageQuota']),
                )];
            }
            if (null === $repositoryUid || empty($vspc['tenant'])) {
                return ['zustand' => 'fehler', 'meldung' => 'VBR-Repository oder VSPC-Tenant unbekannt. Es wurde nichts zugewiesen.'];
            }

            // Die VSPC übernimmt neue VBR-Repositories erst bei ihrem nächsten Abgleich
            $ende = time() + self::WARTEN_AUF_REPO_SEKUNDEN;
            while (!$this->vspc->kenntRepository($vspc['backupServer'], $repositoryUid)) {
                if (time() >= $ende) {
                    return ['zustand' => 'fehler', 'meldung' => sprintf('Die VSPC kennt das Repository %s auch nach %d Minuten noch nicht. Bitte später den Schritt wiederholen.', $box['name'], self::WARTEN_AUF_REPO_SEKUNDEN / 60)];
                }
                sleep(self::WARTEN_AUF_REPO_ABSTAND);
            }

            $this->schreiber->legeBackupRessourceAn($vspc['tenant'], $spec);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => 'VSPC-Backup-Ressource: '.$e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'info' => sprintf('%s mit %s zugewiesen', $box['name'], self::groesse($spec['storageQuota']))];
    }

    /** Offboarding: Tenant entfernen (Backup-Dateien bleiben; sie verschwinden mit der Box) */
    public function entferneTenant(int $boxId, string $kundennr): array
    {
        set_time_limit(600);
        try {
            [$box, $uid] = $this->boxUndLabel($boxId, $kundennr, KundenBackup::LABEL_VSPC_TENANT);
            if (null === $uid) {
                return ['zustand' => 'erledigt', 'hinweis' => 'Box hat keinen von dieser App angelegten VSPC-Tenant – in der VSPC wurde nichts entfernt. Ein von Hand angelegter Tenant bitte von Hand entfernen.'];
            }
            $login = mb_strtolower((string) ($box['labels']['kuerzel'] ?? ''));
            $tenant = $this->schreiber->tenant($uid);
            $this->schreiber->pruefeTenantLoeschbar($tenant, $uid, $login);

            if (!$this->schreiber->darfSchreiben()) {
                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf('Probe – würde in der VSPC entfernen: Tenant „%s“ (Backup-Dateien bleiben liegen)', $tenant['name'])];
            }
            $this->schreiber->loescheTenant($uid, $login);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'info' => sprintf('Tenant „%s“ entfernt', $tenant['name'])];
    }

    /** Offboarding: Company entfernen – erst wenn ihr kein Tenant mehr zugeordnet ist */
    public function entferneCompany(int $boxId, string $kundennr): array
    {
        set_time_limit(600);
        try {
            [$box, $uid] = $this->boxUndLabel($boxId, $kundennr, KundenBackup::LABEL_VSPC_COMPANY);
            if (null === $uid) {
                return ['zustand' => 'erledigt', 'hinweis' => 'Box hat keine von dieser App angelegte VSPC-Company – in der VSPC wurde nichts entfernt. Eine von Hand angelegte Company bitte von Hand entfernen.'];
            }
            $login = mb_strtolower((string) ($box['labels']['kuerzel'] ?? ''));

            if (!$this->schreiber->darfSchreiben()) {
                // In der Probe ist der Tenant noch da, darum hier ohne die Tenant-Prüfung
                $company = $this->schreiber->pruefeCompanyLoeschbar($uid, $login, false);

                return ['zustand' => 'erledigt', 'probe' => true, 'hinweis' => sprintf('Probe – würde in der VSPC entfernen: Company „%s“ (ohne Agenten zu deinstallieren), sobald ihr kein Tenant mehr zugeordnet ist', $company['name'])];
            }
            $company = $this->schreiber->pruefeCompanyLoeschbar($uid, $login, true);
            $this->schreiber->loescheCompany($uid, $login);
        } catch (VspcException|HetznerException|HttpClientException $e) {
            return ['zustand' => 'fehler', 'meldung' => $e->getMessage()];
        }

        return ['zustand' => 'erledigt', 'info' => sprintf('Company „%s“ entfernt', $company['name'])];
    }

    /** @return array{0: array, 1: ?string} Box und der Wert eines Labels; Box muss dem Kunden gehören */
    private function boxUndLabel(int $boxId, string $kundennr, string $label): array
    {
        $box = $this->storageBoxen->hole($boxId) ?? throw new HetznerException('Box gibt es nicht mehr – VSPC-IDs unbekannt, nichts entfernt.');
        if (!KundenBackup::gehoertZu($box, $kundennr)) {
            throw new HetznerException('Box gehört nicht zu diesem Kunden. Es wurde nichts entfernt.');
        }

        return [$box, $box['labels'][$label] ?? null];
    }

    private static function groesse(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 2 ** 40, 1, '.', ''), '0'), '.').' TiB';
    }
}

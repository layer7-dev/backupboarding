<?php

namespace App\Hetzner;

/**
 * Bereitet eine Storage Box aus der Hetzner API für die Anzeige auf (Belegung, Zugriffsarten).
 */
final class BoxAnsicht
{
    /** Zugriffsarten aus access_settings, in Anzeige-Reihenfolge */
    private const ZUGRIFFE = [
        'samba_enabled' => 'SMB',
        'ssh_enabled' => 'SSH / SFTP',
        'webdav_enabled' => 'WebDAV',
        'reachable_externally' => 'Extern erreichbar',
    ];

    public static function aufbereiten(array $box): array
    {
        $kapazitaet = (int) ($box['storage_box_type']['size'] ?? 0);
        $stats = $box['stats'] ?? [];
        $belegt = (int) ($stats['size'] ?? 0);
        $prozent = $kapazitaet > 0 ? min(100, $belegt / $kapazitaet * 100) : 0;

        $zugriffe = [];
        foreach (self::ZUGRIFFE as $feld => $label) {
            $zugriffe[$label] = (bool) ($box['access_settings'][$feld] ?? false);
        }

        return [
            'id' => $box['id'],
            'name' => $box['name'],
            'typ' => strtoupper($box['storage_box_type']['name'] ?? '?'),
            'standort' => $box['location']['name'] ?? '?',
            'status' => $box['status'] ?? '?',
            'server' => $box['server'] ?? null,
            'benutzer' => $box['username'] ?? null,
            'erstellt' => isset($box['created']) ? new \DateTimeImmutable($box['created']) : null,
            'labels' => $box['labels'] ?? [],
            'kapazitaet' => $kapazitaet,
            'belegt' => $belegt,
            'daten' => (int) ($stats['size_data'] ?? 0),
            'snapshots' => (int) ($stats['size_snapshots'] ?? 0),
            'prozent' => $prozent,
            'stufe' => $prozent >= 90 ? 'kritisch' : ($prozent >= 75 ? 'warn' : 'ok'),
            'zugriffe' => $zugriffe,
        ];
    }
}

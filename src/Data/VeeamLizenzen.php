<?php

namespace App\Data;

/**
 * Veeam-Editionen mit Punkten pro Instanz je Workload-Typ.
 */
final class VeeamLizenzen
{
    public const TYPEN = [
        'vm' => 'VM',
        'server' => 'Server',
        'workstation' => 'Workstation',
    ];

    public const EDITIONEN = [
        'VBR Standard' => ['vm' => 5, 'server' => 11, 'workstation' => 4],
        'VBR Enterprise' => ['vm' => 9, 'server' => 11, 'workstation' => 4],
        'VBR Enterprise Plus' => ['vm' => 11, 'server' => 11, 'workstation' => 4],
    ];

    /** Typen, deren Punktwerte noch nicht bestätigt sind */
    public const UNBESTAETIGT = [];

    /** Punkte pro Instanz für eine Edition und einen Workload-Typ */
    public static function punkte(string $edition, string $typ): int
    {
        return self::EDITIONEN[$edition][$typ] ?? 0;
    }
}

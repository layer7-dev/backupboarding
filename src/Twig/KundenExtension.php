<?php

namespace App\Twig;

use App\Data\Kunden;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Stellt die Kundenliste in Twig bereit (z. B. für die Navigation) */
final class KundenExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('kunden', Kunden::alle(...))];
    }
}

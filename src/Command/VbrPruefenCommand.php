<?php

namespace App\Command;

use App\Vbr\VbrClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Nur lesend: prüft Anmeldung an der VBR REST API und listet die Infrastruktur auf.
 */
#[AsCommand(name: 'app:vbr:pruefen', description: 'VBR-Verbindung testen (nur lesend)')]
final class VbrPruefenCommand extends Command
{
    public function __construct(private readonly VbrClient $vbr)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $info = $this->vbr->serverInfo();
        $io->success(sprintf('Angemeldet an %s (VBR %s)', $info['name'] ?? '?', $info['buildVersion'] ?? '?'));

        $io->section('Repositories');
        $io->table(['Name', 'Typ', 'Beschreibung'], array_map(
            fn (array $r) => [$r['name'] ?? '', $r['type'] ?? '', mb_strimwidth((string) ($r['description'] ?? ''), 0, 50, '…')],
            $this->vbr->repositories(),
        ));

        $io->section('Credentials');
        $io->table(['Benutzer', 'Typ', 'Beschreibung'], array_map(
            fn (array $c) => [$c['username'] ?? '', $c['type'] ?? '', mb_strimwidth((string) ($c['description'] ?? ''), 0, 50, '…')],
            $this->vbr->credentials(),
        ));

        $io->section('Verwaltete Server');
        $io->table(['Name', 'Typ'], array_map(
            fn (array $s) => [$s['name'] ?? '', $s['type'] ?? ''],
            $this->vbr->verwalteteServer(),
        ));

        return Command::SUCCESS;
    }
}

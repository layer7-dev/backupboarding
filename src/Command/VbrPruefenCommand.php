<?php

namespace App\Command;

use App\Service\VbrEinbindung;
use App\Vbr\VbrClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Nur lesend: prüft Anmeldung an der VBR REST API und listet die Infrastruktur auf.
 */
#[AsCommand(name: 'app:vbr:pruefen', description: 'VBR-Verbindung testen (nur lesend)')]
final class VbrPruefenCommand extends Command
{
    public function __construct(private readonly VbrClient $vbr, private readonly VbrEinbindung $einbindung)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('probe', null, InputOption::VALUE_REQUIRED, 'Kürzel: Vorabprüfung in VBR und die Repository-Daten zeigen, die angelegt würden (sendet nichts)');
        $this->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Nur die vollständige Konfiguration dieses Repositories (Name) als JSON zeigen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (null !== $kuerzel = $input->getOption('probe')) {
            $praefix = 'STBX-'.$kuerzel;
            $konflikte = $this->einbindung->konflikte($praefix);
            [] === $konflikte ? $io->success("$praefix: in VBR frei") : $io->warning("$praefix schon vorhanden:\n".implode("\n", $konflikte));
            $io->writeln(sprintf('Schreiben: %s', $this->vbr->darfSchreiben() ? 'EIN (VBR_SCHREIBEN=1)' : 'aus (Probe)'));
            $spec = $this->vbr->smbRepositorySpec($praefix.'-123456', VbrEinbindung::sharePfad('u123456.your-storagebox.de'), '‹ID des neuen Credentials›', $praefix.'-123456 · Kunde 0');
            $output->writeln(json_encode($spec, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }

        if (null !== $name = $input->getOption('repo')) {
            foreach ($this->vbr->repositories() as $r) {
                if (($r['name'] ?? null) === $name) {
                    $output->writeln(json_encode($this->vbr->repository($r['id']), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

                    return Command::SUCCESS;
                }
            }
            $io->error(sprintf('Repository "%s" nicht gefunden', $name));

            return Command::FAILURE;
        }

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

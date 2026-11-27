<?php

namespace App\Command;

use App\Dto\OnboardingDaten;
use App\Service\PulseEinbindung;
use App\Vspc\VspcClient;
use App\Vspc\VspcSchreiber;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Nur lesend: Vorabprüfung der VSPC (Company, Tenant, Login, Pulse) für Kürzel und Firma.
 */
#[AsCommand(name: 'app:vspc:pruefen', description: 'VSPC-Vorabprüfung für Kürzel und Firma (nur lesend)')]
final class VspcPruefenCommand extends Command
{
    public function __construct(private readonly VspcClient $vspc, private readonly VspcSchreiber $schreiber, private readonly PulseEinbindung $pulse)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('kuerzel', InputArgument::REQUIRED, 'Kürzel, z. B. TESTBB');
        $this->addArgument('firma', InputArgument::REQUIRED, 'Firmenname');
        $this->addOption('edition', null, InputOption::VALUE_REQUIRED, 'Zeigt die Pulse-Lizenz, die angelegt würde, z. B. "VBR Standard"');
        $this->addOption('vm', null, InputOption::VALUE_REQUIRED, 'Anzahl VMs', 0);
        $this->addOption('server', null, InputOption::VALUE_REQUIRED, 'Anzahl Server', 0);
        $this->addOption('workstation', null, InputOption::VALUE_REQUIRED, 'Anzahl Workstations', 0);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $kuerzel = $input->getArgument('kuerzel');
        $firma = $input->getArgument('firma');

        $site = $this->vspc->site();
        $io->writeln(sprintf('Site: %s (%s) · Abo-Plan „Default“: %s · Schreiben: %s',
            $site['siteName'], $site['siteUid'], $this->vspc->standardAboPlan(),
            $this->schreiber->darfSchreiben() ? 'EIN (VSPC_SCHREIBEN=1)' : 'aus (Probe)'));

        $io->writeln('Pulse schreiben: '.($this->schreiber->darfPulseSchreiben() ? 'EIN (PULSE_SCHREIBEN=1)' : 'aus (Probe)'));
        if (null !== $edition = $input->getOption('edition')) {
            $daten = new OnboardingDaten();
            $daten->firma = $firma;
            $daten->kuerzel = $kuerzel;
            $daten->edition = $edition;
            $daten->anzahlVm = (int) $input->getOption('vm');
            $daten->anzahlServer = (int) $input->getOption('server');
            $daten->anzahlWorkstation = (int) $input->getOption('workstation');
            $io->writeln(sprintf('Pulse-Lizenz (%d Punkte laut App), würde gesendet:', $daten->punkteTotal()));
            $io->writeln(json_encode($this->pulse->lizenzSpec($daten, new \DateTimeImmutable('now', new \DateTimeZone('Europe/Zurich'))), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        }

        $konflikte = $this->vspc->konflikte($kuerzel, $firma);
        if ([] === $konflikte) {
            $io->success(sprintf('%s / %s: in VSPC und Pulse frei', $kuerzel, $firma));

            return Command::SUCCESS;
        }
        $io->warning(sprintf("%s / %s schon vorhanden:\n%s", $kuerzel, $firma, implode("\n", $konflikte)));

        return Command::FAILURE;
    }
}

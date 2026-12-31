<?php

namespace App\Command;

use App\Bank;
use App\Webhook\SendDueWebhooks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:bank:run', description: 'Envoie les webhooks et encaisse les paiements « après le délai ».')]
final class RunBankCommand extends Command implements SignalableCommandInterface
{
    /** La pause entre deux passages, en secondes. */
    private const PAUSE = 0.25;

    private bool $stopping = false;

    public function __construct(
        private readonly Bank $bank,
        private readonly SendDueWebhooks $sendDueWebhooks,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'S’arrêter après ce nombre de secondes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = $input->getOption('time-limit');
        $end = null === $limit ? null : $this->clock->now()->getTimestamp() + (int) $limit;
        $output->writeln('Banque démarrée.', OutputInterface::VERBOSITY_VERBOSE);

        while (!$this->stopping && (null === $end || $this->clock->now()->getTimestamp() < $end)) {
            $this->bank->collectLatePayments();
            // Sur « SIGTERM », l'envoi en cours se termine, et aucun autre ne commence : le reste partira au redémarrage.
            ($this->sendDueWebhooks)(fn (): bool => $this->stopping);
            // Rien ne doit rester en mémoire d'un passage à l'autre.
            $this->entityManager->clear();
            $this->clock->sleep(self::PAUSE);
        }
        $output->writeln('Banque arrêtée.', OutputInterface::VERBOSITY_VERBOSE);

        return Command::SUCCESS;
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return [\SIGTERM, \SIGINT];
    }

    /** Le passage en cours se termine, puis la boucle s'arrête. */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopping = true;

        return false;
    }
}

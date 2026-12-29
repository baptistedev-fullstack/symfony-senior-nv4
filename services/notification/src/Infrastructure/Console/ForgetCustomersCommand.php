<?php

namespace App\Infrastructure\Console;

use App\Domain\Customer;
use App\Infrastructure\Messaging\Incoming\OrderContact;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Efface les adresses et les références des commandes anciennes, et garde les faits. La relancer ne change rien.
 *
 * Deux endroits les gardent : la table « customer » et « failed ». L'inbox ne retient que des identifiants de messages.
 */
#[AsCommand('app:customers:forget', 'Efface les adresses email des commandes anciennes')]
final readonly class ForgetCustomersCommand
{
    /** Dix ans : au-delà, c'est une faute de frappe. */
    private const MAX_DAYS = 3650;

    public function __construct(
        private DoctrineCustomers $customers,
        private ClockInterface $clock,
        private Connection $connection,
        #[Autowire(service: 'messenger.transport.failed')] private ListableReceiverInterface $failed,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Âge, en jours, du premier message de la commande')] string $days = '30',
    ): int {
        // Zéro effacerait des adresses dont les emails partent à peine.
        if (1 !== preg_match('/^[1-9]\d{0,3}$/D', $days) || (int) $days > self::MAX_DAYS) {
            $io->error(\sprintf('--days attend un nombre entier de 1 à %d.', self::MAX_DAYS));

            return Command::INVALID;
        }
        $limit = $this->clock->now()->modify("-$days days");

        $orders = $this->customers->receivedBefore($limit);
        foreach ($orders as $orderId) {
            $this->customers->change($orderId, static fn (Customer $customer) => $customer->forget());
        }
        $removed = $this->cleanFailed($limit);

        $forgotten = \count($orders);
        $io->success(\sprintf(
            '%d client%s, %d message%s de « failed ».',
            $forgotten, $forgotten > 1 ? 's oubliés' : ' oublié', $removed, $removed > 1 ? 's retirés' : ' retiré',
        ));

        return Command::SUCCESS;
    }

    /**
     * Un « order.contact » porte l'adresse, et un message illisible peut la citer. Les autres ne portent que la commande,
     * et les erreurs gardées avec eux ne recopient pas l'adresse : ils restent, et se rejouent sans rien envoyer.
     */
    private function cleanFailed(\DateTimeImmutable $limit): int
    {
        $removed = 0;
        // Pas all() : il cache un message qu'un rejeu manqué a remis à plus tard. find() les voit tous.
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM messenger_messages WHERE queue_name = 'failed'");
        foreach (array_filter(array_map($this->failed->find(...), $ids)) as $envelope) {
            $message = $envelope->getMessage();
            $forget = match (true) {
                $message instanceof OrderContact => $this->customers->isForgotten($message->orderId) || $this->failedSince($envelope) < $limit,
                $message instanceof MessageDecodingFailedException => $this->failedSince($envelope) < $limit,
                default => false,
            };
            if ($forget) {
                $this->failed->reject($envelope);
                ++$removed;
            }
        }

        return $removed;
    }

    /** Le premier échec : un rejeu manqué réécrit le message, qui paraîtrait neuf. */
    private function failedSince(Envelope $envelope): \DateTimeInterface
    {
        $dates = array_map(static fn (RedeliveryStamp $stamp): \DateTimeInterface => $stamp->getRedeliveredAt(), $envelope->all(RedeliveryStamp::class));

        return [] === $dates ? $this->clock->now() : min($dates);
    }
}

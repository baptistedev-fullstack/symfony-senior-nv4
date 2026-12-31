<?php

namespace App\Infrastructure\Web;

use App\Application\Transaction;
use App\Infrastructure\Jobs\RecordBankAnswer;
use App\Infrastructure\Persistence\ReceivedWebhooks;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Un webhook dont la signature est bonne : POST /webhook/bank.
 *
 * Il ne décide rien, il range un travail. La banque répète le sien jusqu'à une réponse 2xx : ce qui est illisible ou
 * contradictoire est donc accepté ici, puis échoue dans un worker et finit dans « failed », au lieu de revenir sans fin.
 */
#[AsRemoteEventConsumer('bank')]
final readonly class BankWebhookConsumer implements ConsumerInterface
{
    public function __construct(
        private Transaction $transaction,
        private ReceivedWebhooks $webhooks,
        #[Target('job.bus')] private MessageBusInterface $jobBus,
        private LoggerInterface $logger,
    ) {
    }

    public function consume(RemoteEvent $event): void
    {
        $type = $event->getName();
        if (!\in_array($type, [RecordBankAnswer::PAID, RecordBankAnswer::DECLINED], true)) {
            $this->logger->warning('Webhook de type inconnu, sans effet : {type}', ['type' => mb_substr($type, 0, 100)]);

            return;
        }

        // Un nombre démesuré, que PHP lit « infini », ne s'écrit pas en JSON : il devient 0, donc un montant refusé.
        $payload = (string) json_encode($event->getPayload(), \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $this->transaction->run(function () use ($event, $type, $payload): void {
            if ($this->webhooks->remember($event->getId())) {
                $this->jobBus->dispatch(new RecordBankAnswer($type, $payload));
            }
        });
    }
}

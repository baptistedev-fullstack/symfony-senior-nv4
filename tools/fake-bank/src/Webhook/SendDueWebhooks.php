<?php

namespace App\Webhook;

use App\Entity\OutgoingWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\TransportInterface;
use Symfony\Component\Webhook\Subscriber;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * Envoie les webhooks dont l'heure est venue. La signature « Standard Webhooks » est celle du composant Webhook.
 *
 * L'envoi est noté après la réponse : un worker tué entre les deux renverra le même webhook. Paiement peut donc le
 * recevoir deux fois, mais ne peut pas le manquer.
 */
final readonly class SendDueWebhooks
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'webhook.transport')] private TransportInterface $transport,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(env: 'PAYMENT_WEBHOOK_URL')] private string $url,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_WEBHOOK_SECRET')] private string $secret,
    ) {
    }

    public function __invoke(): void
    {
        $due = $this->entityManager
            ->createQuery('SELECT w FROM '.OutgoingWebhook::class.' w WHERE w.nextAttemptAt <= :now ORDER BY w.nextAttemptAt')
            ->setParameter('now', $this->clock->now(), 'datetime_immutable')
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        foreach ($due as $webhook) {
            $this->send($webhook);
            // Un par un : un arrêt en cours de route ne fait renvoyer que celui-là. Aucun verrou pendant l'envoi.
            $this->entityManager->flush();
        }
    }

    private function send(OutgoingWebhook $webhook): void
    {
        try {
            $this->transport->send(new Subscriber($this->url, $this->secret), new RemoteEvent($webhook->type, $webhook->id, ['data' => $webhook->data]));
        } catch (HttpClientException $exception) {
            // Paiement est arrêté, lent ou refuse : ce n'est pas une panne de la banque, qui réessaiera.
            $wait = $webhook->failed($this->clock->now());
            $this->logger->notice('Webhook {id} non reçu, nouvel essai dans {wait} s : {reason}', ['id' => $webhook->id, 'wait' => $wait, 'reason' => $exception->getMessage()]);

            return;
        }

        $webhook->delivered($this->clock->now());
        $this->logger->notice('Webhook {id} reçu ({type}).', ['id' => $webhook->id, 'type' => $webhook->type]);
    }
}

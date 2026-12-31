<?php

namespace App\Webhook;

use App\Entity\OutgoingWebhook;
use Doctrine\ORM\EntityManagerInterface;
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
final class SendDueWebhooks
{
    /** @var array<string, true> les webhooks dont l'échec est déjà au journal : le worker repasse sans cesse */
    private array $reported = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'webhook.transport')] private readonly TransportInterface $transport,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'PAYMENT_WEBHOOK_URL')] private readonly string $url,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_WEBHOOK_SECRET')] private readonly string $secret,
    ) {
    }

    /**
     * @param ?\Closure(): bool $stopping dit, avant chaque envoi, s'il faut s'arrêter là
     */
    public function __invoke(?\Closure $stopping = null): void
    {
        // Les identifiants seuls : une ligne illisible ne doit pas empêcher de lire les autres.
        $ids = $this->entityManager
            ->createQuery('SELECT w.id FROM '.OutgoingWebhook::class.' w WHERE w.nextAttemptAt <= :now ORDER BY w.nextAttemptAt')
            ->setParameter('now', $this->clock->now(), 'datetime_immutable')
            ->getSingleColumnResult();

        foreach ($ids as $id) {
            if (null !== $stopping && $stopping()) {
                return;
            }
            try {
                $webhook = $this->entityManager->find(OutgoingWebhook::class, $id);
                if (null !== $webhook) {
                    $this->send($webhook);
                }
            } catch (\Throwable $exception) {
                // Une lecture interrompue peut laisser un objet à moitié rempli dans Doctrine.
                $this->entityManager->clear();
                if (!isset($this->reported[$id])) {
                    $this->reported[$id] = true;
                    $this->logger->error('Webhook {id} impossible à envoyer ; les autres partent.', ['id' => $id, 'exception' => $exception]);
                }
                continue;
            }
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

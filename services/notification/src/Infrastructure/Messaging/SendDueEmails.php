<?php

namespace App\Infrastructure\Messaging;

use App\Domain\Customer;
use App\Infrastructure\Mail\OrderMailer;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Envoie les emails dus après l'enregistrement de l'événement, hors de sa transaction.
 *
 * Chaque email a la sienne : envoyé sous le verrou de la ligne, puis noté, avant le suivant. Un second envoi qui échoue
 * ne fait donc pas repartir le premier. L'événement, lui, est relancé, puis mis dans « failed » : l'inbox ignore alors son
 * handler, déjà fait, et ce middleware reprend ce qui reste à envoyer.
 *
 * Un email repart si le serveur l'a pris sans que le worker l'apprenne, ou si sa note ne s'enregistre pas. Son Message-ID
 * est le même.
 */
final readonly class SendDueEmails implements MiddlewareInterface
{
    public function __construct(
        private DoctrineCustomers $customers,
        private OrderMailer $mailer,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $envelope = $stack->next()->handle($envelope, $stack);

        $message = $envelope->getMessage();
        if ($message instanceof AboutAnOrder && null !== $envelope->last(ReceivedStamp::class)) {
            do {
                $more = $this->customers->change($message->orderId, $this->sendOne(...));
            } while ($more);
        }

        return $envelope;
    }

    /** @return bool s'il reste un email à envoyer */
    private function sendOne(Customer $customer): bool
    {
        $due = $customer->toSend();
        if ([] === $due) {
            return false;
        }
        $this->mailer->send($customer, $due[0]);
        $customer->sent($due[0]);

        return \count($due) > 1;
    }
}

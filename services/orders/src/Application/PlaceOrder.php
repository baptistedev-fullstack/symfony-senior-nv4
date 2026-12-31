<?php

namespace App\Application;

use App\Domain\Event\ContactWasGiven;
use App\Domain\Order;
use Psr\Clock\ClockInterface;

/**
 * Passe une commande, une seule fois par formulaire.
 */
final readonly class PlaceOrder
{
    public function __construct(
        private Orders $orders,
        private OrderReferences $references,
        private OrderEvents $events,
        private Transaction $transaction,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $quantities par référence de produit
     */
    public function __invoke(string $formId, array $quantities, string $email): Order
    {
        return $this->transaction->run(function () use ($formId, $quantities, $email): Order {
            // En premier : le verrou fait attendre un second clic, qui retrouve alors la commande.
            $existing = $this->orders->ofForm($formId);
            if (null !== $existing) {
                return $existing;
            }

            $order = Order::place($this->references->id(), $this->references->reference(), $formId, $quantities, $this->clock->now());
            $this->orders->add($order);
            // L'email n'est pas enregistré avec la commande : il part avec son événement, puis le service l'oublie.
            $this->events->publish(...$order->pullEvents(), ...[new ContactWasGiven($order->id, $order->reference, $email)]);

            return $order;
        });
    }
}

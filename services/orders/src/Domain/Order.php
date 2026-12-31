<?php

namespace App\Domain;

use App\Domain\Event\OrderWasCancelled;
use App\Domain\Event\OrderWasConfirmed;
use App\Domain\Event\OrderWasPlaced;
use App\Domain\Event\OrderWasRefused;
use App\Domain\Refusal\CancellationTooLate;
use App\Domain\Refusal\InvalidQuantity;
use App\Domain\Refusal\NotCancellable;
use App\Domain\Refusal\NothingToOrder;
use App\Domain\Refusal\UnknownProduct;

/**
 * Une commande : des lignes et un total figés, et un état qui n'avance que dans un sens.
 *
 * Les autres services répondent par des messages : ils peuvent arriver deux fois, ou dans un autre ordre que prévu.
 * Une réponse déjà connue ne change rien ; une réponse contraire est une ContradictoryAnswer.
 */
final class Order
{
    private const CANCELLATION_DELAY = 'PT24H';

    /** @var list<OrderLine> */
    public readonly array $lines;

    private readonly Money $total;

    /** @var list<Shortage> */
    private array $shortages;

    /** @var list<object> */
    private array $events = [];

    /**
     * @param list<OrderLine> $lines
     * @param list<Shortage>  $shortages
     */
    private function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly string $formId,
        array $lines,
        public readonly \DateTimeImmutable $placedAt,
        private OrderStatus $status,
        private ?PaymentRequest $paymentRequest,
        private ?RefusalReason $reason,
        array $shortages,
        private ?Refund $refund,
    ) {
        if ('' === $id || '' === $reference || '' === $formId) {
            throw new CorruptedOrder('Une commande a un identifiant, une référence et un formulaire.');
        }
        if ([] === $lines) {
            throw new CorruptedOrder('Une commande a au moins une ligne.');
        }
        if (\count(array_column($lines, 'ref', 'ref')) !== \count($lines)) {
            throw new CorruptedOrder('Un produit tient sur une seule ligne.');
        }
        if ((OrderStatus::ToPay === $status) !== (null !== $paymentRequest)) {
            throw new CorruptedOrder('Seule une commande à payer a une demande de paiement, et elle en a une.');
        }
        if ((OrderStatus::Refused === $status) !== (null !== $reason)) {
            throw new CorruptedOrder('Seule une commande refusée a une raison, et elle en a une.');
        }
        if ((RefusalReason::Stock === $reason) !== ([] !== $shortages)) {
            throw new CorruptedOrder('Seul un refus du stock a des manques, et il en a toujours.');
        }

        // Recopiées : une référence PHP gardée par l'appelant changerait la commande sans passer par elle.
        $this->lines = array_map(static fn (OrderLine $line): OrderLine => $line, $lines);
        $this->shortages = $this->shortagesOfLines($shortages);
        $this->total = array_reduce($this->lines, static fn (Money $sum, OrderLine $line): Money => $sum->plus($line->total()), Money::ofCents(0));
        // Le remboursement partiel n'existe pas.
        if (null !== $refund && $refund->cents !== $this->total->cents) {
            throw new CorruptedOrder('Un remboursement rend le total de la commande.');
        }
    }

    /**
     * @param array<array-key, mixed> $quantities par référence, telles que le formulaire les envoie ; 0 : pas voulu
     */
    public static function place(string $id, string $reference, string $formId, array $quantities, \DateTimeImmutable $now): self
    {
        $lines = self::linesFor($quantities);
        if ([] === $lines) {
            throw new NothingToOrder();
        }

        // La base ne garde que la seconde : l'heure retenue ici est la même que celle relue.
        $order = new self($id, $reference, $formId, $lines, $now->setMicrosecond(0), OrderStatus::Checking, null, null, [], null);
        $order->events[] = new OrderWasPlaced($id, $order->lines, $order->total->cents);

        return $order;
    }

    /**
     * Relit une commande enregistrée : ses invariants sont revérifiés, et le total relu doit être le bon.
     *
     * Un remboursement est accepté dans tous les états : les messages peuvent se croiser.
     *
     * @param list<OrderLine> $lines
     * @param list<Shortage>  $shortages
     */
    public static function restore(string $id, string $reference, string $formId, array $lines, Money $total, \DateTimeImmutable $placedAt, OrderStatus $status, ?PaymentRequest $paymentRequest, ?RefusalReason $reason, array $shortages, ?Refund $refund): self
    {
        $order = new self($id, $reference, $formId, $lines, $placedAt, $status, $paymentRequest, $reason, $shortages, $refund);
        if (!$order->total->equals($total)) {
            throw new CorruptedOrder('Le total n\'est pas celui des lignes.');
        }

        return $order;
    }

    /** La page de paiement est prête. Arrivée après une réponse définitive, elle ne sert plus à rien. */
    public function askPayment(string $url, \DateTimeImmutable $deadline): void
    {
        if (OrderStatus::Checking === $this->status) {
            $this->paymentRequest = new PaymentRequest($url, $deadline);
            $this->status = OrderStatus::ToPay;
        }
    }

    public function confirm(): void
    {
        if (OrderStatus::Refused === $this->status) {
            throw new ContradictoryAnswer('Le paiement d\'une commande refusée est annoncé.');
        }
        // Déjà confirmée, voire annulée depuis : un doublon ne change rien.
        if (OrderStatus::Checking !== $this->status && OrderStatus::ToPay !== $this->status) {
            return;
        }

        $this->status = OrderStatus::Confirmed;
        $this->paymentRequest = null;
        $this->events[] = new OrderWasConfirmed($this->id, $this->total->cents);
    }

    /**
     * Le stock répond avant que la banque soit interrogée : ce refus ne peut pas suivre une demande de paiement.
     *
     * @param list<Shortage> $shortages
     */
    public function refuseForStock(array $shortages): void
    {
        if ([] === $shortages) {
            throw new CorruptedOrder('Un refus du stock dit ce qui manque.');
        }
        $shortages = $this->shortagesOfLines($shortages);
        if (OrderStatus::Refused === $this->status) {
            return;
        }
        if (OrderStatus::Checking !== $this->status) {
            throw new ContradictoryAnswer('Le stock refuse une commande qu\'il avait acceptée.');
        }

        $this->refuse(RefusalReason::Stock);
        $this->shortages = $shortages;
    }

    public function refuseForPayment(RefusalReason $reason): void
    {
        if (RefusalReason::Stock === $reason) {
            throw new \InvalidArgumentException('Le stock n\'est pas une raison du paiement.');
        }
        if (OrderStatus::Refused === $this->status) {
            return;
        }
        if (OrderStatus::Checking !== $this->status && OrderStatus::ToPay !== $this->status) {
            throw new ContradictoryAnswer('L\'échec du paiement d\'une commande payée est annoncé.');
        }

        $this->refuse($reason);
    }

    public function cancel(\DateTimeImmutable $now): void
    {
        // Un double clic sur « Annuler » : une seule annulation, donc un seul remboursement.
        if (OrderStatus::Cancelled === $this->status) {
            return;
        }
        if (OrderStatus::Confirmed !== $this->status) {
            throw new NotCancellable();
        }
        if (!$this->canBeCancelled($now)) {
            throw new CancellationTooLate();
        }

        $this->status = OrderStatus::Cancelled;
        $this->events[] = new OrderWasCancelled($this->id);
    }

    public function recordRefund(int $cents, \DateTimeImmutable $at): void
    {
        if ($cents !== $this->total->cents) {
            throw new ContradictoryAnswer('Un remboursement d\'une autre somme que le total est annoncé.');
        }
        $this->refund ??= new Refund($cents, $at);
    }

    public function canBeCancelled(\DateTimeImmutable $now): bool
    {
        // En UTC, 24 heures durent toujours 24 heures, même la nuit d'un changement d'heure.
        $deadline = $this->placedAt->setTimezone(new \DateTimeZone('UTC'))->add(new \DateInterval(self::CANCELLATION_DELAY));

        return OrderStatus::Confirmed === $this->status && $now <= $deadline;
    }

    public function total(): Money
    {
        return $this->total;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function paymentRequest(): ?PaymentRequest
    {
        return $this->paymentRequest;
    }

    public function reason(): ?RefusalReason
    {
        return $this->reason;
    }

    /**
     * @return list<Shortage>
     */
    public function shortages(): array
    {
        return $this->shortages;
    }

    public function refund(): ?Refund
    {
        return $this->refund;
    }

    /**
     * Rend les événements enregistrés, une seule fois.
     *
     * @return list<object>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    private function refuse(RefusalReason $reason): void
    {
        $this->status = OrderStatus::Refused;
        $this->reason = $reason;
        $this->paymentRequest = null;
        $this->events[] = new OrderWasRefused($this->id, $reason);
    }

    /**
     * Une ligne par produit demandé, dans l'ordre de la boutique.
     *
     * @param array<array-key, mixed> $quantities
     *
     * @return list<OrderLine>
     */
    private static function linesFor(array $quantities): array
    {
        $lines = [];
        foreach (Shop::products() as $product) {
            if (!\array_key_exists($product->ref, $quantities)) {
                continue;
            }
            $quantity = $quantities[$product->ref];
            unset($quantities[$product->ref]);
            // Un vrai entier : « 2 » ou 1.5 ne sont pas une quantité.
            if (!\in_array($quantity, range(0, OrderLine::MAX_QUANTITY), true)) {
                throw new InvalidQuantity();
            }
            if (0 !== $quantity) {
                $lines[] = new OrderLine($product->ref, $product->name, Money::ofCents($product->priceCents), $quantity);
            }
        }
        if ([] !== $quantities) {
            throw new UnknownProduct();
        }

        return $lines;
    }

    /**
     * Un manque désigne un produit commandé, avec la quantité commandée, et une seule fois.
     *
     * @param list<Shortage> $shortages
     *
     * @return list<Shortage>
     */
    private function shortagesOfLines(array $shortages): array
    {
        $ordered = array_column($this->lines, 'quantity', 'ref');
        $checked = [];
        foreach ($shortages as $shortage) {
            if (($ordered[$shortage->ref] ?? null) !== $shortage->wanted) {
                throw new CorruptedOrder('Un manque ne correspond pas à la commande.');
            }
            unset($ordered[$shortage->ref]);
            $checked[] = $shortage;
        }

        return $checked;
    }
}

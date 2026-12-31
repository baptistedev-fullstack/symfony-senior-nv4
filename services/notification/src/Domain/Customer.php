<?php

namespace App\Domain;

/**
 * Le client d'une commande, et ce qu'il reste à lui annoncer.
 *
 * Les messages arrivent dans n'importe quel ordre : un fait attend que l'adresse soit connue. Ils peuvent arriver deux
 * fois : un fait n'est envoyé qu'une fois. Après l'oubli, les faits restent, et plus rien ne part.
 */
final class Customer
{
    /** La limite d'une adresse email, que la page de Commande impose aussi. */
    private const EMAIL_LENGTH = 254;

    /** La forme que Commande donne à ses références. */
    private const REFERENCE = '/^C-[0-9A-Z]{16}$/D';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * @param array<string, Fact> $facts par genre
     * @param list<FactKind>      $sent
     */
    private function __construct(
        public readonly string $orderId,
        private ?string $email,
        private ?string $reference,
        private bool $forgotten,
        private array $facts,
        private array $sent,
    ) {
        // Il entre aussi dans le Message-ID des emails.
        if (1 !== preg_match(self::UUID, $orderId)) {
            throw new \InvalidArgumentException('Une commande est désignée par un UUID.');
        }
    }

    public static function start(string $orderId): self
    {
        return new self($orderId, null, null, false, [], []);
    }

    /**
     * Relit un client enregistré : ses invariants sont revérifiés.
     *
     * @param list<Fact>     $facts
     * @param list<FactKind> $sent
     */
    public static function restore(string $orderId, ?string $email, ?string $reference, bool $forgotten, array $facts, array $sent): self
    {
        $byKind = [];
        foreach ($facts as $fact) {
            if (isset($byKind[$fact->kind->value])) {
                throw new CorruptedCustomer('Un fait n\'est noté qu\'une fois.');
            }
            $byKind[$fact->kind->value] = $fact;
        }
        if ((null === $email) !== (null === $reference)) {
            throw new CorruptedCustomer('L\'email et la référence arrivent et partent ensemble.');
        }
        if (null !== $email && null !== $reference && ($forgotten || !self::isEmail($email) || 1 !== preg_match(self::REFERENCE, $reference))) {
            throw new CorruptedCustomer('Une adresse gardée est lisible, et d\'un client qui n\'est pas oublié.');
        }
        foreach ($sent as $kind) {
            if (!isset($byKind[$kind->value]) || (null === $email && !$forgotten)) {
                throw new CorruptedCustomer('Seul un fait connu, à une adresse connue, a été envoyé.');
            }
        }

        return new self($orderId, $email, $reference, $forgotten, $byKind, $sent);
    }

    public function learnContact(string $email, string $reference): void
    {
        if (!self::isEmail($email)) {
            throw new InvalidContact('L\'adresse email reçue n\'est pas utilisable.');
        }
        if (1 !== preg_match(self::REFERENCE, $reference)) {
            throw new InvalidContact('La référence reçue n\'a pas la bonne forme.');
        }
        // Oublié, le client ne revient pas, même si son message est rejoué.
        if ($this->forgotten) {
            return;
        }
        if (null !== $this->email && ($email !== $this->email || $reference !== $this->reference)) {
            throw new ContradictoryMessage('Commande annonce un autre contact pour la même commande.');
        }
        $this->email = $email;
        $this->reference = $reference;
    }

    public function learnFact(Fact $fact): void
    {
        $known = $this->facts[$fact->kind->value] ?? null;
        if (null !== $known && $known != $fact) {
            throw new ContradictoryMessage(\sprintf('Le fait « %s » est annoncé deux fois, différemment.', $fact->kind->value));
        }
        $this->facts[$fact->kind->value] = $fact;
    }

    /**
     * @return list<Fact> ce qu'il faut envoyer maintenant ; rien tant que l'adresse est inconnue
     */
    public function toSend(): array
    {
        if (null === $this->email) {
            return [];
        }

        return array_values(array_filter($this->facts(), fn (Fact $fact): bool => !\in_array($fact->kind, $this->sent, true)));
    }

    public function sent(Fact $fact): void
    {
        if (!\in_array($fact, $this->toSend(), false)) {
            throw new \LogicException('Ce fait n\'était pas à envoyer.');
        }
        $this->sent[] = $fact->kind;
    }

    /** L'adresse et la référence disparaissent ; les faits restent. */
    public function forget(): void
    {
        $this->email = null;
        $this->reference = null;
        $this->forgotten = true;
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function reference(): ?string
    {
        return $this->reference;
    }

    public function isForgotten(): bool
    {
        return $this->forgotten;
    }

    /**
     * @return list<Fact> dans l'ordre de l'histoire
     */
    public function facts(): array
    {
        $facts = [];
        foreach (FactKind::cases() as $kind) {
            if (isset($this->facts[$kind->value])) {
                $facts[] = $this->facts[$kind->value];
            }
        }

        return $facts;
    }

    /** @return list<FactKind> */
    public function sentKinds(): array
    {
        return $this->sent;
    }

    /**
     * Une seule adresse, telle qu'on la tape : ni nom, ni guillemets, ni retour à la ligne qui ajouterait un en-tête.
     */
    private static function isEmail(string $email): bool
    {
        return \strlen($email) <= self::EMAIL_LENGTH
            && !str_contains($email, '"')
            && false !== filter_var($email, \FILTER_VALIDATE_EMAIL);
    }
}

<?php

namespace App\Tests\Domain;

use App\Domain\ContradictoryMessage;
use App\Domain\CorruptedCustomer;
use App\Domain\Customer;
use App\Domain\Fact;
use App\Domain\FactKind;
use App\Domain\InvalidContact;
use App\Domain\RefusalReason;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CustomerTest extends TestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const EMAIL = 'camille@exemple.fr';
    private const REFERENCE = 'C-23456789ABCDEFGH';

    public function testFactsWaitForTheAddress(): void
    {
        $customer = Customer::start(self::ORDER);
        $customer->learnFact(Fact::confirmed(7600));
        self::assertSame([], $customer->toSend());

        $customer->learnContact(self::EMAIL, self::REFERENCE);

        self::assertEquals([Fact::confirmed(7600)], $customer->toSend());
        self::assertSame([self::EMAIL, self::REFERENCE], [$customer->email(), $customer->reference()]);
    }

    public function testEachFactIsSentOnce(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::confirmed(7600));
        $customer->sent(Fact::confirmed(7600));

        // Le même événement, republié sous un autre identifiant.
        $customer->learnFact(Fact::confirmed(7600));
        $customer->learnContact(self::EMAIL, self::REFERENCE);

        self::assertSame([], $customer->toSend());
        self::assertSame([FactKind::Confirmed], $customer->sentKinds());
    }

    /** Ce qui reste à envoyer est une liste : le premier élément est toujours le prochain. */
    public function testWhatIsLeftToSendIsAList(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::confirmed(7600));
        $customer->learnFact(Fact::cancelled());

        $customer->sent(Fact::confirmed(7600));

        self::assertSame([0], array_keys($customer->toSend()));
    }

    /** Dans l'ordre de l'histoire d'une commande, quel que soit l'ordre d'arrivée. */
    public function testFactsAreSentInTheOrderOfTheStory(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::refunded(7600));
        $customer->learnFact(Fact::cancelled());
        $customer->learnFact(Fact::confirmed(7600));

        self::assertEquals([Fact::confirmed(7600), Fact::cancelled(), Fact::refunded(7600)], $customer->toSend());
    }

    #[TestWith([RefusalReason::Stock])]
    #[TestWith([RefusalReason::Declined])]
    #[TestWith([RefusalReason::Expired])]
    #[TestWith([RefusalReason::Unreachable])]
    public function testARefusalGivesItsReason(RefusalReason $reason): void
    {
        $customer = self::known();

        $customer->learnFact(Fact::refused($reason));

        [$fact] = $customer->toSend();
        self::assertSame([FactKind::Refused, $reason, null], [$fact->kind, $fact->reason, $fact->cents]);
    }

    public function testForgettingErasesTheAddressAndKeepsTheFacts(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::confirmed(7600));
        $customer->sent(Fact::confirmed(7600));
        $customer->learnFact(Fact::cancelled());

        $customer->forget();

        self::assertSame([null, null, true], [$customer->email(), $customer->reference(), $customer->isForgotten()]);
        self::assertEquals([Fact::confirmed(7600), Fact::cancelled()], $customer->facts());
        self::assertSame([FactKind::Confirmed], $customer->sentKinds());
        self::assertSame([], $customer->toSend());
    }

    /** Un événement tardif est noté, sans email ; un « order.contact » rejoué ne ramène pas l'adresse. */
    public function testNothingComesBackAfterForgetting(): void
    {
        $customer = self::known();
        $customer->forget();

        $customer->learnContact(self::EMAIL, self::REFERENCE);
        $customer->learnFact(Fact::refunded(7600));
        $customer->forget();

        self::assertSame([null, null], [$customer->email(), $customer->reference()]);
        self::assertEquals([Fact::refunded(7600)], $customer->facts());
        self::assertSame([], $customer->toSend());
    }

    public function testForgettingBeforeTheAddressRefusesItLater(): void
    {
        $customer = Customer::start(self::ORDER);
        $customer->forget();

        $customer->learnContact(self::EMAIL, self::REFERENCE);

        self::assertNull($customer->email());
    }

    /** L'adresse vient d'un message : rien de ce qui ajouterait un en-tête ou un destinataire n'est accepté. */
    #[TestWith([''])]
    #[TestWith(['camille'])]
    #[TestWith(["camille@exemple.fr\r\nBcc: autre@exemple.fr"])]
    #[TestWith(["camille@exemple.fr\n"])]
    #[TestWith(["camille@exemple.fr\0"])]
    #[TestWith(['camille@exemple.fr,autre@exemple.fr'])]
    #[TestWith(['camille@exemple.fr autre@exemple.fr'])]
    #[TestWith(['Camille <camille@exemple.fr>'])]
    #[TestWith(['"camille autre"@exemple.fr'])]
    #[TestWith(['"camille"@exemple.fr'])]
    public function testAnUnsafeAddressIsRefused(string $email): void
    {
        $this->refusesTheContact($email, self::REFERENCE);
    }

    /** La référence finit dans l'adresse d'un lien. */
    #[TestWith([''])]
    #[TestWith(['C-23456789ABCDEFG'])]
    #[TestWith(['C-23456789ABCDEFGHJ'])]
    #[TestWith(['C-23456789ABCDEFG/'])]
    #[TestWith(["C-23456789ABCDEFGH\n"])]
    #[TestWith(['X-23456789ABCDEFGH'])]
    public function testAnUnsafeReferenceIsRefused(string $reference): void
    {
        $this->refusesTheContact(self::EMAIL, $reference);
    }

    public function testALongAddressIsRefused(): void
    {
        // 64 octets avant l'arobase, puis des morceaux de domaine de 63 au plus.
        $address = static fn (int $last): string => str_repeat('a', 64).'@'.str_repeat('a', 62).'.'.str_repeat('a', 62).'.'.str_repeat('a', $last).'.fr';
        self::assertSame(254, \strlen($address(60)));
        $customer = Customer::start(self::ORDER);
        $customer->learnContact($address(60), self::REFERENCE);
        self::assertSame($address(60), $customer->email());

        $this->refusesTheContact($address(61), self::REFERENCE);
    }

    #[TestWith([''])]
    #[TestWith(['42'])]
    #[TestWith(["0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15\n"])]
    #[TestWith(['0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15>x'])]
    public function testAnOrderIsAUuid(string $orderId): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Customer::start($orderId);
    }

    public function testASecondAddressIsAnAnomaly(): void
    {
        $customer = self::known();
        $before = clone $customer;

        try {
            $customer->learnContact('autre@exemple.fr', self::REFERENCE);
            self::fail('Seconde adresse acceptée.');
        } catch (ContradictoryMessage $refusal) {
            self::assertStringNotContainsString('@', $refusal->getMessage());
        }
        self::assertEquals($before, $customer);
    }

    public function testASecondAmountIsAnAnomaly(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::refunded(7600));
        $before = clone $customer;

        try {
            $customer->learnFact(Fact::refunded(800));
            self::fail('Second montant accepté.');
        } catch (ContradictoryMessage) {
        }
        self::assertEquals($before, $customer);
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testAnAmountIsPositive(int $cents): void
    {
        foreach ([static fn () => Fact::confirmed($cents), static fn () => Fact::refunded($cents)] as $make) {
            try {
                $make();
                self::fail('Montant accepté.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(1, Fact::refunded(1)->cents);
    }

    public function testOnlyWhatIsDueCanBeMarkedSent(): void
    {
        $customer = Customer::start(self::ORDER);
        $customer->learnFact(Fact::cancelled());

        $this->expectException(\LogicException::class);

        $customer->sent(Fact::cancelled());
    }

    public function testWhatIsRestoredIsTheSame(): void
    {
        $customer = self::known();
        $customer->learnFact(Fact::confirmed(7600));
        $customer->sent(Fact::confirmed(7600));

        self::assertEquals($customer, Customer::restore(self::ORDER, self::EMAIL, self::REFERENCE, false, [Fact::confirmed(7600)], [FactKind::Confirmed]));
    }

    /**
     * @param list<Fact>     $facts
     * @param list<FactKind> $sent
     */
    #[TestWith([self::EMAIL, null, false, [], []], 'email sans référence')]
    #[TestWith([null, self::REFERENCE, false, [], []], 'référence sans email')]
    #[TestWith(['pas une adresse', self::REFERENCE, false, [], []], 'adresse illisible')]
    #[TestWith([self::EMAIL, self::REFERENCE, true, [], []], 'oublié, avec son adresse')]
    #[TestWith([self::EMAIL, self::REFERENCE, false, [], [FactKind::Cancelled]], 'envoyé sans le fait')]
    public function testACorruptedRowIsNotRestored(?string $email, ?string $reference, bool $forgotten, array $facts, array $sent): void
    {
        $this->expectException(CorruptedCustomer::class);

        Customer::restore(self::ORDER, $email, $reference, $forgotten, $facts, $sent);
    }

    public function testTheSameFactIsNotRestoredTwice(): void
    {
        $this->expectException(CorruptedCustomer::class);

        Customer::restore(self::ORDER, null, null, false, [Fact::cancelled(), Fact::cancelled()], []);
    }

    /** Envoyé sans adresse ni oubli : impossible. */
    public function testNothingWasSentWithoutAnAddress(): void
    {
        $this->expectException(CorruptedCustomer::class);

        Customer::restore(self::ORDER, null, null, false, [Fact::cancelled()], [FactKind::Cancelled]);
    }

    private function refusesTheContact(string $email, string $reference): void
    {
        $customer = Customer::start(self::ORDER);
        try {
            $customer->learnContact($email, $reference);
            self::fail('Contact accepté.');
        } catch (InvalidContact $refusal) {
            // Le message de l'erreur va au journal et dans « failed » : il ne recopie rien.
            self::assertStringNotContainsString('exemple', $refusal->getMessage());
        }
        self::assertEquals(Customer::start(self::ORDER), $customer);
    }

    private static function known(): Customer
    {
        $customer = Customer::start(self::ORDER);
        $customer->learnContact(self::EMAIL, self::REFERENCE);

        return $customer;
    }
}

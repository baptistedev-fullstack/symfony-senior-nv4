<?php

namespace App\Tests\Domain;

use App\Domain\Customer;
use App\Domain\Fact;
use App\Domain\RefusalReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les messages d'une commande arrivent dans n'importe quel ordre, et peuvent arriver deux fois : à la fin, chaque fait
 * a été envoyé une fois, et une seule.
 */
final class EveryArrivalOrderTest extends TestCase
{
    /**
     * Les histoires possibles d'une commande : ses messages, « null » pour l'adresse.
     *
     * @return iterable<string, array{list<?Fact>}>
     */
    public static function stories(): iterable
    {
        yield 'confirmée' => [[null, Fact::confirmed(7600)]];
        yield 'refusée faute de stock' => [[null, Fact::refused(RefusalReason::Stock)]];
        yield 'refusée, puis payée en retard et remboursée' => [[null, Fact::refused(RefusalReason::Expired), Fact::refunded(7600)]];
        yield 'annulée puis remboursée' => [[null, Fact::confirmed(7600), Fact::cancelled(), Fact::refunded(7600)]];
    }

    /**
     * @param list<?Fact> $messages
     */
    #[DataProvider('stories')]
    public function testEveryOrderSendsEachFactOnce(array $messages): void
    {
        $permutations = self::permutations($messages);
        self::assertCount((int) array_product(range(1, \count($messages))), $permutations);

        foreach ($permutations as $arrivals) {
            $customer = Customer::start('0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15');
            $sent = [];
            // Chaque message deux fois.
            foreach ($arrivals as $message) {
                foreach ([1, 2] as $time) {
                    null === $message ? $customer->learnContact('camille@exemple.fr', 'C-23456789ABCDEFGH') : $customer->learnFact($message);
                    foreach ($customer->toSend() as $fact) {
                        $customer->sent($fact);
                        $sent[] = $fact->kind->value;
                    }
                }
            }

            $expected = array_map(static fn (Fact $fact): string => $fact->kind->value, array_values(array_filter($messages)));
            self::assertEqualsCanonicalizing($expected, $sent);
            self::assertCount(\count($expected), $customer->sentKinds());
        }
    }

    /**
     * @param list<?Fact> $messages
     *
     * @return list<list<?Fact>>
     */
    private static function permutations(array $messages): array
    {
        if (\count($messages) < 2) {
            return [$messages];
        }
        $all = [];
        foreach ($messages as $i => $first) {
            $rest = $messages;
            array_splice($rest, $i, 1);
            foreach (self::permutations($rest) as $next) {
                $all[] = [$first, ...$next];
            }
        }

        return $all;
    }
}

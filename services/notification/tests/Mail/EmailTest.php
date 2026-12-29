<?php

namespace App\Tests\Mail;

use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mime\Email;

/**
 * Ce que le client lit. Les raisons et les montants sont ceux de la page de Commande.
 */
final class EmailTest extends KernelTestCase
{
    use ReceivesEvents;

    private const LINK = 'http://127.0.0.1:8084/commande/'.Events::REFERENCE;
    private const EUROS = "76,00\u{00A0}€";

    /**
     * @return iterable<string, array{array{string, array<string, mixed>}, string, string, string}>
     */
    public static function emails(): iterable
    {
        $reference = Events::REFERENCE;
        yield 'confirmée' => [Events::confirmed(), 'confirmed', 'Commande confirmée', "Votre commande $reference est confirmée. Total payé : ".self::EUROS.'.'];
        yield 'stock' => [Events::refused('stock'), 'refused', 'Commande refusée', "Votre commande $reference est refusée : stock insuffisant."];
        yield 'paiement refusé' => [Events::refused('declined'), 'refused', 'Commande refusée', "Votre commande $reference est refusée : paiement refusé."];
        yield 'délai dépassé' => [Events::refused('expired'), 'refused', 'Commande refusée', "Votre commande $reference est refusée : délai dépassé."];
        yield 'banque injoignable' => [Events::refused('unreachable'), 'refused', 'Commande refusée', "Votre commande $reference est refusée : banque injoignable."];
        yield 'annulée' => [Events::cancelled(), 'cancelled', 'Commande annulée', "Votre commande $reference est annulée."];
        yield 'remboursée' => [Events::refunded(), 'refunded', self::EUROS.' remboursés', self::EUROS." remboursés pour votre commande $reference."];
    }

    /**
     * @param array{string, array<string, mixed>} $event
     */
    #[DataProvider('emails')]
    public function testWhatTheCustomerReads(array $event, string $kind, string $subject, string $sentence): void
    {
        self::receive(...Events::contact());
        self::assertNull(self::receive(...$event));

        [$email] = self::mail()->sent;
        self::assertSame($subject, $email->getSubject());
        self::assertSame([Events::EMAIL], array_map(static fn ($address): string => $address->getAddress(), $email->getTo()));
        self::assertSame('boutique@exemple.fr', $email->getFrom()[0]->getAddress());
        self::assertSame([[], []], [$email->getCc(), $email->getBcc()]);
        self::assertSame('<'.Events::ORDER.".$kind@senior-nv4.exemple.fr>", $email->getHeaders()->get('Message-ID')?->getBodyAsString());

        $text = (string) $email->getTextBody();
        self::assertStringContainsString($sentence, $text);
        self::assertStringContainsString('Voir la commande : '.self::LINK, $text);

        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString($sentence, html_entity_decode(strip_tags($html)));
        // Sur un petit écran, la référence passe entière à la ligne : elle se recopie.
        self::assertStringContainsString('<span style="white-space: nowrap;">'.Events::REFERENCE.'</span>', $html);
        self::assertStringContainsString('href="'.self::LINK.'"', $html);
        self::assertStringContainsString('<html lang="fr">', $html);
        self::assertStringContainsString('name="viewport"', $html);
    }

    /** Les montants s'écrivent comme sur la page : milliers séparés, sans nombre flottant. */
    #[TestWith([5, "0,05\u{00A0}€ remboursés"])]
    #[TestWith([123_456_789, "1\u{202F}234\u{202F}567,89\u{00A0}€ remboursés"])]
    public function testAnAmountIsWrittenAsOnThePage(int $cents, string $subject): void
    {
        self::receive(...Events::contact());
        self::receive('payment.refunded.v1', ['orderId' => Events::ORDER, 'amountCents' => $cents]);

        self::assertSame([$subject], self::mail()->subjects());
    }

    public function testTheMessageCanBeWritten(): void
    {
        self::receive(...Events::contact());
        self::receive(...Events::confirmed());

        $email = self::mail()->sent[0];
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('Message-ID: <'.Events::ORDER.'.confirmed@senior-nv4.exemple.fr>', $email->toString());
        self::assertSame(1, substr_count($email->toString(), 'Message-ID:'));
    }
}

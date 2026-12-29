<?php

namespace App\Infrastructure\Mail;

use App\Domain\Customer;
use App\Domain\Fact;
use App\Domain\FactKind;
use App\Domain\RefusalReason;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * Écrit et envoie l'email d'un fait, en texte et en HTML. Les raisons et les montants sont ceux de la page de Commande.
 */
final readonly class OrderMailer
{
    /** Le domaine des identifiants d'emails et de l'expéditeur : réservé aux exemples, il n'existe pas. */
    private const DOMAIN = 'exemple.fr';

    private string $shopUrl;

    public function __construct(
        private MailerInterface $mailer,
        private Environment $twig,
        #[Autowire(env: 'SHOP_PUBLIC_URL')] string $shopUrl,
    ) {
        if (!\in_array(parse_url($shopUrl, \PHP_URL_SCHEME), ['http', 'https'], true) || !parse_url($shopUrl, \PHP_URL_HOST)) {
            throw new \InvalidArgumentException('SHOP_PUBLIC_URL doit être une adresse HTTP.');
        }
        $this->shopUrl = rtrim($shopUrl, '/');
    }

    public function send(Customer $customer, Fact $fact): void
    {
        $reference = $customer->reference() ?? throw new \LogicException('Un email part à un client connu.');
        $subject = self::subject($fact);
        $context = [
            'subject' => $subject,
            'sentence' => self::sentence($fact, $reference),
            'reference' => $reference,
            'link' => $this->shopUrl.'/commande/'.$reference,
        ];

        $email = (new Email())
            ->from(new Address('boutique@'.self::DOMAIN, 'Boutique'))
            ->to(new Address((string) $customer->email()))
            ->subject($subject)
            ->text($this->twig->render('emails/fact.txt.twig', $context))
            ->html($this->twig->render('emails/fact.html.twig', $context));
        // Tiré de la commande et du fait : le même email, renvoyé après une panne, se reconnaît.
        $email->getHeaders()->addIdHeader('Message-ID', \sprintf('%s.%s@senior-nv4.%s', $customer->orderId, $fact->kind->value, self::DOMAIN));

        try {
            $this->mailer->send($email);
        } catch (\Throwable $error) {
            throw MailNotSent::because($error);
        }
    }

    private static function subject(Fact $fact): string
    {
        return match ($fact->kind) {
            FactKind::Confirmed => 'Commande confirmée',
            FactKind::Refused => 'Commande refusée',
            FactKind::Cancelled => 'Commande annulée',
            FactKind::Refunded => self::euros((int) $fact->cents).' remboursés',
        };
    }

    private static function sentence(Fact $fact, string $reference): string
    {
        return match ($fact->kind) {
            FactKind::Confirmed => \sprintf('Votre commande %s est confirmée. Total payé : %s.', $reference, self::euros((int) $fact->cents)),
            FactKind::Refused => \sprintf('Votre commande %s est refusée : %s.', $reference, match ($fact->reason) {
                // « order.refused » ne dit pas ce qui manque : la page, elle, le détaille.
                RefusalReason::Stock => 'stock insuffisant',
                RefusalReason::Declined => 'paiement refusé',
                RefusalReason::Expired => 'délai dépassé',
                RefusalReason::Unreachable => 'banque injoignable',
                null => throw new \LogicException('Un refus a une raison.'),
            }),
            FactKind::Cancelled => \sprintf('Votre commande %s est annulée.', $reference),
            FactKind::Refunded => \sprintf('%s remboursés pour votre commande %s.', self::euros((int) $fact->cents), $reference),
        };
    }

    /** Sans nombre flottant, comme sur la page. */
    private static function euros(int $cents): string
    {
        return \sprintf("%s,%02d\u{00A0}€", number_format(intdiv($cents, 100), 0, ',', "\u{202F}"), $cents % 100);
    }
}

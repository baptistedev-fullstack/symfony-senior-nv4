<?php

namespace App;

use Symfony\Component\HttpClient\HttpClient;

/**
 * Le bilan : ce que la boutique dit de chaque commande est-il vrai à la banque, au stock et dans les emails ?
 *
 * Il lit les bases, la banque, RabbitMQ et Mailpit, et ne change rien. Il nomme une commande par son identifiant
 * interne, jamais par sa référence ni par l'email du client, qu'il ne lit pas.
 */
final class Report
{
    /** Les articles de « app:stock:install », avant toute commande. */
    private const START = ['THEIERE' => 20, 'TASSE' => 50, 'BOITE' => 10, 'INFUSEUR' => 1];

    /** @var list<string> ce qui est faux, et le restera */
    public array $errors = [];

    /** @var list<string> ce qui n'est pas encore fait. Une fois tout terminé, c'est une faute */
    public array $pending = [];

    /** @var list<string> ce qui mérite d'être su sans être une faute */
    public array $notes = [];

    /** @var array<string, int> le nombre de commandes par état */
    public array $orders = [];

    /** Les emails attendus et partis : la preuve que le contrôle a eu lieu. */
    public int $emails = 0;

    private function __construct()
    {
    }

    /**
     * @param bool $final tout doit être terminé : ce qui est en cours devient faux
     *
     * @throws \RuntimeException si les bases changent sans arrêt : aucun bilan n'est alors possible
     */
    public static function read(Databases $databases, Broker $broker, BankClient $bank, bool $final): self
    {
        $report = new self();
        $report->judge(self::snapshot($databases, $broker, $bank));
        if ($final) {
            $report->errors = [...$report->errors, ...$report->pending];
            $report->pending = [];
        }

        return $report;
    }

    /**
     * Quatre bases séparées ne se lisent pas au même instant. Deux lectures de suite, identiques jusqu'aux compteurs qui
     * ne reculent jamais : rien n'a donc changé entre la fin de la première et le début de la seconde, et tout ce qui
     * est lu était vrai ensemble à ce moment-là.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(Databases $databases, Broker $broker, BankClient $bank): array
    {
        $before = null;
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $state = self::readOnce($databases, $broker, $bank);
            if ($state === $before) {
                return $state;
            }
            $before = $state;
            usleep(200_000);
        }

        throw new \RuntimeException('Les services travaillent encore : aucun bilan possible. Attendez le calme.');
    }

    /** @return array<string, mixed> */
    private static function readOnce(Databases $databases, Broker $broker, BankClient $bank): array
    {
        $state = [
            'activity' => $databases->activity(),
            'orders' => $databases->rows('orders', 'SELECT id, status, reason, lines, total_cents, refunded_cents, EXTRACT(EPOCH FROM placed_at) AS placed_at FROM orders ORDER BY id'),
            'reservations' => $databases->rows('stock', 'SELECT order_id, status, quantities FROM reservation ORDER BY order_id'),
            'products' => $databases->rows('stock', 'SELECT ref, available FROM stock_item ORDER BY ref'),
            'payments' => $databases->rows('payment', 'SELECT order_id, status, reason, refund FROM payment ORDER BY order_id'),
            'customers' => $databases->rows('notification', 'SELECT order_id, forgotten, facts FROM customer ORDER BY order_id'),
            'bank' => $bank->payments(),
            'unrouted' => $broker->ready('essais', 'unrouted'),
        ];
        foreach (Databases::SERVICES as $service) {
            $state['waiting'][$service] = $databases->waiting($service);
            $state['failed'][$service] = $databases->count($service, "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'");
        }

        $mailpit = HttpClient::create(['timeout' => 30]);
        $state['mails'] = array_count_values(array_column($mailpit->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100000')->toArray()['messages'], 'MessageID'));
        ksort($state['mails']);
        $info = $mailpit->request('GET', 'http://mailpit:8025/api/v1/info')->toArray()['RuntimeStats'];
        // Mailpit garde ses emails dans son conteneur : un nouveau conteneur, ou un ménage, les perd.
        $state['mails kept since'] = 0 === $info['MessagesDeleted'] ? (int) round((time() - $info['Uptime']) / 10) * 10 : \PHP_INT_MAX;

        return $state;
    }

    /** @param array<string, mixed> $state */
    private function judge(array $state): void
    {
        $orders = array_column($state['orders'], null, 'id');
        $reservations = array_column($state['reservations'], null, 'order_id');
        $payments = array_column($state['payments'], null, 'order_id');
        $customers = array_column($state['customers'], null, 'order_id');
        $bank = [];
        foreach ($state['bank'] as $payment) {
            if (isset($bank[$payment['reference']])) {
                $this->errors[] = "Commande {$payment['reference']} : deux paiements à la banque.";
            }
            $bank[$payment['reference']] = $payment;
        }
        foreach (['une réservation' => $reservations, 'un paiement' => $payments, 'une demande à la banque' => $bank, 'un client' => $customers] as $what => $known) {
            foreach (array_diff_key($known, $orders) as $id => $row) {
                $this->errors[] = "Commande $id : $what, mais la boutique ne la connaît pas.";
            }
        }

        foreach ($orders as $id => $order) {
            $this->orders[$order['status']] = ($this->orders[$order['status']] ?? 0) + 1;
            $this->judgeMoney($id, $order, $bank[$id] ?? null, $payments[$id] ?? null);
            $this->judgeArticles($id, $order, $reservations[$id] ?? null);
            $this->judgeEmails($id, $order, $customers[$id] ?? null, $state);
        }
        $this->judgeStock($state['products'], $state['reservations']);
        $this->judgeQueues($state);
    }

    /**
     * @param array<string, mixed>  $order
     * @param ?array<string, mixed> $bank
     * @param ?array<string, mixed> $payment
     */
    private function judgeMoney(string $id, array $order, ?array $bank, ?array $payment): void
    {
        $paid = $bank['paidCents'] ?? 0;
        $refunded = $bank['refundedCents'] ?? 0;
        if (0 !== $paid && $paid !== $order['total_cents']) {
            $this->errors[] = "Commande $id : la banque a encaissé $paid centimes, et non {$order['total_cents']}.";
        }

        switch ($order['status']) {
            case 'confirmed':
                if (0 === $paid) {
                    $this->errors[] = "Commande $id : confirmée, mais la banque n'a rien encaissé.";
                }
                if (0 !== $refunded || 'none' !== ($payment['refund'] ?? 'none')) {
                    $this->errors[] = "Commande $id : confirmée, mais remboursée.";
                }

                return;
            case 'refused':
                if ('stock' === $order['reason']) {
                    if (null !== $bank) {
                        $this->errors[] = "Commande $id : refusée faute de stock, mais demandée à la banque.";
                    }

                    return;
                }
                break;
            case 'cancelled':
                if (0 === $paid) {
                    $this->errors[] = "Commande $id : annulée après paiement, mais la banque n'a rien encaissé.";
                }
                break;
            default:
                $this->pending[] = "Commande $id : encore « {$order['status']} ».";

                return;
        }

        // Refusée ou annulée : l'argent reçu est rendu, et la boutique le sait.
        if ($refunded !== $paid) {
            $this->pending[] = "Commande $id : $paid centimes encaissés, $refunded rendus.";
        } elseif (($order['refunded_cents'] ?? 0) !== $refunded) {
            $this->pending[] = "Commande $id : l'argent est rendu, mais la boutique ne le dit pas.";
        }
    }

    /**
     * @param array<string, mixed>  $order
     * @param ?array<string, mixed> $reservation
     */
    private function judgeArticles(string $id, array $order, ?array $reservation): void
    {
        $status = $reservation['status'] ?? 'absente';
        if (null !== $reservation) {
            $ordered = array_column(json_decode($order['lines'], true, flags: \JSON_THROW_ON_ERROR), 'quantity', 'ref');
            if ($ordered != json_decode($reservation['quantities'], true, flags: \JSON_THROW_ON_ERROR)) {
                $this->errors[] = "Commande $id : d'autres articles que les siens sont réservés.";
            }
        }

        $expected = match (true) {
            'confirmed' === $order['status'] => 'accepted',
            'refused' === $order['status'] && 'stock' === $order['reason'] => 'refused',
            'refused' === $order['status'], 'cancelled' === $order['status'] => 'released',
            default => null,
        };
        if (null === $expected || $expected === $status) {
            return;
        }
        if ('released' === $expected && 'accepted' === $status) {
            $this->pending[] = "Commande $id : {$order['status']}, mais ses articles ne sont pas rendus.";

            return;
        }
        $this->errors[] = "Commande $id : {$order['status']}, mais sa réservation est « $status » et non « $expected ».";
    }

    /**
     * Un email en double est permis : Notification peut mourir entre l'envoi et son enregistrement.
     *
     * @param array<string, mixed>  $order
     * @param ?array<string, mixed> $customer
     * @param array<string, mixed>  $state
     */
    private function judgeEmails(string $id, array $order, ?array $customer, array $state): void
    {
        $expected = match ($order['status']) {
            'confirmed' => ['confirmed'],
            'refused' => ['refused'],
            'cancelled' => ['confirmed', 'cancelled'],
            default => [],
        };
        if (null !== $order['refunded_cents']) {
            $expected[] = 'refunded';
        }
        if ([] === $expected || true === ($customer['forgotten'] ?? false)) {
            return;
        }

        $facts = json_decode($customer['facts'] ?? '{}', true, flags: \JSON_THROW_ON_ERROR);
        foreach ($expected as $fact) {
            if (true !== ($facts[$fact]['sent'] ?? false)) {
                $this->pending[] = "Commande $id : l'email « $fact » n'est pas parti.";

                continue;
            }
            ++$this->emails;
            $received = $state['mails']["$id.$fact@senior-nv4.exemple.fr"] ?? 0;
            if ($received > 1) {
                $this->notes[] = "Commande $id : l'email « $fact » est arrivé $received fois.";
            } elseif (0 === $received && $order['placed_at'] > $state['mails kept since'] + 10) {
                $this->errors[] = "Commande $id : l'email « $fact » est dit parti, mais Mailpit ne l'a pas.";
            } elseif (0 === $received) {
                $this->notes[] = "Commande $id : l'email « $fact » est parti avant que Mailpit redémarre, qui ne l'a plus.";
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $products
     * @param list<array<string, mixed>> $reservations
     */
    private function judgeStock(array $products, array $reservations): void
    {
        $reserved = [];
        foreach ($reservations as $reservation) {
            if ('accepted' === $reservation['status']) {
                foreach (json_decode($reservation['quantities'], true, flags: \JSON_THROW_ON_ERROR) as $ref => $quantity) {
                    $reserved[$ref] = ($reserved[$ref] ?? 0) + $quantity;
                }
            }
        }
        $available = array_column($products, 'available', 'ref');
        foreach (self::START + $available + $reserved as $ref => $unused) {
            $start = self::START[$ref] ?? 0;
            $free = $available[$ref] ?? 0;
            $held = $reserved[$ref] ?? 0;
            if ($free + $held !== $start) {
                $this->errors[] = "Produit $ref : $free disponibles et $held réservés, pour $start au départ.";
            }
        }
    }

    /** @param array<string, mixed> $state */
    private function judgeQueues(array $state): void
    {
        foreach (Databases::SERVICES as $service) {
            foreach ($state['waiting'][$service] as $queue => $messages) {
                $this->pending[] = "Service $service : $messages messages attendent dans « $queue ».";
            }
            if (0 !== $state['failed'][$service]) {
                $this->errors[] = "Service $service : {$state['failed'][$service]} messages mis de côté dans « failed ».";
            }
        }
        if (0 !== $state['unrouted']) {
            $this->errors[] = "RabbitMQ : {$state['unrouted']} événements que personne n'écoute, dans « unrouted ».";
        }
    }
}

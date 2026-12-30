<?php

namespace App;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Un essai tiré au hasard, pour tests/verifier-hasard.sh : la même graine donne les mêmes commandes, les mêmes choix du
 * client et les mêmes coupures. Seul l'instant exact où une coupure tombe dans un traitement change d'une fois à l'autre.
 */
final class Hazard
{
    public const ORDERS = 60;

    /** Tout ce qui tourne, sauf PostgreSQL : il n'est qu'arrêté, une fois. */
    public const VICTIMS = [
        'rabbitmq', 'orders', 'orders-relay', 'orders-worker', 'stock-relay', 'stock-worker', 'payment', 'payment-relay',
        'payment-worker', 'payment-jobs', 'notification-worker', 'bank', 'bank-worker', 'mailpit',
    ];

    /** Des articles qui suffisent, d'autres non : un seul infuseur, dix boîtes. */
    private const BASKETS = [['TASSE' => 1], ['TASSE' => 2], ['THEIERE' => 1], ['BOITE' => 1], ['BOITE' => 2, 'TASSE' => 1], ['INFUSEUR' => 1]];

    /** « cancel » : payée, puis annulée. « nothing » : le client s'en va, et la date limite passe. */
    private const CHOICES = ['pay', 'pay', 'pay', 'decline', 'late', 'cancel', 'cancel', 'nothing'];

    private const EXTRA_KILLS = 6;

    /** @return list<array{at: float, basket: array<string, int>, choice: value-of<self::CHOICES>}> par heure de départ, en secondes */
    public static function orders(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $orders = [];
        for ($i = 0; $i < self::ORDERS; ++$i) {
            $orders[] = [
                'at' => $random->getInt(0, 75_000) / 1000,
                'basket' => self::BASKETS[$random->getInt(0, \count(self::BASKETS) - 1)],
                'choice' => self::CHOICES[$random->getInt(0, \count(self::CHOICES) - 1)],
            ];
        }
        usort($orders, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $orders;
    }

    /**
     * Chaque conteneur est tué au moins une fois. Mailpit l'est dans le premier tiers : il perd alors ses emails, et le
     * bilan ne pourrait plus contrôler ceux d'avant.
     *
     * @return list<array{gesture: 'kill'|'stop', container: string, wait: float, down: float}> les secondes avant, puis pendant la coupure
     */
    public static function cuts(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed + 1));
        $names = array_values(array_diff(self::VICTIMS, ['mailpit']));
        $killed = $names;
        for ($i = 0; $i < self::EXTRA_KILLS; ++$i) {
            $killed[] = $names[$random->getInt(0, \count($names) - 1)];
        }
        /** @var list<string> $killed */
        $killed = $random->shuffleArray($killed);
        array_splice($killed, $random->getInt(0, 6), 0, ['mailpit']);

        $cuts = [];
        foreach ($killed as $name) {
            $cuts[] = ['gesture' => 'kill', 'container' => $name, 'wait' => $random->getInt(200, 2500) / 1000, 'down' => $random->getInt(0, 3000) / 1000];
        }
        // Un arrêt propre, vers le milieu.
        $stop = ['gesture' => 'stop', 'container' => 'postgres', 'wait' => $random->getInt(200, 2500) / 1000, 'down' => $random->getInt(3000, 10_000) / 1000];
        array_splice($cuts, $random->getInt(7, 14), 0, [$stop]);

        return $cuts;
    }

    /**
     * Joue les commandes pendant les coupures. Un client patient : page en panne, il recommence, avec le même formulaire.
     *
     * @return array<string, int> combien de fois chaque choix a été fait ; « retries », les gestes à refaire
     *
     * @throws \RuntimeException si une commande n'a pas fini de choisir à temps
     */
    public static function play(int $seed, int $seconds): array
    {
        $databases = new Databases();
        $shop = new Shop();
        $start = microtime(true);
        $left = array_map(static fn (array $order): array => $order + ['form' => Shop::formId(), 'reference' => null, 'paid' => false], self::orders($seed));
        $done = ['retries' => 0];
        while ([] !== $left) {
            $now = microtime(true) - $start;
            if ($now > $seconds) {
                throw new \RuntimeException(\count($left)." commandes n'ont pas fini après $seconds s.");
            }
            foreach ($left as $key => $order) {
                if ($order['at'] > $now) {
                    continue;
                }
                try {
                    $result = self::step($order, $shop, $databases);
                } catch (\RuntimeException) {
                    ++$done['retries'];
                    // Une connexion coupée ne revient pas seule.
                    $databases = new Databases();
                    continue;
                }
                $left[$key] = $order;
                if (null !== $result) {
                    $done[$result] = ($done[$result] ?? 0) + 1;
                    unset($left[$key]);
                }
            }
            usleep(100_000);
        }
        ksort($done);

        return $done;
    }

    /**
     * Un geste au plus. Une réponse perdue ne dit pas si le geste a compté : l'état est donc relu avant de recommencer.
     *
     * @param array{at: float, basket: array<string, int>, choice: value-of<self::CHOICES>, form: string, reference: ?string, paid: bool} $order
     *
     * @return ?string le choix fait, ou « too late » si la commande a été refusée avant ; rien tant que ce n'est pas fini
     */
    private static function step(array &$order, Shop $shop, Databases $databases): ?string
    {
        if (null === $order['reference']) {
            $order['reference'] = $shop->order($order['basket'], 'camille.'.bin2hex(random_bytes(6)).'@exemple.fr', $order['form']);

            return null;
        }

        $choice = $order['choice'];
        switch ($shop->status($order['reference'])) {
            case 'to_pay':
                if ('nothing' === $choice) {
                    return $choice;
                }
                if (!$order['paid']) {
                    (new BankClient($databases))->act($databases->orderId($order['reference']), 'cancel' === $choice ? 'pay' : $choice);
                    $order['paid'] = true;
                }

                return 'cancel' === $choice ? null : $choice;
            case 'confirmed':
                if ('cancel' !== $choice) {
                    return $choice;
                }
                $shop->cancel($order['reference']);

                return $choice;
            case 'cancelled':
                return $choice;
            case 'refused':
                return 'too late';
            default:
                return null;
        }
    }
}

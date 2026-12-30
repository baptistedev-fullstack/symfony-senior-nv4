<?php

namespace App;

/**
 * L'ensemble des services, regardé de l'extérieur. Il ne sait ni arrêter ni tuer un service : ce conteneur n'a pas la
 * prise de Docker. Les scripts de tests/, sur l'hôte, s'en chargent.
 */
final class Stack
{
    /**
     * Entre deux étapes, un message est chez un worker : ni prêt dans une file, ni encore écrit dans une base. RabbitMQ ne
     * le compte qu'après cinq à dix secondes : un worker figé plus de six secondes passerait pour calme.
     */
    public const QUIET = 6.0;

    public function __construct(
        private readonly Databases $databases,
        private readonly Broker $broker,
        private readonly BankClient $bank,
    ) {
    }

    /**
     * Attend que tout soit calme : plus rien à envoyer, à traiter, à relancer, ni à attendre de la banque ou du client.
     *
     * Entre deux étapes, tout peut sembler vide un instant. Il faut donc que rien n'attende et que rien n'ait été ni
     * reçu ni écrit pendant six secondes de suite. « failed » ne compte pas : rien n'en sort seul, et le bilan le lit.
     *
     * @throws \RuntimeException avec ce qui reste, une fois les secondes passées
     */
    public function waitUntilSettled(int $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        $quietSince = null;
        $before = null;
        do {
            $activity = $this->databases->activity();
            $left = $this->left();
            $now = microtime(true);
            if ([] !== $left || $activity !== $before) {
                $quietSince = null;
            }
            $quietSince ??= $now;
            $before = $activity;
            if ([] === $left && $now - $quietSince >= self::QUIET) {
                return;
            }
            usleep(250_000);
        } while ($now < $deadline);

        throw new \RuntimeException("Toujours pas calme après $seconds s. Il reste : ".([] === $left ? 'des messages qui passent encore, sans attendre' : implode(' ; ', $left)).'.');
    }

    /**
     * Ce qui est encore en route, pour l'attente du calme comme pour le bilan.
     *
     * @return list<string> en clair ; vide si plus rien n'attend, au retard de RabbitMQ près
     */
    public function left(): array
    {
        $left = [];
        foreach (Databases::SERVICES as $service) {
            foreach ($this->databases->waiting($service) as $queue => $messages) {
                $left[] = "$messages dans « $queue » de $service";
            }
        }
        foreach ($this->broker->waiting() as $queue => $messages) {
            $left[] = "$messages dans la file RabbitMQ « $queue »";
        }

        $statuses = array_count_values(array_column($this->bank->payments(), 'status'));
        if ($late = $statuses['late'] ?? 0) {
            $left[] = "$late paiements que la banque encaissera après leur date limite";
        }
        // La banque envoie un webhook par décision, et Paiement retient chacun.
        $announced = ($statuses['paid'] ?? 0) + ($statuses['declined'] ?? 0) - $this->databases->count('payment', 'SELECT COUNT(*) FROM webhook_event');
        if ($announced > 0) {
            $left[] = "$announced webhooks de la banque que Paiement n'a pas reçus";
        }

        return $left;
    }
}

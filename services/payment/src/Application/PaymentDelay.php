<?php

namespace App\Application;

/**
 * Le temps donné au client pour payer.
 */
final readonly class PaymentDelay
{
    /** Le stock reste réservé pendant ce temps : « PT15H » tapé pour « PT15M » le bloquerait quinze heures. */
    private const MAX = 'PT1H';

    private \DateInterval $delay;

    /**
     * @param string $delay la valeur de PAYMENT_DELAY, en durée ISO 8601 : « PT15M »
     */
    public function __construct(string $delay)
    {
        $error = "PAYMENT_DELAY vaut « $delay » : il faut une durée ISO 8601 d'une seconde à une heure, comme « PT15M ».";
        // PHP lit « PT15M PT1H » comme une heure, sans rien dire.
        if (1 !== preg_match('/^P[\dYMWDTHS]+$/D', $delay)) {
            throw new \InvalidArgumentException($error);
        }
        try {
            $this->delay = new \DateInterval($delay);
        } catch (\DateMalformedIntervalStringException) {
            throw new \InvalidArgumentException($error);
        }
        $start = new \DateTimeImmutable('@0');
        $deadline = $this->deadline($start);
        if ($deadline <= $start || $deadline > $start->add(new \DateInterval(self::MAX))) {
            throw new \InvalidArgumentException($error);
        }
    }

    public function deadline(\DateTimeImmutable $now): \DateTimeImmutable
    {
        // En UTC, un quart d'heure dure toujours un quart d'heure, même la nuit d'un changement d'heure.
        return $now->setTimezone(new \DateTimeZone('UTC'))->add($this->delay);
    }
}

<?php

namespace App\Application;

interface PaymentEvents
{
    /** À appeler dans la transaction qui enregistre le changement. */
    public function publish(object ...$events): void;

    /** Un contrôle de la date limite est venu trop tôt : il en faut un autre. Même transaction que publish(). */
    public function checkDeadlineAgain(string $orderId, \DateTimeImmutable $deadline): void;
}

<?php

namespace App\Application;

use App\Domain\Order;

interface Orders
{
    /**
     * Verrouille ce formulaire jusqu'à la fin de la transaction, même sans commande : un formulaire n'en donne qu'une.
     */
    public function ofForm(string $formId): ?Order;

    public function byReference(string $reference): ?Order;

    /** Verrouille la commande jusqu'à la fin de la transaction, et la rend à jour. */
    public function getForChange(string $id): ?Order;

    public function add(Order $order): void;

    public function save(Order $order): void;
}

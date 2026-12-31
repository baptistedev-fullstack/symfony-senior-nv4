<?php

namespace App\Application;

interface OrderReferences
{
    /** Un UUID v7 : il relie les messages d'une commande, et ne donne aucun pouvoir. */
    public function id(): string;

    /** La référence donnée à la personne : la connaître suffit pour voir et annuler la commande. */
    public function reference(): string;
}

<?php

namespace App\Infrastructure\Web;

use App\Domain\Refusal\CancellationTooLate;
use App\Domain\Refusal\InvalidQuantity;
use App\Domain\Refusal\NotCancellable;
use App\Domain\Refusal\NothingToOrder;
use App\Domain\Refusal\Refusal;
use App\Domain\Refusal\UnknownProduct;

/**
 * Le métier dit quel refus ; les pages disent comment l'expliquer. OrderNotFound n'a pas de phrase : c'est une 404.
 */
final class RefusalMessages
{
    public static function for(Refusal $refusal): string
    {
        return match ($refusal::class) {
            NothingToOrder::class => 'Choisissez au moins un article.',
            InvalidQuantity::class => 'De 1 à 10 exemplaires par article.',
            UnknownProduct::class => 'Un des articles demandés n’est pas en vente.',
            NotCancellable::class => 'Seule une commande confirmée s’annule.',
            CancellationTooLate::class => 'L’annulation n’est possible que pendant 24 heures.',
            // Un refus sans message est un oubli du code : il ne devient pas une phrase rassurante.
            default => throw $refusal,
        };
    }
}

<?php

namespace App\Tests\Support;

/**
 * Les événements d'une commande, tels que les autres services les écrivent.
 */
final class Events
{
    public const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    public const EMAIL = 'camille.secret@exemple.fr';
    public const REFERENCE = 'C-23456789ABCDEFGH';

    /**
     * @return array{string, array<string, mixed>} le type et le corps
     */
    public static function contact(string $email = self::EMAIL, string $orderId = self::ORDER): array
    {
        return ['order.contact.v1', ['orderId' => $orderId, 'reference' => self::REFERENCE, 'email' => $email]];
    }

    /** @return array{string, array<string, mixed>} */
    public static function confirmed(string $orderId = self::ORDER): array
    {
        return ['order.confirmed.v1', ['orderId' => $orderId, 'totalCents' => 7600]];
    }

    /** @return array{string, array<string, mixed>} */
    public static function refused(string $reason, string $orderId = self::ORDER): array
    {
        return ['order.refused.v1', ['orderId' => $orderId, 'reason' => $reason]];
    }

    /** @return array{string, array<string, mixed>} */
    public static function cancelled(string $orderId = self::ORDER): array
    {
        return ['order.cancelled.v1', ['orderId' => $orderId]];
    }

    /** @return array{string, array<string, mixed>} */
    public static function refunded(string $orderId = self::ORDER): array
    {
        return ['payment.refunded.v1', ['orderId' => $orderId, 'amountCents' => 7600]];
    }
}

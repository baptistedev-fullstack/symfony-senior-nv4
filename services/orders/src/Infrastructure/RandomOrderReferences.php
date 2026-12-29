<?php

namespace App\Infrastructure;

use App\Application\OrderReferences;
use Random\Engine\Secure;
use Random\Randomizer;
use Symfony\Component\Uid\Uuid;

/**
 * La référence donne accès à la commande : elle doit être impossible à deviner. L'identifiant, daté, ne sert qu'aux messages.
 */
final readonly class RandomOrderReferences implements OrderReferences
{
    // Sans 0, 1, I, L, O ni U, faciles à confondre quand on recopie.
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const LENGTH = 16;

    /** La forme d'une référence : toute autre adresse est introuvable sans interroger la base. */
    public const PATTERN = 'C-['.self::ALPHABET.']{'.self::LENGTH.'}';

    public function id(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    public function reference(): string
    {
        return 'C-'.(new Randomizer(new Secure()))->getBytesFromString(self::ALPHABET, self::LENGTH);
    }
}

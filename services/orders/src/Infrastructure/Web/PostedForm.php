<?php

namespace App\Infrastructure\Web;

use Symfony\Component\HttpFoundation\Request;

/**
 * Les champs d'un formulaire envoyé, qu'on ne croit pas sur parole.
 */
final class PostedForm
{
    /**
     * Un champ absent ou envoyé en tableau se lit comme un champ vide.
     */
    public static function field(Request $request, string $name): string
    {
        $value = $request->request->all()[$name] ?? null;

        return \is_string($value) ? $value : '';
    }
}

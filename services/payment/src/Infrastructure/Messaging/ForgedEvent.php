<?php

namespace App\Infrastructure\Messaging;

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * Un événement que son auteur n'a pas le droit de publier. C'est la seule erreur sans nouvel essai :
 * une relance reviendrait sous le nom de ce service, et serait crue.
 */
final class ForgedEvent extends \RuntimeException implements UnrecoverableExceptionInterface
{
}

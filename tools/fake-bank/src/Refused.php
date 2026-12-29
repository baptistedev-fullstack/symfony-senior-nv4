<?php

namespace App;

/**
 * Une demande que la banque refuse, avec le code HTTP à répondre.
 */
final class Refused extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

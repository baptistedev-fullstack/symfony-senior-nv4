<?php

namespace App\Application;

/**
 * La banque refuse la demande elle-même. Elle peut l'accepter plus tard, par exemple une fois l'argent encaissé ou un
 * jeton corrigé : la demande est donc répétée aussi.
 */
final class BankRefused extends \RuntimeException
{
}

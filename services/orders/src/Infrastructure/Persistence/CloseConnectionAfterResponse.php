<?php

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * En mode worker de FrankenPHP, chaque fil garderait sa connexion d'une requête à l'autre. Si la base redémarre entre
 * deux, la requête suivante de chaque fil échoue : la connexion coupée ne se découvre qu'en s'en servant. Elle est donc
 * rendue une fois la réponse partie, et la requête suivante en ouvre une neuve.
 */
#[AsEventListener]
final readonly class CloseConnectionAfterResponse
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $this->connection->close();
    }
}

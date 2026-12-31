<?php

namespace App\Infrastructure\Web;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « vivant » : PHP répond. Il ne touche pas la base, sinon chaque panne de la base ferait redémarrer
 * un site sain. « prêt » : la base répond aussi. RabbitMQ n'est pas interrogé : sans lui, on peut toujours commander,
 * l'outbox garde les messages. Publiques, ces adresses ne disent rien d'une panne.
 */
final readonly class HealthController
{
    public function __construct(private Connection $connection)
    {
    }

    #[Route('/sante/vivant', name: 'app_health_alive', methods: ['GET', 'HEAD'])]
    public function alive(): Response
    {
        return $this->answer(Response::HTTP_OK, 'ok');
    }

    #[Route('/sante/pret', name: 'app_health_ready', methods: ['GET', 'HEAD'])]
    public function ready(): Response
    {
        try {
            $this->connection->fetchOne('SELECT 1');
        } catch (\Throwable) {
            // En mode worker, la connexion date d'une requête précédente : une base redémarrée entre-temps
            // la laisse morte. Un seul nouvel essai, sur une connexion neuve.
            $this->connection->close();
            try {
                $this->connection->fetchOne('SELECT 1');
            } catch (\Throwable) {
                return $this->answer(Response::HTTP_SERVICE_UNAVAILABLE, '');
            }
        }

        return $this->answer(Response::HTTP_OK, 'ok');
    }

    private function answer(int $status, string $body): Response
    {
        return new Response($body, $status, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}

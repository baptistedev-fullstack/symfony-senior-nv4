<?php

namespace App\Infrastructure\Tracing;

use App\Infrastructure\Logging\CorrelationId;
use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\RandomIdGenerator;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * La trace d'une commande porte l'identifiant de la commande, sans ses tirets. Le webhook de la banque et l'annulation
 * sont de nouvelles requêtes, qui ne connaissent pas la trace : ils la retrouvent ainsi, sans rien enregistrer.
 */
#[Exclude]
final class OrderTraceIds implements IdGeneratorInterface
{
    /** L'identifiant de corrélation du message qui commence une étape sans origine. */
    public string $next = '';

    private RandomIdGenerator $random;

    public function __construct()
    {
        $this->random = new RandomIdGenerator();
    }

    public function generateTraceId(): string
    {
        $id = str_replace('-', '', (string) CorrelationId::known($this->next));

        // Une trace ne peut pas s'appeler zéro.
        return '' === trim($id, '0') ? $this->random->generateTraceId() : $id;
    }

    public function generateSpanId(): string
    {
        return $this->random->generateSpanId();
    }
}

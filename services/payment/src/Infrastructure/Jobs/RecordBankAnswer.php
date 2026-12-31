<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Travail interne : reporter ce qu'un webhook annonce. Il en garde tout le contenu : s'il est illisible ou contredit ce
 * qu'on sait, la personne qui l'examinera dans « failed » verra ce que la banque a dit. Le JSON est relu puis réécrit :
 * ce ne sont pas ses octets, et un nombre démesuré y devient 0.
 */
#[AsMessage(serializedTypeName: 'job.record_bank_answer.v1')]
final readonly class RecordBankAnswer
{
    public const PAID = 'payment.paid';
    public const DECLINED = 'payment.declined';

    /**
     * @param string $type    PAID ou DECLINED
     * @param string $payload le corps du webhook, en JSON
     */
    public function __construct(
        public string $type,
        public string $payload,
    ) {
    }
}

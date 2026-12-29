<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Travail interne : reporter ce qu'un webhook annonce. Il en garde le corps entier : si celui-ci est illisible ou
 * contredit ce qu'on sait, la personne qui l'examinera dans « failed » verra tout ce que la banque a dit.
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

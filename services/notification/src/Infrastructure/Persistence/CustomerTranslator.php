<?php

namespace App\Infrastructure\Persistence;

use App\Domain\CorruptedCustomer;
use App\Domain\Customer;
use App\Domain\Fact;
use App\Domain\FactKind;
use App\Domain\RefusalReason;

/**
 * De la ligne à l'objet, et retour. Une ligne abîmée est refusée à la lecture.
 */
final class CustomerTranslator
{
    public function toDomain(CustomerRecord $record): Customer
    {
        $facts = $sent = [];
        foreach ($record->facts as $kind => $stored) {
            try {
                $kind = FactKind::from($kind);
                $facts[] = match ($kind) {
                    FactKind::Confirmed => Fact::confirmed($stored['cents'] ?? 0),
                    FactKind::Refused => Fact::refused(RefusalReason::from($stored['reason'] ?? '')),
                    FactKind::Cancelled => Fact::cancelled(),
                    FactKind::Refunded => Fact::refunded($stored['cents'] ?? 0),
                };
                if ($stored['sent'] ?? throw new CorruptedCustomer('Un fait dit s\'il est envoyé.')) {
                    $sent[] = $kind;
                }
            } catch (\ValueError|\TypeError|\InvalidArgumentException $error) {
                throw new CorruptedCustomer('Un fait enregistré est illisible.', previous: $error);
            }
        }

        return Customer::restore($record->orderId, $record->email, $record->reference, $record->forgotten, $facts, $sent);
    }

    public function copy(Customer $customer, CustomerRecord $record): void
    {
        $facts = [];
        foreach ($customer->facts() as $fact) {
            $facts[$fact->kind->value] = array_filter(['cents' => $fact->cents, 'reason' => $fact->reason?->value])
                + ['sent' => \in_array($fact->kind, $customer->sentKinds(), true)];
        }
        $record->email = $customer->email();
        $record->reference = $customer->reference();
        $record->forgotten = $customer->isForgotten();
        $record->facts = $facts;
    }
}

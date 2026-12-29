<?php

namespace App\Infrastructure\Messaging;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\EnvelopeAwareExceptionInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

/**
 * La base ne répond pas : le message n'y est pour rien. Symfony le relance alors sans limite, après cinq secondes.
 */
final class DatabaseUnreachable extends RecoverableMessageHandlingException implements EnvelopeAwareExceptionInterface
{
    private const DELAY_MS = 5000;

    public function __construct(private readonly Envelope $envelope, \Throwable $previous)
    {
        parent::__construct('Base injoignable : '.$previous->getMessage(), previous: $previous, retryDelay: self::DELAY_MS);
    }

    /** Ce que le worker relance, à la place du message reçu. */
    public function getEnvelope(): Envelope
    {
        return $this->envelope;
    }
}

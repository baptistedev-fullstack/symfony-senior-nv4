<?php

namespace App\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Devant le transport de MAILER_DSN, « null » sauf dans les tests qui parlent à un faux serveur : il note ce qui part, et
 * peut refuser.
 */
final class SimulatedMail implements TransportInterface
{
    /** @var list<Email> les emails pris par le serveur */
    public array $sent = [];

    /** Le nombre d'envois encore refusés. */
    public int $failures = 0;

    /** Le sujet des seuls emails refusés ; tous, sinon. */
    public ?string $refuses = null;

    public function __construct(private readonly TransportInterface $inner)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        \assert($message instanceof Email);
        if ($this->failures > 0 && \in_array($this->refuses, [null, $message->getSubject()], true)) {
            --$this->failures;

            // Comme un vrai serveur, il cite l'adresse.
            throw new TransportException(\sprintf('550 5.1.1 <%s>: Recipient address rejected', $message->getTo()[0]->getAddress()), 550);
        }
        $result = $this->inner->send($message, $envelope);
        $this->sent[] = $message;

        return $result;
    }

    /** @return list<string> */
    public function subjects(): array
    {
        return array_map(static fn (Email $email): string => (string) $email->getSubject(), $this->sent);
    }

    /** Entre deux messages, le worker ferme ainsi la connexion SMTP : ce qu'on remplace le faisait. */
    public function close(): void
    {
        if ($this->inner instanceof Transports) {
            $this->inner->close();
        }
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }
}

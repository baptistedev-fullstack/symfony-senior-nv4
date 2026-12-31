<?php

namespace App\Infrastructure\Tracing;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;

/**
 * Entre services, la trace voyage dans l'en-tête standard « traceparent ». BoundedSerializer ne laisse passer que son format.
 */
final class TraceStampHeaderMapper implements StampHeaderMapperInterface
{
    public const HEADER = 'traceparent';

    public function toHeaders(Envelope $envelope): array
    {
        $stamp = $envelope->last(TraceStamp::class);

        return null === $stamp ? [] : [self::HEADER => $stamp->traceparent];
    }

    public function toStamps(array $headers): array
    {
        $value = $headers[self::HEADER] ?? null;

        return \is_string($value) ? [new TraceStamp($value)] : [];
    }
}

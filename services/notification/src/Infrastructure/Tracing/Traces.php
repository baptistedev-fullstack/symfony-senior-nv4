<?php

namespace App\Infrastructure\Tracing;

use App\Infrastructure\Logging\CorrelationId;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Les traces, envoyées à Tempo par OpenTelemetry. Coupées par défaut (OTEL_SDK_DISABLED) : rien n'est alors construit.
 *
 * Le service ne dépend jamais de Tempo : les étapes partent après le travail, en 0,2 seconde au plus, et une panne ne
 * fait que les perdre.
 */
final class Traces
{
    private const TIMEOUT = 0.2;

    private ?TracerInterface $tracer = null;
    private ?TracerProvider $provider = null;
    private OrderTraceIds $traceIds;

    /**
     * @param ?SpanExporterInterface $exporter où vont les étapes ; Tempo par défaut
     */
    public function __construct(
        #[Autowire(env: 'not:bool:OTEL_SDK_DISABLED')] public readonly bool $enabled,
        #[Autowire(env: 'OTEL_EXPORTER_OTLP_ENDPOINT')] private readonly string $endpoint,
        #[Autowire(env: 'OTEL_SERVICE_NAME')] private readonly string $service,
        private readonly LoggerInterface $logger,
        private readonly ?SpanExporterInterface $exporter = null,
    ) {
    }

    /**
     * Commence une étape : dans celle en cours, sinon à la suite de celle qui a publié le message, sinon la première.
     *
     * @param non-empty-string $name
     * @param SpanKind::KIND_* $kind
     */
    public function start(string $name, int $kind, string $correlation, ?TraceStamp $origin): SpanInterface
    {
        $tracer = $this->tracer ??= $this->tracer();
        $builder = $tracer->spanBuilder($name)->setSpanKind($kind)->setAttribute('correlation_id', CorrelationId::known($correlation));
        if (!Span::getCurrent()->getContext()->isValid()) {
            // Un message sans origine commence la trace, ou la reprend : celle d'une commande porte son identifiant.
            $this->traceIds->next = $correlation;
            $builder->setParent(null !== $origin && preg_match(TraceStamp::FORMAT, $origin->traceparent, $ids)
                ? Context::getRoot()->withContextValue(Span::wrap(SpanContext::createFromRemoteParent($ids[1], $ids[2], 1)))
                : false);
        }

        return $builder->startSpan();
    }

    public static function stamp(SpanInterface $span): ?TraceStamp
    {
        $context = $span->getContext();

        return $context->isValid() ? new TraceStamp("00-{$context->getTraceId()}-{$context->getSpanId()}-01") : null;
    }

    /** Une fois le message traité, ou la réponse envoyée au navigateur : personne n'attend plus. */
    #[AsEventListener(WorkerRunningEvent::class)]
    #[AsEventListener(TerminateEvent::class)]
    public function flush(): void
    {
        $this->provider?->forceFlush();
    }

    private function tracer(): TracerInterface
    {
        $this->traceIds = new OrderTraceIds();
        try {
            $this->provider = new TracerProvider(
                new BatchSpanProcessor(new PausingExporter($this->exporter ?? $this->tempo(), $this->logger), Clock::getDefault(), autoFlush: false, logger: new NullLogger()),
                resource: ResourceInfo::create(Attributes::create(['service.name' => $this->service])),
                idGenerator: $this->traceIds,
                logger: new NullLogger(),
            );

            return $this->provider->getTracer('messenger');
        } catch (\Throwable $error) {
            // Un réglage faux coupe les traces, pas le service.
            $this->logger->error('Traces coupées : {reason}', ['reason' => $error->getMessage()]);

            return NoopTracer::getInstance();
        }
    }

    private function tempo(): SpanExporterInterface
    {
        // QUICK_EXIT : sans lui, un nom introuvable ferait attendre la fin de sa recherche, délai dépassé ou non.
        $client = new CurlHttpClient(['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT, 'extra' => ['curl' => [\CURLOPT_QUICK_EXIT => true]]]);
        $factory = new Psr17Factory();
        // PausingExporter dit les échecs : le journal interne d'OpenTelemetry écrirait une pile d'appels à chacun.
        $transport = (new PsrTransportFactory(new Psr18Client($client), $factory, $factory, new NullLogger()))
            ->create(rtrim($this->endpoint, '/').'/v1/traces', ContentTypes::PROTOBUF, timeout: self::TIMEOUT, maxRetries: 0);

        return new SpanExporter($transport, new NullLogger());
    }
}

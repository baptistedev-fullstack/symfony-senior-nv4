<?php

namespace App\Tests;

use App\Databases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Une commande suivie d'un bout à l'autre par son identifiant : dans les journaux, puis dans sa trace.
 */
final class CorrelationTest extends TestCase
{
    use UsesTheStack;

    /** Commandée, payée puis annulée : trois requêtes sans lien entre elles, le webhook de la banque compris. */
    private function journey(string $email): string
    {
        $reference = self::paidOrder($email);
        self::$shop->cancel($reference);
        self::settle();

        return $reference;
    }

    public function testOneOrderIsFollowedAcrossTheLogs(): void
    {
        $before = self::logSizes();
        $reference = $this->journey($email = self::email());
        $orderId = self::$databases->orderId($reference);

        $handled = [];
        foreach (Databases::SERVICES as $service) {
            $lines = self::linesSince($service, $before[$service]);
            $messages = array_filter($lines, static fn (string $line): bool => 1 === preg_match('/ messenger\.\w+: (?!Starting worker|Stopping worker|Worker )/', $line));
            self::assertNotEmpty($messages, "Aucun message dans le journal de $service.");
            foreach ($messages as $line) {
                // Une seule commande vit pendant cet essai : toute autre valeur, ou son absence, est une rupture.
                self::assertStringContainsString("\"correlation_id\":\"$orderId\"", $line);
                if (1 === preg_match('/Received message App\\\\\S+\\\\(\w+)/', $line, $found)) {
                    $handled[$service][] = $found[1];
                }
            }

            $text = implode("\n", $lines);
            self::assertStringNotContainsString($reference, $text, "La référence est dans le journal de $service.");
            self::assertStringNotContainsStringIgnoringCase($email, $text, "L'email est dans le journal de $service.");
            self::assertStringNotContainsStringIgnoringCase(rawurlencode($email), $text);
        }

        // Le webhook et les travaux internes en font partie.
        self::assertSame([], array_diff(['AskBank', 'RecordBankAnswer', 'RefundPayment', 'OrderCancelled'], $handled['payment'] ?? []));
        self::assertContains('OrderCancelled', $handled['stock'] ?? []);
        self::assertContains('PaymentRefunded', $handled['notification'] ?? []);
        self::assertContains('PaymentRefunded', $handled['orders'] ?? []);
    }

    /**
     * La banque raccroche après deux secondes. Sans ce réglage, PHP s'arrête alors avant kernel.terminate : le paiement est
     * enregistré, mais l'étape n'est jamais envoyée à Tempo. En production, le mode worker de Symfony le fait déjà.
     */
    public function testARequestGoesToItsEndEvenIfTheCallerHangsUp(): void
    {
        // L'image de développement, la même pour tous les services.
        self::assertSame('1', \ini_get('ignore_user_abort'));
    }

    /** Avec OTEL_SDK_DISABLED=false et le profil « traces ». */
    #[Group('traces')]
    public function testTheTraceCrossesTheFourServices(): void
    {
        $reference = $this->fullyTracedJourney();
        $orderId = self::$databases->orderId($reference);

        $tempo = HttpClient::create(['base_uri' => 'http://tempo:3200', 'timeout' => 10, 'headers' => ['Accept' => 'application/json']]);
        $traceId = str_replace('-', '', $orderId);
        $trace = $tempo->request('GET', "/api/v2/traces/$traceId")->getContent();
        $steps = [];
        $parents = [];
        $ids = [];
        foreach (json_decode($trace, true, flags: \JSON_THROW_ON_ERROR)['trace']['resourceSpans'] as $resource) {
            $service = array_column($resource['resource']['attributes'], 'value', 'key')['service.name']['stringValue'];
            foreach ($resource['scopeSpans'] as $scope) {
                foreach ($scope['spans'] as $span) {
                    $steps[] = "$service {$span['name']}";
                    $ids[] = $span['spanId'];
                    $parents[] = $span['parentSpanId'] ?? null;
                }
            }
        }

        foreach ([
            'orders publie order.placed.v1', 'orders relaie order.placed.v1', 'stock traite order.placed.v1', 'stock publie stock.reserved.v1',
            'payment traite stock.reserved.v1', 'payment traite job.ask_bank.v1', 'orders traite payment.requested.v1',
            'payment publie job.record_bank_answer.v1', 'payment traite job.record_bank_answer.v1', 'orders traite payment.succeeded.v1',
            'orders publie order.cancelled.v1', 'stock traite order.cancelled.v1', 'notification traite order.cancelled.v1',
            'payment traite job.refund_payment.v1', 'notification traite payment.refunded.v1',
        ] as $step) {
            self::assertContains($step, $steps);
        }
        // Chaque étape suit une étape de la même trace. Seules trois requêtes en commencent : commande, webhook, annulation.
        self::assertSame([], array_diff(array_filter($parents), $ids));
        self::assertCount(4, array_filter($parents, is_null(...)), 'order.placed, order.contact, le webhook et order.cancelled.');

        self::assertStringNotContainsString($reference, $trace);
        self::assertStringNotContainsStringIgnoringCase('camille', $trace);

        // Aucune autre trace ne parle de cette commande. La recherche ignore les cinq dernières secondes.
        $query = ['q' => "{ span.correlation_id = \"$orderId\" }", 'limit' => 20];
        $deadline = microtime(true) + 30;
        do {
            usleep(500_000);
            $found = $tempo->request('GET', '/api/search', ['query' => $query])->toArray()['traces'] ?? [];
        } while ([] === $found && microtime(true) < $deadline);
        self::assertSame([$traceId], array_map(static fn (array $trace): string => str_pad($trace['traceID'], 32, '0', \STR_PAD_LEFT), $found));

        // Et aucune trace, de quelque commande que ce soit, ne nomme quelqu'un.
        $all = $tempo->request('GET', '/api/search', ['query' => ['q' => '{ span.correlation_id != nil }', 'limit' => 200]])->toArray()['traces'];
        self::assertNotEmpty($all);
        foreach ($all as $other) {
            $content = $tempo->request('GET', "/api/v2/traces/{$other['traceID']}")->getContent();
            self::assertDoesNotMatchRegularExpression('/@|C-[0-9A-Z]{16}|exemple\.fr/i', $content);
        }
    }

    /**
     * Un service ne dépend jamais de Tempo : s'il ne répond pas en 0,2 seconde, les étapes sont jetées pendant 30 secondes,
     * et le journal le dit. Sur une machine chargée, la trace peut donc être incomplète à raison. Le parcours n'est refait
     * que pour cela : une étape qui manque sans que rien ne le dise reste un échec.
     */
    private function fullyTracedJourney(): string
    {
        for ($try = 1; $try <= 5; ++$try) {
            $start = microtime(true);
            $reference = $this->journey(self::email());
            $loss = self::lastTraceLoss();
            if ($loss < $start - 31) {
                return $reference;
            }
            usleep((int) max(0, ($loss + 31 - microtime(true)) * 1_000_000));
        }
        self::fail('Tempo ne répond pas assez vite : cinq parcours de suite ont perdu des étapes, et les journaux le disent.');
    }

    /** L'heure de la dernière perte annoncée par un service. */
    private static function lastTraceLoss(): float
    {
        $last = 0.0;
        foreach (glob('/services/*/var/log/dev.log') ?: [] as $file) {
            foreach (new \SplFileObject($file) as $line) {
                if (\is_string($line) && str_contains($line, 'Traces non envoyées') && 1 === preg_match('/\d{4}-\d\d-\d\dT[\d:.]+(?:Z|[+-]\d\d:\d\d)/', $line, $found)) {
                    $last = max($last, (float) new \DateTimeImmutable($found[0])->format('U.u'));
                }
            }
        }

        return $last;
    }

    /** @return array<string, array<string, int>> */
    private static function logSizes(): array
    {
        clearstatcache();
        $sizes = [];
        foreach (Databases::SERVICES as $service) {
            $files = glob("/services/$service/var/log/*.log") ?: [];
            $sizes[$service] = array_combine($files, array_map(static fn (string $file): int => (int) filesize($file), $files));
        }

        return $sizes;
    }

    /**
     * @param array<string, int> $before
     *
     * @return list<string> ce que le service a écrit depuis
     */
    private static function linesSince(string $service, array $before): array
    {
        $lines = [];
        foreach (glob("/services/$service/var/log/*.log") ?: [] as $file) {
            $lines = [...$lines, ...explode("\n", (string) file_get_contents($file, offset: $before[$file] ?? 0))];
        }

        return $lines;
    }
}

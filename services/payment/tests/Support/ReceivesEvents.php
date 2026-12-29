<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Pour un KernelTestCase : met dans « incoming » le JSON exact d'un autre service, et le fait traiter.
 */
trait ReceivesEvents
{
    /** Le montant, 16,00 €, et la réservation sont connus : la banque est interrogée. Rien n'attend dans les files. */
    private static function asked(string $orderId): void
    {
        $prepare = self::ports()->preparePayment;
        $prepare->amount($orderId, 1600);
        $prepare->reservation($orderId);
        self::emptyQueues();
    }

    private static function paid(string $orderId): void
    {
        self::asked($orderId);
        $deadline = self::ports()->read($orderId)->deadline() ?? throw new \LogicException();
        self::ports()->settlePayment->received($orderId, 'banque-1', 1600, $deadline);
        self::emptyQueues();
    }

    private static function emptyQueues(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM messenger_messages');
    }

    private static function ports(): Ports
    {
        return self::getContainer()->get(Ports::class);
    }

    /**
     * @param mixed                       $type un texte, sauf chez un émetteur qui se trompe
     * @param array<string, mixed>|string $body un tableau, ou le texte même pour un JSON coupé
     * @param array<string, string>       $more d'autres en-têtes
     */
    private static function queue(mixed $type, array|string $body, ?string $messageId = null, array $more = []): void
    {
        $transport = self::getMessengerTransport('incoming');
        $envelope = RawMessage::of($type, $body, $messageId, $more);
        $transport->send($envelope);
        $message = $envelope->getMessage();
        \assert($message instanceof MessageDecodingFailedException);

        // Notre sérialiseur vient d'ôter les en-têtes qu'il se réserve. Un émetteur malveillant, lui, les envoie.
        $queue = new \ReflectionProperty(InMemoryTransport::class, 'queue');
        $messages = $queue->getValue($transport);
        $messages[array_key_last($messages)] = $message->encodedEnvelope;
        $queue->setValue($transport, $messages);
    }

    /**
     * @param array<string, mixed>|string $body
     */
    private static function receive(string $type, array|string $body, ?string $messageId = null): void
    {
        self::queue($type, $body, $messageId);
        self::work(str_starts_with($type, 'stock.') ? 'stock' : 'orders');
    }

    /**
     * Traite ce qui attend, relances comprises et sans leur délai.
     *
     * @param ?string $account   le compte RabbitMQ qui a publié
     * @param bool    $comesBack faux : RabbitMQ donne tout pour un premier envoi, quoi que disent les en-têtes
     *
     * @return ?\Throwable la dernière erreur d'un message mis de côté
     */
    private static function work(?string $account = 'orders', ?int $limit = null, bool $comesBack = true): ?\Throwable
    {
        $broker = self::getContainer()->get(Broker::class);
        $broker->account = $account;
        $broker->seesRetries = $comesBack;
        try {
            self::consumeQueuedMessages('incoming', $limit);
        } catch (\Throwable $error) {
            return $error;
        }

        return null;
    }

    private static function retryFailed(): void
    {
        $retry = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:failed:retry'));

        self::assertSame(0, $retry->execute(['--force' => true]), $retry->getDisplay());
    }

    private static function state(): PaymentState
    {
        return PaymentState::read(self::getContainer()->get(Connection::class));
    }
}

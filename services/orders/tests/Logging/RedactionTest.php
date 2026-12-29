<?php

namespace App\Tests\Logging;

use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Doctrine sait écrire chaque requête avec ses valeurs : l'email et la référence finiraient dans les journaux.
 */
final class RedactionTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testNeitherEmailNorReferenceReachesTheLogs(): void
    {
        $log = self::bootKernel()->getLogDir().'/test.log';
        file_put_contents($log, '');
        // En test, rien n'est écrit avant une erreur : la première vide le tampon, et tout s'écrit ensuite au fil de l'eau.
        $logger = self::getContainer()->get('logger');
        $logger->error('Début de l’essai.');

        $order = self::getContainer()->get(Ports::class)->placeOrder->__invoke('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001', ['TASSE' => 2], 'camille.secret@exemple.fr');
        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 2, '--time-limit' => 5, '--no-reset' => true], ['verbosity' => OutputInterface::VERBOSITY_DEBUG]), $relay->getDisplay());
        self::receive('payment.succeeded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);
        $logger->error('Fin de l’essai.');

        $written = (string) file_get_contents($log);
        self::assertStringContainsString('Fin de l’essai.', $written);
        self::assertStringContainsString('OrderContact', $written);
        foreach (['camille.secret', $order->reference] as $secret) {
            self::assertStringNotContainsString($secret, $written);
            self::assertStringNotContainsString($secret, $relay->getDisplay());
        }
    }
}

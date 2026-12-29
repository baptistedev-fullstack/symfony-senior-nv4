<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * En test, Symfony montre ses pages de débogage : les gabarits de production sont rendus directement.
 */
final class ErrorPagesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pages(): iterable
    {
        yield 'toute erreur' => ['error', 'Une erreur est survenue'];
        yield '404' => ['error404', 'Page introuvable'];
    }

    #[DataProvider('pages')]
    public function testTheErrorPageIsInFrenchAndStandsAlone(string $template, string $message): void
    {
        $page = self::getContainer()->get(Environment::class)->render('@Twig/Exception/'.$template.'.html.twig');

        self::assertStringContainsString('<html lang="fr">', $page);
        self::assertStringContainsString($message, $page);
        self::assertStringContainsString('Banque simulée : aucun argent réel', $page);
        self::assertStringNotContainsString('<script', $page);
        self::assertStringNotContainsString('http', $page, 'Aucune ressource extérieure.');
    }
}

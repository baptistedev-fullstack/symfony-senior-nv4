<?php

namespace App\Tests\Web;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        yield '404' => ['error404', 'introuvable'];
    }

    #[DataProvider('pages')]
    public function testTheErrorPageIsInFrenchAndStandsAlone(string $template, string $message): void
    {
        $page = self::getContainer()->get(Environment::class)->render('@Twig/Exception/'.$template.'.html.twig');

        self::assertStringContainsString('<html lang="fr">', $page);
        self::assertStringContainsString($message, $page);
        self::assertStringNotContainsString('<script', $page);
        self::assertStringNotContainsString('http', $page, 'Aucune ressource extérieure.');
    }

    #[TestWith([400, false])]
    #[TestWith([405, false])]
    #[TestWith([500, true])]
    #[TestWith([503, true])]
    public function testRetryingIsAdvisedOnlyWhenItCanHelp(int $status, bool $retry): void
    {
        $page = self::getContainer()->get(Environment::class)->render('@Twig/Exception/error.html.twig', ['status_code' => $status]);

        self::assertSame($retry, str_contains($page, 'Réessayez dans un instant.'));
        self::assertSame(!$retry, str_contains($page, 'la recommencer ne changera rien'));
    }
}

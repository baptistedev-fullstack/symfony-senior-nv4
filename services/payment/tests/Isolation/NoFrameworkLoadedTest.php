<?php

namespace App\Tests\Isolation;

use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\TestCase;

/**
 * Ne vaut qu'avec phpunit.domain.xml : la suite complète charge le framework.
 */
final class NoFrameworkLoadedTest extends TestCase
{
    public function testTheCoreLoadsNeitherSymfonyNorDoctrine(): void
    {
        // Charge tout le métier, pour que le résultat ne dépende pas des tests déjà passés.
        $domain = SourceClasses::under('Domain');
        $classes = [...$domain, ...SourceClasses::under('Application')];
        // Sans elles, le test réussirait sans rien avoir chargé.
        self::assertNotEmpty($domain);
        foreach (array_keys($classes) as $class) {
            self::assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), $class);
        }

        $framework = preg_grep('/^(Symfony|Doctrine)\\\\/', [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()]);

        self::assertSame([], array_values((array) $framework));
    }
}

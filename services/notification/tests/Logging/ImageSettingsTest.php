<?php

namespace App\Tests\Logging;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Les réglages de docker/php.ini, lus par un PHP neuf : PHPUnit change les siens.
 */
final class ImageSettingsTest extends TestCase
{
    public function testPhpWritesItsErrorsToTheLogAndNeverInAPage(): void
    {
        $php = new Process([\PHP_BINARY, '-r', 'echo json_encode(array_map(fn (string $name) => (bool) ini_get($name), ["display_errors", "display_startup_errors", "log_errors", "zend.exception_ignore_args"]));']);
        $php->mustRun();

        self::assertSame('[false,false,true,true]', $php->getOutput());
    }
}

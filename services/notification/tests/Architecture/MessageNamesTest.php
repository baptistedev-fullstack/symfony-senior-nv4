<?php

namespace App\Tests\Architecture;

use App\Infrastructure\Messaging\BoundedSerializer;
use App\Infrastructure\Messaging\SafeSerializer;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Tout message, même interne, porte un nom public : sans lui, aucun sérialiseur du service ne le lirait.
 */
final class MessageNamesTest extends TestCase
{
    /**
     * Ce qu'un handler reçoit, et ce qui se dit message.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function messages(): iterable
    {
        /** @var list<class-string> $messages */
        $messages = [];
        foreach (array_keys(SourceClasses::under()) as $class) {
            $reflection = new \ReflectionClass($class);
            if ([] !== $reflection->getAttributes(AsMessageHandler::class)) {
                /** @var class-string $received */
                $received = (string) $reflection->getMethod('__invoke')->getParameters()[0]->getType();
                $messages[] = $received;
            }
            if ([] !== $reflection->getAttributes(AsMessage::class)) {
                $messages[] = $class;
            }
        }

        foreach (array_unique($messages) as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('messages')]
    public function testAMessageHasAPublicName(string $class): void
    {
        $attribute = (new \ReflectionClass($class))->getAttributes(AsMessage::class)[0] ?? null;
        $name = (string) $attribute?->newInstance()->serializedTypeName;

        self::assertMatchesRegularExpression(SafeSerializer::PUBLIC_NAME, $name);
        self::assertLessThanOrEqual(BoundedSerializer::HEADERS['type'], \strlen($name));
        // Un message interne ne doit pas pouvoir être pris pour un événement, ni l'inverse.
        $isEvent = str_contains($class, '\\Incoming\\');
        self::assertSame(!$isEvent, str_starts_with($name, 'job.'), $name);
    }
}

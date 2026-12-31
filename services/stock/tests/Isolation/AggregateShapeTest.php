<?php

namespace App\Tests\Isolation;

use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\TestCase;

/**
 * La forme du domaine, lue par réflexion : rien ne doit se modifier ou se construire en contournant les règles.
 */
final class AggregateShapeTest extends TestCase
{
    private const AGGREGATES = ['App\Domain\StockItem', 'App\Domain\Reservation'];

    public function testDomainClassesCannotBeForged(): void
    {
        $classes = $this->domainClasses();
        // Sans eux, le test réussirait sans rien avoir lu.
        self::assertSame([], array_values(array_diff(self::AGGREGATES, array_keys($classes))));

        $faults = [];
        foreach ($classes as $name => $class) {
            if ($class->isEnum()) {
                continue;
            }
            // Refusal, la base commune des refus, est abstraite.
            if (!$class->isFinal() && !$class->isAbstract()) {
                $faults[] = "$name : n'est pas final";
            }
            foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->getDeclaringClass()->getName() === $name && !$property->isReadOnly() && !$property->isPrivateSet()) {
                    $faults[] = "$name::\${$property->getName()} : modifiable de l'extérieur";
                }
            }
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (1 === preg_match('/^set[A-Z]/', $method->getName()) && !$class->isSubclassOf(\Throwable::class)) {
                    $faults[] = "$name::{$method->getName()}() : un « set » contourne les règles";
                }
            }
            if ((\in_array($name, self::AGGREGATES, true) || $this->hasNamedFactory($class)) && !$class->getConstructor()?->isPrivate()) {
                $faults[] = "$name : constructeur à rendre privé";
            }
        }

        self::assertSame([], $faults);
    }

    /** @param \ReflectionClass<object> $class */
    private function hasNamedFactory(\ReflectionClass $class): bool
    {
        foreach ($class->getMethods(\ReflectionMethod::IS_STATIC) as $method) {
            $type = $method->getReturnType();
            if ($method->isPublic() && $type instanceof \ReflectionNamedType && \in_array($type->getName(), ['self', 'static', $class->getName()], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, \ReflectionClass<object>> */
    private function domainClasses(): array
    {
        $classes = [];
        foreach (array_keys(SourceClasses::under('Domain')) as $name) {
            $classes[$name] = new \ReflectionClass($name);
        }

        return $classes;
    }
}

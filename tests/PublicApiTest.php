<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Decision;
use GFeature\GFeatureProvider;
use GFeature\Version;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PublicApiTest extends TestCase
{
    public function testV1ConsumerApi(): void
    {
        self::assertSame(1, Version::SNAPSHOT_SCHEMA);
        self::assertSame(1, Version::EVALUATOR);
        foreach (['refresh', 'checkHealth', 'diagnostics', 'shutdown'] as $name) {
            $method = new ReflectionMethod(GFeatureProvider::class, $name);
            self::assertTrue($method->isPublic());
            self::assertSame(0, $method->getNumberOfRequiredParameters());
        }
        // PHP callers may pass a named branch without supplying context.
        foreach (['Boolean', 'String', 'Integer', 'Float', 'Object'] as $type) {
            $read = new ReflectionMethod(Decision::class, 'get' . $type . 'Decision');
            self::assertTrue($read->isPublic() && $read->isStatic());
            self::assertSame(3, $read->getNumberOfRequiredParameters());
            self::assertSame(['client', 'flagKey', 'defaultValue', 'context', 'branch'],
                array_slice(array_map(fn ($p) => $p->getName(), $read->getParameters()), 0, 5));
        }
    }
}

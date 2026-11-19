<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Snapshot;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SegmentValidationTest extends TestCase
{
    public function testLargeDisjointSegmentAndLateOverlap(): void
    {
        $source = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $source['segments']['large'] = [
            'key' => 'large',
            'included' => array_map(static fn (int $index): string => "included-{$index}", range(1, 40_000)),
            'excluded' => array_map(static fn (int $index): string => "excluded-{$index}", range(1, 40_000)),
        ];
        self::assertSame(42, (new Snapshot($source))->revision());

        $source['segments']['large']['excluded'][] = 'included-40000';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('both includes and excludes');
        new Snapshot($source);
    }
}

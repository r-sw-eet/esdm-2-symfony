<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Catches a compose that keeps EventSourcingDB 1.2.x (about 11 fsync per write request) or floats
 * on an unpinned tag such as `latest`.
 */
final class EsdbImageTest extends TestCase
{
    private const REPOSITORY = 'thenativeweb/eventsourcingdb';
    private const MINIMUM = '1.3.0';

    public function testTheEmittedComposePinsEventSourcingDbAtLeastTheMinimum(): void
    {
        $services = Yaml::parse(Fixtures::files('todo', 'esdb')['compose.yaml'])['services'];
        $images = array_values(array_filter(
            array_map(fn (array $service): string => $service['image'] ?? '', $services),
            fn (string $image): bool => str_starts_with($image, self::REPOSITORY . ':'),
        ));
        self::assertCount(1, $images, 'expected exactly one ' . self::REPOSITORY . ' image');

        $tag = substr($images[0], strlen(self::REPOSITORY) + 1);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $tag, 'the image tag must be a pinned x.y.z version');
        self::assertTrue(version_compare($tag, self::MINIMUM, '>='), self::REPOSITORY . ":$tag is older than " . self::MINIMUM);
    }
}

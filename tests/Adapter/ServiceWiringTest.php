<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The container builds every service it autowires: a constructor argument of a plain type has a value
 * in the wiring, or the image build stops at the cache warmup.
 */
final class ServiceWiringTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function apps(): iterable
    {
        foreach (['library', 'external-systems', 'trials', 'search'] as $app) {
            foreach (['pg', 'esdb'] as $target) {
                yield $app . ' ' . $target => [$app, $target];
            }
        }
    }

    /** Catches a store class whose URL or token reaches no constructor (the observe stream once). */
    #[DataProvider('apps')]
    public function testEveryPlainConstructorArgumentIsWired(string $app, string $target): void
    {
        $files = Fixtures::files($app, $target);
        $services = Yaml::parse(str_replace("!php/const ", "", $files["config/services.yaml"]))['services'];
        $excluded = array_map(static fn (string $glob): string => '#^' . str_replace(['\*', '\.\./'], ['[^/]+', ''], preg_quote($glob, '#')) . '#', $services['App\\']['exclude'] ?? []);

        // the services the container builds: every class another constructor asks for
        $injected = [];
        foreach ($files as $path => $source) {
            if (str_starts_with($path, 'src/') && preg_match('/function __construct\((.*?)\)\s*\{/s', $source, $ctor) === 1) {
                preg_match_all('/([A-Z]\w*)\s+\$\w+/', $ctor[1], $types);
                $injected += array_fill_keys($types[1], true);
            }
        }
        $checked = 0;
        foreach ($files as $path => $source) {
            $short = basename($path, '.php');
            if (!str_starts_with($path, 'src/') || !isset($injected[$short]) || array_filter($excluded, static fn (string $re): bool => preg_match($re, $path) === 1) !== []) {
                continue;
            }
            if (preg_match('/function __construct\((.*?)\)\s*\{/s', $source, $ctor) !== 1) {
                continue;
            }
            $id = 'App\\' . str_replace('/', '\\', substr($path, 4, -4));
            foreach (array_filter(array_map('trim', explode(',', $ctor[1]))) as $param) {
                if (preg_match('/^(?:(?:private|public|protected|readonly)\s+)*\??(string|int|float|bool|array)\s+\$(\w+)$/', $param, $plain) !== 1) {
                    continue;
                }
                $checked++;
                self::assertNotNull($services[$id]['arguments'] ?? null, sprintf('%s: %s takes $%s and has no arguments', $target, $id, $plain[2]));
            }
        }
        self::assertGreaterThan(0, $checked, 'the store classes take their connection as plain arguments');
    }
}

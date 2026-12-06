<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Adapter\Common\WiringLoader;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ModelFactory;

/** The example models of proposals 0006 to 0010, generated once per test run. */
final class Fixtures
{
    /** @var array<string, array<string, string>> */
    private static array $files = [];

    /** @var array<string, bool> */
    private static array $loaded = [];

    public static function model(string $example): Model
    {
        $documents = (new DocumentLoader())->loadDirectory(dirname(__DIR__, 2) . '/examples/' . $example . '/model');

        return (new ModelFactory())->create($documents);
    }

    /** @return array<string, string> */
    public static function files(string $example, string $target): array
    {
        $key = $example . '|' . $target;
        if (!isset(self::$files[$key])) {
            $wiring = dirname(__DIR__, 2) . '/examples/' . $example . '/external-systems';
            $options = ['namespace' => 'App', 'appName' => $example, 'wiring' => is_dir($wiring) ? WiringLoader::load($wiring) : ['outbound' => [], 'inbound' => []]];
            $adapter = $target === 'esdb' ? new SymfonyEventSourcingDbAdapter() : new SymfonyPostgresAdapter();
            self::$files[$key] = $adapter->generate(self::model($example), $options)->files();
        }

        return self::$files[$key];
    }

    /**
     * Loads emitted PHP into a namespace of its own, so two examples never collide.
     *
     * @return string the class's name in that namespace
     */
    public static function load(string $source, string $namespace, string $class): string
    {
        $fqcn = $namespace . '\\' . $class;
        if (!isset(self::$loaded[$fqcn])) {
            // eval takes no opening tag, and declare() must not follow one
            $code = preg_replace(['/^<\?php\s*/', '/^declare\(strict_types=1\);/m', '/^namespace [^;]+;/m'], ['', '', 'namespace ' . $namespace . ';'], $source, 1);
            eval((string) $code);
            self::$loaded[$fqcn] = true;
        }

        return $fqcn;
    }
}

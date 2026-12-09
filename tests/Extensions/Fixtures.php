<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Rules\WiringFiles;

/** The example models of proposals 0006 to 0010, generated once per test run. */
final class Fixtures
{
    /** @var array<string, array<string, string>> */
    private static array $files = [];

    /** @var array<string, bool> */
    private static array $loaded = [];

    public static function model(string $example): Model
    {
        $folder = dirname(__DIR__, 2) . '/examples/' . $example . '/model';
        $model = (new ModelFactory())->create((new DocumentLoader())->loadDirectory($folder));
        $model->wiring = WiringFiles::load($folder);

        return $model;
    }

    /** @return array<string, string> */
    public static function files(string $example, string $target): array
    {
        $key = $example . '|' . $target;
        if (!isset(self::$files[$key])) {
            $adapter = $target === 'esdb' ? new SymfonyEventSourcingDbAdapter() : new SymfonyPostgresAdapter();
            self::$files[$key] = $adapter->generate(self::model($example), ['namespace' => 'App', 'appName' => $example])->files();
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

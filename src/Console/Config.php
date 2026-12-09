<?php

declare(strict_types=1);

namespace Esdm\Generator\Console;

use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Findings;

/** The `esdmgen.yaml` of an app; without the file the flags carry the configuration. */
final class Config
{
    /** Every key the family knows, with the keys below it; an option of another generator is not unknown. */
    private const KNOWN = [
        '' => ['target', 'model', 'out', 'wiring', 'lint', 'options'],
        'lint' => ['strict'],
        'options' => ['appName', 'source', 'namespace', 'basePackage', 'rules', 'reactions'],
        'options.rules' => ['lang'],
    ];

    /** @return array<string, mixed> */
    public static function read(string $path, Findings $findings): array
    {
        if (!is_file($path)) {
            return [];
        }
        try {
            $config = DocumentLoader::parseMapping((string) file_get_contents($path), 'esdmgen.yaml');
        } catch (\RuntimeException $e) {
            $findings->error('core: ' . $e->getMessage());

            return [];
        }
        foreach (self::KNOWN as $path => $known) {
            $value = $config;
            foreach ($path === '' ? [] : explode('.', $path) as $key) {
                $value = is_array($value) ? $value[$key] ?? null : null;
            }
            if ($value === null) {
                continue;
            }
            if (!$value instanceof \stdClass && (!is_array($value) || ($value !== [] && array_is_list($value)))) {
                $findings->error(sprintf('core: esdmgen.yaml: `%s` is not a mapping', $path));

                return [];
            }
            foreach (array_diff(array_map(strval(...), array_keys((array) $value)), $known) as $key) {
                $findings->warning(sprintf('core: esdmgen.yaml: nothing reads the key `%s`', ltrim($path . '.' . $key, '.')));
            }
        }

        return $config;
    }
}

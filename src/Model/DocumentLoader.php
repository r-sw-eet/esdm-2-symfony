<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads ESDM YAML files (one or many documents per file, separated by `---`)
 * from a directory tree into raw associative arrays. symfony/yaml has no
 * multi-document parser, so documents are split by hand.
 */
final class DocumentLoader
{
    /** Stands before a plain scalar that YAML 1.2 reads as text and the parser as a number. */
    private const TEXT = "\u{E000}";

    private const WHOLE = 2 ** 53;

    /** @return list<array<string, mixed>> */
    public function loadDirectory(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new \RuntimeException(sprintf('Model directory "%s" does not exist.', $directory));
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && preg_match('/\.(esdm\.ya?ml|ya?ml)$/', $file->getFilename())) {
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        $documents = [];
        foreach ($files as $file) {
            foreach ($this->splitDocuments((string) file_get_contents($file)) as $raw) {
                $document = self::parseMapping($raw, substr($file, strlen(rtrim($directory, '/')) + 1));
                if ($document !== []) {
                    $documents[] = $document;
                }
            }
        }

        return $documents;
    }

    /**
     * One document; an empty one is an empty mapping, and everything else than a mapping names its file.
     *
     * @return array<string, mixed> maps are arrays, except one that an array would turn into a list, such as `{}`
     */
    public static function parseMapping(string $text, string $file): array
    {
        if (preg_match('/^\s*(- +)?<<\s*:/m', $text) === 1) {
            throw new \RuntimeException($file . ': a merge key "<<" is not YAML 1.2, write the keys out');
        }
        $marked = preg_replace('/(?<![\w.+\-\/:"\'])(?=\d{4}-\d{1,2}-\d{1,2}|[+-]?\d[\d.]*_\d)/', self::TEXT, $text);
        if ($marked === null) {
            throw new \RuntimeException($file . ': the text is not UTF-8');
        }
        try {
            $parsed = Yaml::parse($marked, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $e) {
            throw new \RuntimeException($file . ': ' . str_replace([self::TEXT, "\n"], ['', ' '], $e->getMessage()), 0, $e);
        }
        if ($parsed !== null && !$parsed instanceof \stdClass) {
            throw new \RuntimeException($file . ': a document is not a YAML mapping');
        }

        return (array) self::held($parsed ?? new \stdClass());
    }

    private static function held(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace(self::TEXT, '', $value);
        }
        if (is_float($value) && floor($value) === $value && abs($value) < self::WHOLE) {
            return (int) $value;
        }
        if (is_array($value)) {
            return array_map(self::held(...), $value);
        }
        if (!$value instanceof \stdClass) {
            return $value;
        }
        /** @var array<int|string, mixed> $properties numeric names become ints */
        $properties = [];
        foreach ((array) $value as $name => $property) {
            $properties[str_replace(self::TEXT, '', (string) $name)] = self::held($property);
        }

        return array_is_list($properties) ? (object) $properties : $properties;
    }

    /** @return list<string> */
    private function splitDocuments(string $content): array
    {
        $parts = preg_split('/^---[^\S\n]*$/m', $content) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
    }
}

<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter;

/** An in-memory tree of files an adapter wants written, keyed by relative path. */
final class GeneratedProject
{
    /** The generator's own list of what it wrote, one path per line. */
    public const LIST = '.generated-files';

    /** @var array<string, string> */
    private array $files = [];

    public function add(string $relativePath, string $contents): void
    {
        $this->files[ltrim($relativePath, '/')] = $contents;
    }

    /** @return array<string, string> */
    public function files(): array
    {
        return $this->files;
    }

    /** Writes the tree, and removes what the last generation wrote there and this one does not. */
    public function writeTo(string $directory): void
    {
        $list = rtrim($directory, '/') . '/' . self::LIST;
        foreach (is_file($list) ? explode("\n", (string) file_get_contents($list)) : [] as $path) {
            // a line that leads out of the folder names no file of this generator
            $inside = $path !== '' && !str_starts_with($path, '/') && strpbrk($path, "\\\0") === false && !in_array('..', explode('/', $path), true);
            if ($inside && !isset($this->files[$path]) && is_file(dirname($list) . '/' . $path)) {
                unlink(dirname($list) . '/' . $path);
            }
        }
        $paths = array_map(strval(...), array_keys($this->files));
        sort($paths, SORT_STRING);
        $this->put($directory, self::LIST, implode("\n", $paths) . "\n");
        foreach ($this->files as $relativePath => $contents) {
            $this->put($directory, $relativePath, $contents);
        }
    }

    private function put(string $directory, string $relativePath, string $contents): void
    {
        $target = rtrim($directory, '/') . '/' . $relativePath;
        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Could not create directory "%s".', $dir));
        }
        file_put_contents($target, $contents);
    }
}

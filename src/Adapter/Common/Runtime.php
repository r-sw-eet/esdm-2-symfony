<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;

/**
 * Copies the stack-agnostic runtime classes under `runtime/` into a generated app. They are real
 * PHP in the `App\` namespace, so the generator's own tests run them; the copy moves them into
 * the app's namespace.
 */
final class Runtime
{
    /** @param string|null $into where the files go under src/, when not where they lie under runtime/ (a store's own files) */
    public static function add(GeneratedProject $project, string $namespace, string $directory, ?string $into = null): void
    {
        $root = dirname(__DIR__, 3) . '/runtime/';
        foreach (glob($root . $directory . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if ($namespace !== 'App') {
                $source = (string) preg_replace('/^(namespace|use) App\\\\/m', '$1 ' . $namespace . '\\', $source);
            }
            $project->add('src/' . ($into ?? $directory) . '/' . basename($file), $source);
        }
    }
}

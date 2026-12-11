<?php

declare(strict_types=1);

namespace Esdm\Generator\Support;

final class Version
{
    public const BLUEPRINT = '0.3.1';

    private static ?string $generator = null;

    /** The generator's own version, read from composer.json so it is written in one place. */
    public static function generator(): string
    {
        if (self::$generator === null) {
            $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || !is_string($manifest['version'] ?? null)) {
                throw new \RuntimeException('composer.json carries no "version"');
            }
            self::$generator = $manifest['version'];
        }

        return self::$generator;
    }
}

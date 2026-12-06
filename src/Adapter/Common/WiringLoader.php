<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Symfony\Component\Yaml\Yaml;

/** Reads the 0010 wiring files: `outbound/<system>.yaml` and `inbound/<system>.yaml`. */
final class WiringLoader
{
    /**
     * @return array{outbound: array<string, array<string, mixed>>, inbound: array<string, array<string, mixed>>}
     * @throws QuerySpecException on 0010 E5
     */
    public static function load(string $directory): array
    {
        $out = ['outbound' => [], 'inbound' => []];
        foreach (glob(rtrim($directory, '/') . '/*', GLOB_NOSORT) ?: [] as $entry) {
            if (!is_dir($entry) || !in_array(basename($entry), ['outbound', 'inbound'], true)) {
                throw new QuerySpecException(sprintf('%s sits outside external-systems/outbound/ and external-systems/inbound/', $entry), '0010-E5');
            }
        }
        foreach (['outbound', 'inbound'] as $side) {
            $files = glob(rtrim($directory, '/') . '/' . $side . '/*.yaml') ?: [];
            sort($files);
            foreach ($files as $file) {
                $document = (array) Yaml::parseFile($file);
                $system = (string) ($document['system'] ?? basename($file, '.yaml'));
                if (isset($out[$side][$system])) {
                    throw new QuerySpecException(sprintf('two %s files name the system %s', $side, $system), '0010-E5');
                }
                $out[$side][$system] = $document;
            }
        }

        return $out;
    }
}

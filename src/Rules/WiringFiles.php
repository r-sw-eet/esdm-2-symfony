<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Findings;

/** The wiring files of proposal 0010 by system: `outbound/<system>.yaml` and `inbound/<system>.yaml`. */
final class WiringFiles
{
    /**
     * @param array<string, array<string, mixed>> $outbound
     * @param array<string, array<string, mixed>> $inbound
     */
    public function __construct(public array $outbound = [], public array $inbound = [], public readonly Findings $findings = new Findings())
    {
    }

    /** From the named folder, else from `external-systems` in the model folder or beside it. */
    public static function load(string $modelDir, ?string $named = null): self
    {
        $folders = array_values(array_filter($named !== null ? [$named] : [$modelDir . '/external-systems', $modelDir . '/../external-systems'], is_dir(...)));
        if ($folders === [] && $named !== null) {
            throw new \RuntimeException(sprintf('the wiring folder "%s" does not exist', $named));
        }
        $files = new self();
        foreach ($folders === [] ? [] : self::paths($folders[0]) as $path) {
            $files->read($folders[0], $path);
        }

        return $files;
    }

    private function read(string $folder, string $path): void
    {
        $parts = explode('/', $path);
        if (count($parts) !== 2 || !in_array($parts[0], ['outbound', 'inbound'], true)) {
            $this->findings->error(sprintf('0010 E5: wiring %s sits outside outbound/ or inbound/', $path));

            return;
        }
        [$side, $name] = $parts;
        if (substr_count($name, '.') > 1) {
            $this->findings->warning(sprintf('0010 W6: wiring %s: not named <system>.yaml, the file is not read', $path));

            return;
        }
        $document = DocumentLoader::parseMapping((string) file_get_contents($folder . '/' . $path), 'external-systems/' . $path);
        $system = $document['system'] ?? pathinfo($name, PATHINFO_FILENAME);
        $system = is_scalar($system) ? (string) $system : (string) json_encode($system);
        if (isset($this->{$side}[$system])) {
            $this->findings->error(sprintf('0010 E5: a second %s file for %s', $side, $system));

            return;
        }
        $this->{$side}[$system] = $document;
    }

    /** @return list<string> every YAML file below the folder, in an order that does not depend on the disk */
    private static function paths(string $folder): array
    {
        $paths = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && preg_match('/\.ya?ml$/D', $file->getFilename()) === 1) {
                $paths[] = substr($file->getPathname(), strlen($folder) + 1);
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }
}

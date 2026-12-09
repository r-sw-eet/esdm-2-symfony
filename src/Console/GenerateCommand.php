<?php

declare(strict_types=1);

namespace Esdm\Generator\Console;

use Esdm\Generator\Adapter\AdapterRegistry;
use Esdm\Generator\Lint\EsdmLinter;
use Esdm\Generator\Lint\LintResult;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Rules\Gates;
use Esdm\Generator\Rules\WiringFiles;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `esdmgen generate <app-dir>`: read the app's `esdmgen.yaml`, parse its ESDM
 * model and emit a project with the chosen target adapter.
 */
#[AsCommand('generate', 'Generate a project from an ESDM model.')]
final class GenerateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('app-dir', InputArgument::OPTIONAL, 'Directory containing esdmgen.yaml', '.')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Override target adapter')
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED, 'Override model directory')
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Override output directory')
            ->addOption('wiring', 'w', InputOption::VALUE_REQUIRED, 'External-systems wiring directory (proposal 0010)')
            ->addOption('skip-lint', null, InputOption::VALUE_NONE, 'Skip the external esdm lint (the generator\'s own gates still run)')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Treat lint warnings as errors');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $appDir = rtrim((string) $input->getArgument('app-dir'), '/');

        $findings = new Findings();
        $config = Config::read($appDir . '/esdmgen.yaml', $findings);
        $lint = (array) ($config['lint'] ?? []);
        $strict = $input->getOption('strict') || ($lint['strict'] ?? false) === true;
        if (!$this->report($io, $findings, $strict)) {
            $io->error('The configuration breaks a rule - aborting before generation.');

            return Command::FAILURE;
        }

        $target = (string) ($input->getOption('target') ?? $config['target'] ?? '');
        $modelDir = $this->resolve($appDir, (string) ($input->getOption('model') ?? $config['model'] ?? 'model'));
        $outDir = $this->resolve($appDir, (string) ($input->getOption('out') ?? $config['out'] ?? 'generated'));
        $options = (array) ($config['options'] ?? []);
        if ($target === '') {
            $io->error('No target adapter given (set `target:` in esdmgen.yaml or pass --target).');

            return Command::FAILURE;
        }

        // --skip-lint skips the external esdm lint only; the generator's own gates always run
        if (!$input->getOption('skip-lint') && !$this->lint($io, $modelDir, $strict)) {
            return Command::FAILURE;
        }

        $io->section(sprintf('Generating "%s" from %s', $target, $modelDir));

        $wiring = $input->getOption('wiring') ?? $config['wiring'] ?? null;
        try {
            $model = (new ModelFactory())->create((new DocumentLoader())->loadDirectory($modelDir), $options);
            $model->wiring = WiringFiles::load($modelDir, $wiring === null ? null : $this->resolve($appDir, (string) $wiring));
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            $this->report($io, new Findings(['core: ' . $e->getMessage()]), $strict);
            $io->error('The model cannot be read - aborting before generation.');

            return Command::FAILURE;
        }
        if (!$this->report($io, Gates::check($model), $strict)) {
            $io->error('The model breaks a rule - aborting before generation.');

            return Command::FAILURE;
        }

        $adapter = AdapterRegistry::withDefaults()->get($target);

        // Each stack writes into its own subdir so multiple targets never collide.
        $outDir = rtrim($outDir, '/') . '/' . $adapter->slug();

        // Embed the app's BPMN (if any) so the console's Author tab can load it.
        $options['bpmnSource'] = $this->readBpmnSource($appDir);

        $project = $adapter->generate($model, $options);
        $project->writeTo($outDir);

        $io->listing(array_keys($project->files()));
        $io->success(sprintf('Wrote %d files to %s', count($project->files()), $outDir));

        return Command::SUCCESS;
    }

    /** One line per finding, `error <code>: ...` or `warning <code>: ...`; with --strict a warning is an error. */
    private function report(SymfonyStyle $io, Findings $findings, bool $strict): bool
    {
        $errors = [...$findings->errors, ...($strict ? $findings->warnings : [])];
        foreach ($strict ? [] : $findings->warnings as $warning) {
            $io->writeln('  warning ' . $warning, OutputInterface::OUTPUT_RAW);
        }
        foreach ($errors as $error) {
            $io->writeln('  error ' . $error, OutputInterface::OUTPUT_RAW);
        }

        return $errors === [];
    }

    /** The first BPMN file under the app's `authoring/` directory, if present. */
    private function readBpmnSource(string $appDir): string
    {
        $authoring = $appDir . '/authoring';
        if (!is_dir($authoring)) {
            return '';
        }
        $files = glob($authoring . '/*.bpmn') ?: [];
        sort($files);

        return $files === [] ? '' : (string) file_get_contents($files[0]);
    }

    /**
     * Run `esdm lint` as a gate before generation. An invalid model never
     * reaches the adapter — garbage in would only mean garbage out.
     */
    private function lint(SymfonyStyle $io, string $modelDir, bool $strict): bool
    {
        $linter = new EsdmLinter();
        if (!$linter->isAvailable()) {
            $io->error(sprintf('Cannot validate the model: %s', $linter->binaryHint()));

            return false;
        }

        $io->section(sprintf('Linting model in %s', $modelDir));

        try {
            $result = $linter->lint($modelDir);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return false;
        }

        $this->render($io, $result);

        if ($result->hasErrors()) {
            $io->error('Model is not valid ESDM - aborting before generation.');

            return false;
        }

        if ($strict && $result->warnings() !== []) {
            $io->error('Lint warnings present and --strict is set - aborting.');

            return false;
        }

        if ($result->isClean()) {
            $io->writeln('<info>Model passes esdm lint cleanly.</info>');
        }

        return true;
    }

    private function render(SymfonyStyle $io, LintResult $result): void
    {
        foreach ($result->findings as $finding) {
            $io->writeln(sprintf(
                '  <%1$s>%2$s</%1$s> %3$s%4$s [%5$s]',
                $finding->isError() ? 'error' : 'comment',
                $finding->isError() ? 'error' : 'warning',
                $finding->message,
                $finding->location() !== '' ? ' (' . $finding->location() . ')' : '',
                $finding->ruleId,
            ));
        }
    }

    private function resolve(string $appDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $appDir . '/' . $path;
    }
}

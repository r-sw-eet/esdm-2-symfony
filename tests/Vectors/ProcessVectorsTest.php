<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Tests\Live\App;
use Esdm\Generator\Tests\Live\FaultSchedule;
use Esdm\Generator\Tests\Live\Stores;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The shared vectors of the process managers, in the app of the example that has the manager. */
final class ProcessVectorsTest extends TestCase
{
    private const MANAGERS = ['loan-watch' => ['library', 'LoanWatch'], 'trial-expiry' => ['0006-process-manager', 'TrialExpiry']];

    // blueprint-test: V.pm-step
    public function testOneStep(): void
    {
        $suite = Vectors::load('pm-step');
        Vectors::checkAll($suite, self::ask($suite['cases'], array_column($suite['cases'], 'input'), <<<'PHP'
        use App\Shared\Process\Core;
        return array_map(static function (array $i) use ($def): array {
            $doc = Core::stored($def, $i['record']);
            $step = isset($i['trigger']['event'])
                ? Core::onEvent($def, $doc, $i['trigger']['event'])
                : Core::onTimer($def, $doc, $i['trigger']['timer'], $i['trigger']['armingId']);
            return ['value' => $step === null ? null : $step['doc']];
        }, $input);
        PHP));
    }

    // blueprint-test: V.pm-sequence-sample
    public function testTheSampledSequences(): void
    {
        $suite = Vectors::load('pm-sequence');
        self::sequences(['cases' => array_values(array_filter($suite['cases'], static fn (array $c): bool => in_array($c['id'], $suite['data']['sample'], true)))] + $suite);
    }

    // blueprint-test: V.pm-sequence
    #[Group('full')]
    public function testEverySequence(): void
    {
        self::sequences(Vectors::load('pm-sequence'));
    }

    // blueprint-test: V.pm-schedule
    public function testTheScheduleOfASeedAndWhatItLeaves(): void
    {
        $suite = Vectors::load('pm-schedule');
        $input = array_map(static fn (array $c): array => array_map(static fn (array $step): array => [
            'step' => $step,
            'event' => FaultSchedule::event($suite['data']['events'], $step['event'], $step['instance'], $step['at']),
        ], FaultSchedule::of($c['input']['seed'])), $suite['cases']);
        Vectors::checkAll($suite, self::ask($suite['cases'], $input, FaultSchedule::PURE_RUN . 'return array_map(static fn (array $steps): array => ["value" => $pureRun($def, $steps)], $input);'));
    }

    // blueprint-test: V.pm-commit-guard
    public function testTheGuardedUpdateOnARealMongo(): void
    {
        $suite = Vectors::load('pm-commit-guard');
        $env = ['MONGO_URL' => Stores::variable('ESDM_IT_MONGO_URL'), 'MONGO_DB' => 'it_' . bin2hex(random_bytes(6))];
        Vectors::checkAll($suite, App::once(App::files('library', App::ESDB), App::ESDB, <<<'PHP'
        use App\Process\LoanWatchProcess;
        use App\Shared\Process\Core;
        use App\Shared\Process\Instances;
        $database = (new MongoDB\Client(getenv('MONGO_URL')))->selectDatabase(getenv('MONGO_DB'));
        $rows = $database->selectCollection('pm_loan_watch');
        $answers = [];
        foreach ($input as $i) {
            $rows->deleteMany([]);
            if ($i['stored'] !== null) {
                $rows->insertOne(array_replace($i['stored'], array_map(static fn (array $v): object => (object) $v, array_intersect_key($i['stored'], ['state' => 1, 'timers' => 1]))));
            }
            $id = $i['stored']['_id'] ?? 'l1';
            $doc = array_replace(Core::fresh(new LoanWatchProcess(), $id), ['state' => ['id' => $id, 'marker' => 'this step'], 'position' => $i['guard']['position']]);
            $guard = array_diff_key($i['guard'], ['kind' => 1]);
            $told = (new Instances($database, 'loan-watch'))->commit(['doc' => $doc, 'commands' => []], $guard);
            $written = ($rows->findOne(['_id' => $id])['state']['marker'] ?? null) === 'this step';
            $answers[] = $told === $written ? ['value' => $told] : ['told' => $told, 'written' => $written];
        }
        $database->drop();
        return $answers;
        PHP, array_column($suite['cases'], 'input'), $env));
    }

    /** @param array<string, mixed> $suite */
    private static function sequences(array $suite): void
    {
        $input = array_map(static fn (array $c): array => array_map(
            static fn (array $t): array => isset($t['event']) ? ['event' => FaultSchedule::event($suite['data']['events'][$c['input']['manager']], $t['event'], $t['instance'], $t['at'])] + $t : $t,
            $c['input']['triggers'],
        ), $suite['cases']);
        Vectors::checkAll($suite, self::ask($suite['cases'], $input, <<<'PHP'
        use App\Shared\Process\Core;
        return array_map(static function (array $triggers) use ($def): array {
            $records = $applied = [];
            foreach ($triggers as $t) {
                $doc = $records[$t['instance']] ?? null;
                $step = isset($t['event']) ? Core::onEvent($def, $doc, $t['event']) : Core::onTimer($def, $doc, $t['timer'], $t['armingId']);
                $applied[] = $step !== null;
                if ($step !== null) {
                    $records[$t['instance']] = array_replace($step['doc'], ['outbox' => [...($doc['outbox'] ?? []), ...$step['commands']]]);
                }
            }
            ksort($records);
            return ['value' => ['applied' => $applied, 'records' => array_values($records)]];
        }, $input);
        PHP));
    }

    /**
     * Asks the cases of each manager in its app, where `$def` is the manager, and puts the answers back in order.
     *
     * @param list<array<string, mixed>> $cases
     * @param list<mixed> $input
     * @return list<array<string, mixed>>
     */
    private static function ask(array $cases, array $input, string $body): array
    {
        $answers = [];
        foreach (self::MANAGERS as $manager => [$example, $class]) {
            $mine = array_keys(array_filter($cases, static fn (array $c): bool => ($c['input']['manager'] ?? 'loan-watch') === $manager));
            if ($mine !== []) {
                $got = App::once(App::files($example, App::ESDB), App::ESDB, '$def = new \\App\\Process\\' . $class . "Process();\n" . $body, array_map(static fn (int $i): mixed => $input[$i], $mine));
                $answers += array_combine($mine, $got);
            }
        }
        ksort($answers);

        return array_values($answers);
    }
}

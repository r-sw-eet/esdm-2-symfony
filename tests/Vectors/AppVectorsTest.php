<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Model\Schema;
use Esdm\Generator\Rules\Queries;
use Esdm\Generator\Support\Str;
use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The shared vectors whose function is code of a generated app: each runs inside one. */
final class AppVectorsTest extends TestCase
{
    private const BOUNDARY = <<<'PHP'
    use App\Shared\Boundary\Boundaries;
    use App\Shared\EventStore\DomainEvent;
    use App\Shared\EventStore\StoredEvent;
    $classes = array_map(
        static fn (string $f): string => 'App\\' . strtr(substr($f, strlen(__DIR__ . '/src/'), -4), '/', '\\'),
        glob(__DIR__ . '/src/*/Boundary/*Boundary.php'),
    );
    $judge = static function (array $stored, array $append, ?array $bound = null, array $allowed = []) use ($classes): array {
        $new = [new DomainEvent($append['type'], $append['data'])];
        $history = array_map(static fn (int $n, array $e): StoredEvent => StoredEvent::fromArray(['id' => (string) $n, 'type' => $e['type'], 'subject' => '/x/1', 'data' => $e['data']]), array_keys($stored), $stored);
        $named = array_column(array_map(static fn (string $class): array => [$class::NAME, $class], $classes), 1, 0);
        $out = [];
        foreach (Boundaries::plan($classes, $new, $bound === null ? null : [$named[$bound['boundary']], $bound['keys']]) as $instance) {
            $out[] = ['boundary' => $instance['boundary']::NAME, 'keys' => $instance['keys'], 'breaks' => Boundaries::check($instance, $history, $new, $allowed)];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['boundary'] . json_encode($a['keys']), $b['boundary'] . json_encode($b['keys'])));

        return $out;
    };

    PHP;

    // blueprint-test: V.safe-id
    public function testSafeId(): void
    {
        $this->judged('safe-id', <<<'PHP'
        try {
            App\Shared\EventStore\Write::assertSafeId($case['input']['id']);
            return ['value' => true];
        } catch (App\Shared\InvalidId $e) {
            return ['error' => $e->errorCode()];
        }
        PHP);
    }

    // blueprint-test: V.check-payload
    public function testCheckPayload(): void
    {
        $this->judged('check-payload', <<<'PHP'
        try {
            App\Shared\EventStore\EventSchema::checkPayload('t', $case['input']['payload'], $data['schema']);
            return ['value' => 'accepted'];
        } catch (App\Shared\EventStore\SchemaMismatch $e) {
            return ['error' => App\Shared\Errors::toHttp($e)[1]['details']['errorCode'], 'path' => $e->path];
        }
        PHP);
    }

    // blueprint-test: V.error-envelope
    public function testErrorEnvelope(): void
    {
        $this->judged('error-envelope', <<<'PHP'
        $i = $case['input'];
        $errors = App\Shared\Errors::class;
        $known = match ($i['errorCode']) {
            'ILLEGAL_TRANSITION' => static fn () => $errors::illegalTransition($i['command'], $i['state']),
            'GUARD_VIOLATION' => static fn () => $errors::guardViolation($i['command'], $i['guard']),
            'INVARIANT_VIOLATION' => static fn () => $errors::invariantViolation($i['command'], $i['boundary'] ?? null, $i['invariant']),
            'SUBJECT_NOT_PRISTINE' => static fn () => $errors::subjectNotPristine($i['subject']),
            'CONCURRENCY_CONFLICT' => static fn () => $errors::concurrencyConflict($i['command'], '/x/1', 3),
            'CONCURRENT_WRITE' => static fn () => $errors::concurrentWrite($i['command'], $i['boundary'], 16),
            'INVALID_ID' => static fn () => isset($i['limit']) ? $errors::idTooLong($i['limit']) : $errors::invalidId(),
            'UNAUTHORIZED', 'NOT_FOUND' => null,
            'BODY_TOO_LARGE' => static fn () => isset($i['limit']) ? $errors::bodyTooLarge() : $errors::eventTooLarge(),
            null => static fn () => new RuntimeException($i['message'], 0, isset($i['cause']) ? new RuntimeException($i['cause']) : null),
        };
        [$status, $body] = $known === null ? ($i['errorCode'] === 'NOT_FOUND' ? $errors::notFound() : $errors::unauthorized()) : $errors::toHttp($known());
        return ['value' => ['status' => $status, 'body' => $body]];
        PHP);
    }

    /** Judges every case inside an app, with its objects and lists kept apart. */
    private function judged(string $name, string $judge): void
    {
        $answers = App::once(App::files('library', App::POSTGRES), App::POSTGRES, <<<PHP
        \$suite = App\\Shared\\EventStore\\Json::decode(\$input);
        return array_map(static function (array \$case) use (\$suite): array {
            \$data = \$suite['data'] ?? [];
            {$judge}
        }, \$suite['cases']);
        PHP, (string) file_get_contents(Vectors::FOLDER . $name . '.json'));
        Vectors::checkAll(Vectors::load($name), $answers);
    }

    // blueprint-test: V.state-machine
    public function testEveryCommandInEveryState(): void
    {
        $suite = Vectors::load('state-machine');
        $answers = self::perModel($suite, $suite['cases'], static function (array $files, array $cases, string $name) use ($suite): array {
            $of = isset($suite['data']['events'][$name]) ? $name : 'library';
            $input = [];
            foreach ($cases as $case) {
                $input[] = [
                    'aggregate' => $case['aggregate'],
                    'class' => Str::studly($case['aggregate']),
                    'decide' => 'decide' . Str::studly($case['command']),
                    'command' => Str::studly($case['command']),
                    'data' => $suite['data']['commands'][$of][$case['command']]['data'] ?? $suite['data']['commands'][$of][$case['command']],
                    'history' => array_map(static fn (string $h): array => $suite['data']['events'][$of][$h], $case['history']),
                ];
            }

            return App::once($files, App::ESDB, <<<'PHP'
            use App\Shared\DomainViolation;
            $answers = [];
            foreach ($input as $i) {
                $folder = dirname(glob(__DIR__ . '/src/*/Domain/' . $i['class'] . '.php')[0]);
                $ns = 'App\\' . basename(dirname($folder)) . '\\Domain\\';
                $state = new ($ns . $i['class'] . 'State')('i1');
                foreach ($i['history'] as $e) {
                    $state->evolve($e['type'], $e['data']);
                }
                try {
                    [$event] = ($ns . $i['class'])::{$i['decide']}($state, new ($ns . 'Command\\' . $i['command'])($i['data']));
                    $state->evolve($event->type, $event->data);
                    $answers[] = ['value' => ['event' => $event->type, 'state' => ($state->status ?? '') === '' ? null : $state->status]];
                } catch (DomainViolation $e) {
                    $answers[] = ['error' => $e->details()['errorCode'], 'message' => $e->getMessage()];
                }
            }

            return $answers;
            PHP, $input);
        });
        Vectors::checkAll($suite, $answers);
    }

    // blueprint-test: V.boundary-check
    public function testTheInstancesOfAnEventAndWhatItBreaks(): void
    {
        $suite = Vectors::load('boundary-check');
        Vectors::checkAll($suite, self::perModel($suite, $suite['cases'], static fn (array $files, array $cases): array => App::once(
            $files,
            App::ESDB,
            self::BOUNDARY . 'return array_map(static fn (array $i): array => ["value" => $judge($i["stored"], $i["append"], $i["bound"] ?? null, $i["allowed"] ?? [])], $input);',
            $cases,
        )));
    }

    // blueprint-test: V.boundary-log-sample
    public function testTheSampledLogsOfABoundary(): void
    {
        $suite = Vectors::load('boundary-log');
        self::boundaryLog(['cases' => array_values(array_filter($suite['cases'], static fn (array $c): bool => in_array($c['id'], $suite['data']['sample'], true)))] + $suite);
    }

    // blueprint-test: V.boundary-log
    #[Group('full')]
    public function testEveryLogOfFourAppends(): void
    {
        self::boundaryLog(Vectors::load('boundary-log'));
    }

    // blueprint-test: V.parse-params
    public function testTheParametersOfARequest(): void
    {
        $suite = Vectors::load('parse-params');
        $input = array_map(static fn (array $c): array => [
            'query' => $c['input']['query'],
            'params' => Queries::params(Schema::fromArray($c['input']['parameters'])),
            'raw' => $c['input']['raw'],
        ], $suite['cases']);
        Vectors::checkAll($suite, App::once(App::files('0008-query-parameters', App::ESDB), App::ESDB, <<<'PHP'
        use App\Shared\Query\BadQuery;
        use App\Shared\Query\QueryEngine;
        use App\Shared\Query\QueryString;
        return array_map(static function (array $i): array {
            try {
                return ['value' => QueryEngine::parseParams(['query' => $i['query'], 'kind' => 'declared', 'params' => $i['params']], QueryString::parse($i['raw']))];
            } catch (BadQuery $e) {
                $e->query = $i['query'];
                $body = $e->body();

                return ['error' => $body['error']] + $body['details'];
            }
        }, $input);
        PHP, $input));
    }

    /** @param array<string, mixed> $suite */
    private static function boundaryLog(array $suite): void
    {
        $answers = self::perModel($suite, $suite['cases'], static fn (array $files, array $cases): array => App::once($files, App::ESDB, self::BOUNDARY . <<<'PHP'
        return array_map(static function (array $i) use ($judge, $input): array {
            $log = [];
            $value = [];
            foreach ($i['appends'] as $name) {
                $broken = array_filter($judge($log, $input['events'][$name]), static fn (array $j): bool => $j['breaks'] !== null);
                if ($broken === []) {
                    $log[] = $input['events'][$name];
                }
                $value[] = array_map(static fn (array $j): string => $j['keys']['email'], array_values($broken));
            }

            return ['value' => $value];
        }, $input['cases']);
        PHP, ['events' => $suite['data']['events'], 'cases' => $cases]));
        Vectors::checkAll($suite, $answers);
    }

    /**
     * Asks the cases of each model in the app of that model, and puts the answers back in order.
     *
     * @param array<string, mixed> $suite
     * @param list<array<string, mixed>> $cases
     * @param \Closure(array<string, string>, list<array<string, mixed>>, string): list<array<string, mixed>> $ask
     * @return list<array<string, mixed>>
     */
    private static function perModel(array $suite, array $cases, \Closure $ask): array
    {
        $answers = [];
        foreach ($suite['data']['models'] as $name => $model) {
            $mine = array_filter($cases, static fn (array $c): bool => $c['input']['model'] === $name);
            if ($mine !== []) {
                $files = App::files($model['example'], App::ESDB, $model['edits'], $model['folder'] ?? 'model');
                $answers += array_combine(array_keys($mine), $ask($files, array_column($mine, 'input'), $name));
            }
        }
        ksort($answers);

        return array_values($answers);
    }
}

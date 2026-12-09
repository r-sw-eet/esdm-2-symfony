<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use PHPUnit\Framework\Assert;

/** The shared vectors of the family: they load strictly, and each failing case is told. */
final class Vectors
{
    public const FOLDER = __DIR__ . '/../family/vectors/';

    private const PAGE = ['error', 'errorCode', 'query', 'parameter'];

    /** What each suite may have in `input` and, besides `value`, in `expect`. */
    public const SHAPES = [
        'arming-id' => [['manager', 'instance', 'timer', 'trigger'], []],
        'boundary-check' => [['model', 'stored', 'append', 'bound', 'allowed'], []],
        'boundary-log' => [['model', 'appends'], []],
        'causation-id' => [['reactor', 'eventId', 'index'], []],
        'check-payload' => [['payload'], ['error', 'path']],
        'classify' => [['source', 'sqlstate', 'store', 'code', 'labels', 'status', 'body', 'failure', 'errorCode', 'message', 'root', 'links'], []],
        'delay' => [['n'], []],
        'distance-m' => [['lat1', 'lng1', 'lat2', 'lng2'], ['tolerance']],
        'door-value' => [['schema', 'value'], ['error', 'path']],
        'error-envelope' => [['errorCode', 'command', 'state', 'guard', 'boundary', 'invariant', 'subject', 'limit', 'message', 'cause'], []],
        'feel' => [['expression', 'fields', 'context'], ['error']],
        'feel-product' => [['expression', 'fields', 'over'], []],
        'hash-chain' => [['id', 'subject', 'type', 'source', 'correlation', 'causation', 'data', 'time'], []],
        'lifecycle' => [['name', 'annotation'], ['error']],
        'list' => [['query', 'rows', 'request'], self::PAGE],
        'list-product' => [['query', 'filter'], []],
        'mapping' => [['mapping', 'event'], ['error']],
        'minted-id-v5' => [['causation'], []],
        'model-gates' => [['example', 'edits', 'strict', 'options'], ['error', 'warning', 'names']],
        'open-value' => [['value'], ['error']],
        'osa-distance' => [['a', 'b', 'max'], []],
        'outbox-id' => [['manager', 'instance', 'trigger', 'index'], []],
        'parse-params' => [['query', 'parameters', 'raw'], self::PAGE],
        'pm-commit-guard' => [['stored', 'guard'], []],
        'pm-schedule' => [['seed'], []],
        'pm-sequence' => [['manager', 'triggers'], []],
        'pm-step' => [['manager', 'record', 'trigger'], []],
        'runner-capture' => [['captures', 'step', 'answer'], []],
        'runner-compare' => [['golden', 'got', 'target'], []],
        'runner-normalize' => [['endpoint', 'sorted', 'captures', 'body'], []],
        'safe-id' => [['id'], ['error']],
        'search' => [['query', 'words', 'filter'], []],
        'search-cases' => [['query', 'rows', 'request'], self::PAGE],
        'signature' => [['kind', 'secret', 'body', 'header'], []],
        'sort-copy' => [['text'], []],
        'state-machine' => [['model', 'aggregate', 'history', 'command'], ['error', 'message']],
        'stem' => [['word'], []],
        'store-time' => [['time'], []],
        'timer-due' => [['from', 'value', 'unit'], []],
        'window' => [['start', 'steps'], []],
        'words' => [['text'], []],
    ];

    /**
     * A suite whose every field the table names; anything else would go unchecked. Objects are arrays here, so an
     * empty object and an empty list are one value.
     *
     * @return array{suite: string, data?: array<string, mixed>, cases: list<array{id: string, input: array<string, mixed>, expect: array<string, mixed>}>}
     */
    public static function load(string $name): array
    {
        $suite = json_decode((string) file_get_contents(self::FOLDER . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
        [$input, $expect] = self::SHAPES[$name];
        $bad = array_diff(array_keys($suite), ['suite', 'function', 'description', 'data', 'cases']);
        foreach ($suite['cases'] as $case) {
            foreach ([[$case, ['id', 'input', 'expect'], ''], [$case['input'], $input, 'input.'], [$case['expect'], ['value', ...$expect], 'expect.']] as [$fields, $known, $at]) {
                foreach (array_diff(array_keys($fields), $known) as $field) {
                    $bad[] = $case['id'] . ': ' . $at . $field;
                }
            }
        }
        Assert::assertSame([], array_values($bad), $name . ' has fields this runner does not know');
        Assert::assertSame($name, $suite['suite']);
        Assert::assertNotEmpty($suite['cases']);

        return $suite;
    }

    /**
     * Asks every case and tells each failure; the answer has the form of `expect`.
     *
     * @param array<string, mixed> $suite
     * @param \Closure(array<string, mixed>, array<string, mixed>): array<string, mixed> $answer takes the input and the case
     */
    public static function check(array $suite, \Closure $answer): void
    {
        $failures = [];
        foreach ($suite['cases'] as $case) {
            try {
                $got = $answer($case['input'], $case);
            } catch (\Throwable $e) {
                $got = ['thrown' => $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()];
            }
            $want = $case['expect'];
            $tolerance = $want['tolerance'] ?? null;
            unset($want['tolerance']);
            if ($tolerance === null || !isset($got['value']) || abs($got['value'] - $want['value']) > $tolerance) {
                array_push($failures, ...self::differs($case['id'], $got, $want));
            }
        }
        self::report($suite['suite'], $failures, count($suite['cases']));
    }

    /**
     * The answers of an app to all cases at once, in the order of the cases.
     *
     * @param array<string, mixed> $suite
     * @param list<array<string, mixed>> $answers
     */
    public static function checkAll(array $suite, array $answers): void
    {
        Assert::assertCount(count($suite['cases']), $answers);
        $at = 0;
        self::check($suite, static function () use ($answers, &$at): array {
            return $answers[$at++];
        });
    }

    /** @param \Closure(array<string, mixed>): mixed $function the value for an input */
    public static function pure(string $name, \Closure $function): void
    {
        self::check(self::load($name), static fn (array $input): array => ['value' => $function($input)]);
    }

    /** @return list<string> */
    public static function differs(string $id, mixed $got, mixed $want): array
    {
        $texts = [self::canonical($got), self::canonical($want)];

        return $texts[0] === $texts[1] ? [] : [sprintf('%s: got %s, want %s', $id, ...$texts)];
    }

    /** @param list<string> $failures */
    public static function report(string $suite, array $failures, int $asked): void
    {
        Assert::assertGreaterThan(0, $asked);
        Assert::assertSame([], array_slice($failures, 0, 60), sprintf('%d of %d of %s failed', count($failures), $asked, $suite));
    }

    /** Equality of JSON values: the order of the fields of an object does not count, 1 and 1.0 are one number. */
    public static function canonical(mixed $value): string
    {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
            }
            ksort($value, SORT_STRING);

            return '{' . implode(',', array_map(static fn (int|string $k, mixed $v): string => self::text((string) $k) . ':' . self::canonical($v), array_keys($value), $value)) . '}';
        }
        if (is_float($value)) {
            return floor($value) === $value && abs($value) < 2 ** 53 ? (string) (int) $value : (string) json_encode($value);
        }

        return self::text($value);
    }

    private static function text(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

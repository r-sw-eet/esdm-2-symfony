<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use App\Shared\EventStore\Json;
use App\Shared\EventStore\Write;
use App\Shared\External\Signature;
use App\Shared\Process\Core;
use App\Shared\Query\QueryEngine;
use App\Shared\Query\Text;
use App\Shared\Subscription\Causation;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\Window;
use App\Shared\Values\Values;
use Esdm\Generator\Conformance\ConformanceRules;
use Esdm\Generator\Model\Lifecycle;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../scripts/ConformanceRules.php';

/** The shared vectors whose function is pure. */
final class PureVectorsTest extends TestCase
{
    public function testTheRunnerKnowsEveryVectorFileAndNoOther(): void
    {
        $files = array_map(static fn (string $f): string => basename($f, '.json'), glob(Vectors::FOLDER . '*.json') ?: []);
        self::assertEqualsCanonicalizing(array_keys(Vectors::SHAPES), $files);
    }

    public function testTheCopiesAreByteEqualToTheFamilyRepository(): void
    {
        $family = dirname(__DIR__, 3) . '/esdm-extensions/';
        if (!is_dir($family . 'blueprint/vectors')) {
            self::markTestSkipped('the family repository is not beside this one');
        }
        $bad = [];
        foreach (['vectors' => 'blueprint/vectors', 'examples' => 'examples'] as $ours => $theirs) {
            $root = __DIR__ . '/../family/' . $ours . '/';
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr($file->getPathname(), strlen($root));
                if (@file_get_contents($family . $theirs . '/' . $path) !== file_get_contents($file->getPathname())) {
                    $bad[] = $ours . '/' . $path;
                }
            }
        }
        self::assertSame([], $bad);
    }

    // blueprint-test: V.causation-id
    public function testCausationId(): void
    {
        Vectors::pure('causation-id', static fn (array $i): string => Causation::causationId($i['reactor'], $i['eventId'], $i['index']));
    }

    // blueprint-test: V.minted-id-v5
    public function testMintedId(): void
    {
        Vectors::pure('minted-id-v5', static fn (array $i): string => Causation::mintedId($i['causation']));
    }

    // blueprint-test: V.outbox-id
    public function testOutboxId(): void
    {
        Vectors::pure('outbox-id', static fn (array $i): string => Core::outboxId($i['manager'], $i['instance'], $i['trigger'], $i['index']));
    }

    // blueprint-test: V.timer-due
    public function testTimerDue(): void
    {
        Vectors::pure('timer-due', static fn (array $i): string => Core::stamp(Core::addTime(new \DateTimeImmutable($i['from']), $i['value'], $i['unit'])));
    }

    // blueprint-test: V.words
    public function testWords(): void
    {
        Vectors::pure('words', static fn (array $i): array => Text::words($i['text']));
    }

    // blueprint-test: V.sort-copy
    public function testSortCopy(): void
    {
        Vectors::pure('sort-copy', static fn (array $i): string => Text::sortCopy($i['text']));
    }

    // blueprint-test: V.stem
    public function testStem(): void
    {
        Vectors::pure('stem', static fn (array $i): string => Text::stem($i['word']));
    }

    // blueprint-test: V.osa-distance
    public function testOsaDistance(): void
    {
        Vectors::pure('osa-distance', static function (array $i): ?int {
            $distance = Text::osaDistance($i['a'], $i['b']);
            self::assertSame($distance <= $i['max'], Text::within($i['a'], $i['b'], $i['max']), 'the short cut and the distance disagree');

            return $distance > $i['max'] ? null : $distance;
        });
    }

    // blueprint-test: V.distance-m
    public function testDistanceInMeters(): void
    {
        Vectors::pure('distance-m', static fn (array $i): int => QueryEngine::distanceM($i['lat1'], $i['lng1'], $i['lat2'], $i['lng2']));
    }

    // blueprint-test: V.delay
    public function testDelay(): void
    {
        Vectors::pure('delay', static fn (array $i): int => Failure::delay($i['n']));
    }

    // blueprint-test: V.arming-id
    public function testArmingId(): void
    {
        Vectors::pure('arming-id', static fn (array $i): string => Core::armingId($i['manager'], $i['instance'], $i['timer'], (string) $i['trigger']));
    }

    // blueprint-test: V.door-value
    public function testTheValueOfAFieldFromOutside(): void
    {
        self::values('door-value', static function (array $i): array {
            $issues = [];
            $value = Values::judge((array) $i['schema'], $i['value'], [], $issues);

            return $issues === [] ? ['value' => $value] : ['error' => 'INVALID_INPUT', 'path' => $issues[0]['path']];
        });
    }

    // blueprint-test: V.open-value
    public function testAnOpenValueOfACommand(): void
    {
        self::values('open-value', static fn (array $i): array => Values::unkept($i['value']) === null ? ['value' => 'kept'] : ['error' => 'INVALID_INPUT']);
    }

    /**
     * Objects and lists stay apart, in the question and in the answer.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $answer
     */
    private static function values(string $name, \Closure $answer): void
    {
        $suite = (array) Json::decode((string) file_get_contents(Vectors::FOLDER . $name . '.json'));
        Vectors::load($name);
        Vectors::check($suite, $answer);
    }

    // blueprint-test: V.window
    public function testWindow(): void
    {
        Vectors::pure('window', static function (array $i): array {
            $window = new Window($i['start']);
            $tickets = [];
            $value = [];
            foreach ($i['steps'] as $step) {
                if (isset($step['admit'])) {
                    $tickets[$step['admit']] = $window->admit($step['admit']);
                } else {
                    $window->done($tickets[$step['done']]);
                }
                $value[] = $window->savable();
            }

            return $value;
        });
    }

    // blueprint-test: V.signature
    public function testSignature(): void
    {
        Vectors::pure('signature', static function (array $i): bool {
            putenv('VECTOR_SECRET=' . $i['secret']);
            try {
                return Signature::signatureOk($i['kind'], 'VECTOR_SECRET', $i['header'], $i['body']);
            } finally {
                putenv('VECTOR_SECRET');
            }
        });
    }

    // blueprint-test: V.lifecycle
    public function testLifecycle(): void
    {
        Vectors::check(Vectors::load('lifecycle'), static function (array $i): array {
            try {
                return ['value' => Lifecycle::fromName($i['name'], $i['annotation'])->value];
            } catch (\InvalidArgumentException $e) {
                return str_contains($e->getMessage(), 'is not a valid lifecycle') ? ['error' => 'LIFECYCLE'] : throw $e;
            }
        });
    }

    // blueprint-test: V.runner-capture
    public function testRunnerCapture(): void
    {
        self::runner('runner-capture', static fn (\stdClass $i): array => ConformanceRules::capture((array) $i->captures, (array) $i->step, $i->answer));
    }

    // blueprint-test: V.runner-normalize
    public function testRunnerNormalize(): void
    {
        self::runner('runner-normalize', static fn (\stdClass $i): mixed => ConformanceRules::normalize($i->endpoint, $i->sorted, (array) $i->captures, $i->body));
    }

    // blueprint-test: V.runner-compare
    public function testRunnerCompare(): void
    {
        $registry = Vectors::load('runner-compare')['data']['registry'];
        self::runner('runner-compare', static fn (\stdClass $i): array => ConformanceRules::compare($i->golden, $i->got, $registry, $i->target));
    }

    /** The cases with their objects as objects, so an empty one stays apart from an empty list. */
    private static function runner(string $name, \Closure $function): void
    {
        $raw = json_decode((string) file_get_contents(Vectors::FOLDER . $name . '.json'), false, 512, JSON_THROW_ON_ERROR);
        $inputs = array_column($raw->cases, null, 'id');
        Vectors::check(Vectors::load($name), static function (array $i, array $case) use ($function, $inputs): array {
            $value = json_decode(json_encode($function($inputs[$case['id']]->input), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $want = $inputs[$case['id']]->expect->value;
            self::assertSame(ConformanceRules::canonical($value === [] && $want == new \stdClass() ? $want : $value), ConformanceRules::canonical($want), $case['id']);

            return $case['expect'];
        });
    }
}

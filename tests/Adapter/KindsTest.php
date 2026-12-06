<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use PHPUnit\Framework\TestCase;

/**
 * The kinds of the runtime's types (blueprint section 0): a record (data only, every field given to
 * the constructor and public) is a `final readonly class`, a contract an interface, and nothing
 * inherits beyond one level, and only an error does.
 */
final class KindsTest extends TestCase
{
    /** Catches a data-only type declared as a mutable class, or a class that extends a non-error. */
    public function testRecordsAreReadonlyAndOnlyErrorsInherit(): void
    {
        $records = [];
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/runtime', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents((string) $file);
            if (preg_match('/^(final )?(readonly )?(abstract )?class (\w+)( extends ([\\\\\w]+))?/m', $source, $m) !== 1) {
                continue;
            }
            $checked++;
            $name = $m[4];
            if (($m[6] ?? '') !== '') {
                self::assertMatchesRegularExpression('/(Exception|Error|Failure|Throwable)$|^\\\\?(RuntimeException|DomainException|InvalidArgumentException|LogicException)$|AbstractController$|^Command$/', $m[6], $name . ' extends ' . $m[6]);
            }
            if (self::isRecord($source)) {
                $records[] = $name;
                self::assertSame('readonly ', $m[2], $name . ' holds data only: a record is a final readonly class');
            }
        }
        self::assertGreaterThan(50, $checked);
        foreach (['StoredEvent', 'DomainEvent', 'BoundaryCondition', 'SlimCandidate'] as $record) {
            self::assertContains($record, $records);
        }
    }

    /** Every field promoted and public, no other field: data only. */
    private static function isRecord(string $source): bool
    {
        if (preg_match('/function __construct\(([^)]*)\)/s', $source, $ctor) !== 1 || trim($ctor[1]) === '') {
            return false;
        }
        $params = preg_split('/,\s*(?=(public|private|protected)\b|\?|[\\\\\w]+ \$)/', trim($ctor[1])) ?: [];
        foreach (array_filter($params, static fn (string $p): bool => trim($p) !== '') as $param) {
            if (preg_match('/^\s*public\b/', $param) !== 1) {
                return false;
            }
        }

        // no field beside the promoted ones
        return preg_match('/^\s*(public|private|protected)( static| readonly)* [?\\\\\w|]+ \$\w+( =[^;\n]*)?;/m', $source) !== 1;
    }

    /** Catches a closed set kept as loose text constants, where a typo is one more case nobody handles. */
    public function testChoicesAreEnums(): void
    {
        $cases = static fn (string $enum): array => array_map(static fn (\UnitEnum $c): string => $c instanceof \BackedEnum ? (string) $c->value : $c->name, $enum::cases());
        self::assertTrue(enum_exists(\App\Shared\Subscription\FailureKind::class));
        self::assertSame(['transient', 'refusal', 'misconfigured', 'fatal'], $cases(\App\Shared\Subscription\FailureKind::class));
        self::assertTrue(enum_exists(\App\Shared\Subscription\SubscriptionState::class));
        self::assertSame(['running', 'retrying', 'halted'], $cases(\App\Shared\Subscription\SubscriptionState::class));
        self::assertSame(\App\Shared\Subscription\FailureKind::class, (string) (new \ReflectionMethod(\App\Shared\Subscription\Failure::class, 'classify'))->getReturnType());
        self::assertSame(\App\Shared\Subscription\FailureKind::Transient, \App\Shared\Subscription\Failure::classify(new \App\Shared\Subscription\TransientFailure('lost a race')));
    }
}

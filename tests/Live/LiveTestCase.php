<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\TestCase;

/** A test that runs a generated app on empty real stores of its own. */
abstract class LiveTestCase extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function targets(): array
    {
        return array_combine(App::TARGETS, array_map(static fn (string $target): array => [$target], App::TARGETS));
    }

    /**
     * @param \Closure(App): void $test
     * @param list<array{file: string, from?: ?string, to?: string, drop?: bool}> $edits
     * @param string|null $model a model in YAML in place of an example
     * @param array<string, string> $files more files, or other ones
     */
    protected static function withApp(string $target, \Closure $test, string $example = 'library', array $edits = [], ?string $model = null, array $files = []): void
    {
        $files += $model === null ? App::files($example, $target, $edits) : App::ofModel($model, $target);
        $stores = Stores::fresh($target);
        $app = App::write($files, $target, $stores->env);
        try {
            $test($app);
        } finally {
            $app->delete();
            $stores->drop();
        }
    }

    /**
     * Runs a body in the app with the functions of the kit at hand.
     *
     * @param list<array{file: string, from?: ?string, to?: string, drop?: bool}> $edits
     * @param array<string, string> $files
     */
    protected static function inApp(string $target, string $body, mixed $input = null, string $example = 'library', array $edits = [], ?string $model = null, array $files = []): mixed
    {
        $got = null;
        self::withApp($target, static function (App $app) use ($body, $input, &$got): void {
            $got = $app->ask(self::KIT . $body, $input);
        }, $example, $edits, $model, $files);

        return $got;
    }

    protected const KIT = <<<'PHP'
    use App\Shared\EventStore\StoredEvent;
    use App\Shared\Subscription\Failure;
    use App\Shared\Subscription\FailureKind;
    use App\Shared\Subscription\Registry;
    use App\Shared\Subscription\StoreFailure;
    use Kit\Proxy;
    use Kit\Wire;
    use const Kit\END;
    use const Kit\SUBSCRIPTION;
    use const Kit\VERIFIED;
    use function Kit\{advance, after, answerRead, append, asked, before, beside, boot, change, database, env, events, failMongo, feed, feed3, fill, freePort, get, handOver, heal, judge, logged, note, noted, nth, ops, post, prepare, reads, refusal, rows, sent, settled, sql, standIn, started, status, stop, store, stored, storeEvent, subscribe, tables, together, until, untilState, watchReads, wired};

    PHP;

    /** An error nobody can read. */
    protected const UNREADABLE = <<<'PHP'
    $unreadable = static fn (): Throwable => new class extends Exception {
        public function __construct()
        {
            parent::__construct();
            $this->message = new class {
                public function __toString(): string
                {
                    throw new LogicException('no reading');
                }
            };
        }
    };

    PHP;
}

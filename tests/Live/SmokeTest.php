<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The whole app on both targets: commands, projections, policies, process managers and their timers. */
final class SmokeTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function targets(): array
    {
        return array_combine(App::TARGETS, array_map(static fn (string $t): array => [$t], App::TARGETS));
    }

    #[DataProvider('targets')]
    public function testALoanThatIsDueIsRemindedAndOverdue(string $target): void
    {
        $files = App::files('library', $target);
        $stores = Stores::fresh($target);
        $app = App::write($files, $target, $stores->env);
        $worker = $app->worker();
        try {
            $got = $app->ask(<<<'PHP'
            use function Kit\env;
            use function Kit\get;
            use function Kit\post;
            use function Kit\until;
            env('DEV_CONSOLE', 'true');
            until(static fn (): bool => is_file(getenv('OPS_HEARTBEAT')));
            $loan = post('/circulation/open-loan', ['copyId' => 'c1', 'readerId' => 'r1', 'email' => 'r1@example.org', 'title' => 'T', 'remindAt' => '2020-01-01T00:00:00.000Z', 'dueAt' => '2020-02-01T00:00:00.000Z']);
            $events = static fn (): array => get('/_dev/events')['body'];
            $told = static fn (): array => ['loan' => $loan, 'events' => $events(), 'loans' => get('/circulation/list-loans')['body'], 'health' => get('/health')['body']];
            try {
                until(static fn (): bool => str_contains(json_encode($events()), 'overdue') && str_contains(json_encode(get('/circulation/list-loans')['body']), 'c1'));
            } catch (\RuntimeException $e) {
                return ['failed' => $e->getMessage()] + $told();
            }
            return $told();
            PHP);
            self::assertArrayNotHasKey('failed', $got, json_encode($got, JSON_PRETTY_PRINT) . $worker->log());
            self::assertSame('OK', $got['health']['status']['subscriptions'], $worker->log());
        } finally {
            $code = $worker->stop();
            $app->delete();
            $stores->drop();
        }
        self::assertSame(0, $code);
    }

    /** A test that forgets its receiver meets a closed port, never the provider of the wiring file. */
    public function testNoAppOfATestKnowsARealProvider(): void
    {
        foreach (App::TARGETS as $target) {
            foreach (['library' => ['MAILER_BASE_URL'], '0010-external-systems' => ['POSTBOX_BASE_URL', 'PSP_BASE_URL']] as $example => $names) {
                $app = App::write(App::files($example, $target), $target);
                exec('rm -rf ' . escapeshellarg($app->dir));
                self::assertEquals(array_fill_keys($names, 'http://127.0.0.1:1'), array_intersect_key($app->env, array_flip($names)), $example);
            }
        }
    }
}

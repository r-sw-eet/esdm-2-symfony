<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Ops\Health;
use App\Shared\Process\ProcessRunner;
use App\Shared\Subscription\Failure;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The one health answer of both targets (1002 section 3): built from the stored statuses and process
 * instances only, so the api says what the worker wrote, and every entry in one shape.
 */
final class HealthRouteTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function stored(string $id, string $state, array $extra = []): array
    {
        return $extra + ['id' => $id, 'state' => $state, 'event' => null, 'error' => null, 'attempts' => 0, 'since' => '2026-11-30T10:00:00.000Z'];
    }

    public function testBothTargetsServeTheRoutesFromTheSameRuntime(): void
    {
        $runtime = (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Shared/Ops/HealthController.php');
        foreach (['pg', 'esdb'] as $target) {
            self::assertSame($runtime, Fixtures::files('library', $target)['src/Shared/Ops/HealthController.php'], $target);
        }
    }

    /** Catches a health list without the process managers' feeds (1001 section 4): they are subscriptions too. */
    public function testHealthListsEverySubscriptionOfTheModel(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $files = Fixtures::files('library', $target);
            $wiring = \Symfony\Component\Yaml\Yaml::parse(str_replace('!php/const ', '', $files['config/services.yaml']))['services'];
            $listed = $wiring['App\\Shared\\Ops\\StatusBoard']['arguments']['$subscriptions'];
            self::assertContains('pm_loan_watch_1', $listed, $target);
            self::assertContains('handler_send_loan_reminder_1', $listed, $target);
            self::assertContains('policy_block_on_fee_1', $listed, $target);
            self::assertContains('fines_1', $listed, $target);
        }
    }

    /** Catches a health answer without the five status keys, or one that reads OK while a subscription is halted. */
    public function testAHaltIsHaltedInTheStatusAndListedWithItsEvent(): void
    {
        $halted = self::stored('fines_1', 'halted', ['event' => ['id' => '41', 'type' => 'library.fine.fine-charged'], 'error' => 'boom', 'attempts' => 3]);
        $report = Health::report(['eventStore' => 'OK', 'readStore' => 'OK'], [self::stored('catalog_1', 'running'), $halted], []);

        self::assertSame(['httpApi', 'eventStore', 'readStore', 'subscriptions', 'processes'], array_keys($report['status']));
        self::assertSame('HALTED', $report['status']['subscriptions']);
        self::assertSame('OK', $report['status']['processes']);
        self::assertSame([Health::entry($halted)], $report['haltedSubscriptions']);
        self::assertSame(['id', 'state', 'event', 'error', 'attempts', 'since'], array_keys($report['haltedSubscriptions'][0]));
        self::assertSame(['id' => 'fines_1', 'state' => 'halted', 'event' => ['id' => '41', 'type' => 'library.fine.fine-charged'], 'error' => 'boom', 'attempts' => 3, 'since' => '2026-11-30T10:00:00.000Z'], $report['haltedSubscriptions'][0]);
    }

    /** Catches a store that stays unreachable for minutes while health says OK (1002 section 10). */
    public function testARetryThatLastsIsDegraded(): void
    {
        $since = '2026-11-30T10:00:00.000Z';
        $retrying = self::stored('loans_1', 'retrying', ['event' => ['id' => '7', 'type' => 'read-after'], 'error' => 'connection refused', 'transientSince' => $since]);
        $now = (float) strtotime($since) * 1000;

        self::assertSame('OK', Health::report([], [$retrying], [], $now + Failure::DEGRADED_AFTER_MS - 1)['status']['subscriptions']);
        $report = Health::report([], [$retrying], [], $now + Failure::DEGRADED_AFTER_MS);
        self::assertSame('DEGRADED', $report['status']['subscriptions']);
        self::assertSame([['id' => 'loans_1', 'since' => $since, 'error' => 'connection refused']], $report['degraded']);
    }

    /** Catches a halted process entry out of the 1002 section 3 shape: command is the outbox entry, id and type. */
    public function testAHaltedInstanceIsListedInTheSharedShape(): void
    {
        $instance = [
            'key' => 'loan-1', 'halted' => true, 'outbox' => [['id' => 'loan-watch:loan-1:9:0', 'command' => 'charge-fine', 'data' => []]],
            'haltedBy' => ['step' => 'command:loan-watch:loan-1:9:0', 'command' => 'loan-watch:loan-1:9:0', 'error' => 'refused', 'attempts' => 3, 'since' => '2026-11-30T10:00:00.000Z'],
        ];
        $entry = ProcessRunner::haltedEntry('loan-watch', $instance);
        self::assertSame([
            'id' => 'pm_loan_watch_1', 'instance' => 'loan-1', 'command' => ['id' => 'loan-watch:loan-1:9:0', 'type' => 'charge-fine'],
            'error' => 'refused', 'attempts' => 3, 'since' => '2026-11-30T10:00:00.000Z',
        ], $entry);

        // halted on an event coming in: command null, and the event named
        $onEvent = ProcessRunner::haltedEntry('loan-watch', [
            'key' => 'loan-3', 'halted' => true, 'outbox' => [], 'inbox' => [['position' => 12, 'type' => 'library.loan.loan-opened', 'name' => 'opened', 'data' => [], 'time' => '']],
            'haltedBy' => ['step' => 'event:12', 'error' => 'undecodable', 'attempts' => 3, 'since' => '2026-11-30T10:00:00.000Z'],
        ]);
        self::assertSame(['id', 'instance', 'command', 'error', 'attempts', 'since', 'event'], array_keys($onEvent));
        self::assertNull($onEvent['command']);
        self::assertSame(['id' => '12', 'type' => 'library.loan.loan-opened'], $onEvent['event']);

        // a document of an older generator knew only that it halted: its head entry, unknown, 3 attempts
        $older = ProcessRunner::haltedEntry('loan-watch', ['key' => 'loan-2', 'halted' => true, 'outbox' => [['id' => 'c-1', 'command' => 'charge-fine', 'data' => []]]]);
        self::assertSame(['id' => 'c-1', 'type' => 'charge-fine'], $older['command']);
        self::assertSame('unknown', $older['error']);
        self::assertSame(3, $older['attempts']);
        self::assertIsString($older['since']);

        $report = Health::report([], [], [$entry]);
        self::assertSame('HALTED', $report['status']['processes']);
        self::assertSame([$entry], $report['haltedProcesses']);
    }

    /** Catches a read store that cannot answer read as all clear. */
    public function testAStatusTheStoreCannotGiveIsAnError(): void
    {
        $report = Health::report(['readStore' => 'ERROR'], null, null);
        self::assertSame('ERROR', $report['status']['subscriptions']);
        self::assertSame('ERROR', $report['status']['processes']);
    }
}

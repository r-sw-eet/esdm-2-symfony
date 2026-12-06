<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Lint;

use Esdm\Generator\Lint\StateMachineRules;
use Esdm\Generator\Model\Admit;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Schema;
use Esdm\Generator\Model\State;
use Esdm\Generator\Model\StateMachine;
use Esdm\Generator\Model\Transition;
use PHPUnit\Framework\TestCase;

/** 0001 "esdm lint rules this enables": the generator-side rule set over a resolved state machine (nimbus stateMachineLint_test). */
final class StateMachineLintTest extends TestCase
{
    /**
     * @param list<string> $events
     * @param list<string> $commands
     */
    private static function aggregate(array $events, array $commands): Aggregate
    {
        $schema = new Schema([]);
        $aggregate = new Aggregate('task', 'd', 'ctx', 'id', $schema);
        $aggregate->events = array_map(static fn (string $e): Event => new Event($e, 'd', 'ctx', 'task', $schema, Lifecycle::Create, 'ctx.task.' . $e), $events);
        $aggregate->commands = array_map(static fn (string $c): Command => new Command($c, 'd', 'ctx', 'task', $schema, [], Lifecycle::fromName($c, null)), $commands);

        return $aggregate;
    }

    /**
     * @param list<State>|null $states
     * @param list<Transition>|null $transitions
     * @param list<Admit>|null $admits
     */
    private static function machine(?string $initial = null, ?array $states = null, ?array $transitions = null, ?array $admits = null): StateMachine
    {
        return new StateMachine(
            'ctx',
            'task',
            $initial ?? 'open',
            $states ?? [new State('open', false), new State('done', true)],
            $transitions ?? [new Transition('task-added', 'open'), new Transition('task-done', 'done')],
            $admits ?? [new Admit('do-task', ['open'], null), new Admit('end-task', ['open'], null)],
        );
    }

    /** @return list<string> */
    private static function codes(Aggregate $aggregate, StateMachine $machine): array
    {
        return array_map(static fn (string $e): string => explode(' ', $e)[0], StateMachineRules::errors($aggregate, $machine));
    }

    public function testAWellFormedMachineCarriesNoError(): void
    {
        self::assertSame([], StateMachineRules::errors(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), self::machine()));
    }

    public function testATransitionOnAnEventTheAggregateDoesNotEmitIsAnError(): void
    {
        $m = self::machine(transitions: [new Transition('task-added', 'open'), new Transition('nope', 'done')]);
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added'], ['do-task', 'end-task']), $m));
    }

    public function testAnAdmitForACommandThatDoesNotExistIsAnError(): void
    {
        $m = self::machine(admits: [new Admit('do-task', ['open'], null), new Admit('ghost', ['open'], null)]);
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), $m));
    }

    public function testAToOrFromThatNamesNoDeclaredStateIsAnError(): void
    {
        $to = self::machine(transitions: [new Transition('task-added', 'nowhere'), new Transition('task-done', 'done')]);
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), $to));
        $from = self::machine(admits: [new Admit('do-task', ['ghost'], null), new Admit('end-task', ['open'], null)]);
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), $from));
    }

    public function testInitialOutsideTheStatesIsAnError(): void
    {
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), self::machine('ghost')));
    }

    public function testATransitionWithAFinalSourceIsAnError(): void
    {
        $m = self::machine(
            states: [new State('open', false), new State('done', true), new State('archived', false)],
            transitions: [new Transition('task-added', 'open'), new Transition('task-done', 'done'), new Transition('task-archived', 'archived')],
            admits: [new Admit('do-task', ['open'], null), new Admit('archive-task', ['done'], null)],
        );
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done', 'task-archived'], ['do-task', 'archive-task']), $m));
    }

    public function testAnUnreachableNonInitialStateIsAnError(): void
    {
        $m = self::machine(states: [new State('open', false), new State('done', true), new State('island', false)]);
        self::assertSame(['0001'], self::codes(self::aggregate(['task-added', 'task-done'], ['do-task', 'end-task']), $m));
    }

    public function testCoverageAnEmittedEventMissingFromTransitionsWarns(): void
    {
        $aggregate = self::aggregate(['task-added', 'task-done'], []);
        $aggregate->commands = [new Command('do-task', 'd', 'ctx', 'task', new Schema([]), ['task-done'], Lifecycle::Mutate), new Command('end-task', 'd', 'ctx', 'task', new Schema([]), [], Lifecycle::Mutate)];
        $m = self::machine(transitions: [new Transition('task-added', 'open')]);
        $errors = StateMachineRules::errors($aggregate, $m);
        self::assertCount(2, $errors, 'done is unreachable, and task-done appears in no transition');
        self::assertStringStartsWith('0001 warning', $errors[1]);
    }

    public function testDeterminismTwoUnconditionalTransitionsIntoTheSameStateWarn(): void
    {
        $m = self::machine(transitions: [new Transition('task-added', 'open'), new Transition('task-done', 'done'), new Transition('task-finished', 'done')]);
        $errors = StateMachineRules::errors(self::aggregate(['task-added', 'task-done', 'task-finished'], ['do-task', 'end-task']), $m);
        self::assertSame(['0001 warning task.task: 2 unconditional transitions target "done"'], $errors);
    }

    /** Catches a generate that writes an app from a machine the rules refuse. */
    public function testEveryFamilyExampleMachinePassesTheErrorRules(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['commerce', 'directory', 'external-systems', 'factory', 'library', 'manufacturing', 'orders', 'search', 'todo', 'trials', 'users'] as $app) {
            $model = (new \Esdm\Generator\Model\ModelFactory())->create((new \Esdm\Generator\Model\DocumentLoader())->loadDirectory($root . '/examples/' . $app . '/model'));
            foreach ($model->aggregates() as $aggregate) {
                if ($aggregate->stateMachine !== null) {
                    $errors = array_filter(StateMachineRules::errors($aggregate, $aggregate->stateMachine), static fn (string $e): bool => str_starts_with($e, '0001 error'));
                    self::assertSame([], array_values($errors), $app);
                }
            }
        }
    }
}

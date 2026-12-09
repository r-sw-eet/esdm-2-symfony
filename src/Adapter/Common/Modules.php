<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Adapter\Symfony\StoreSeam;
use Esdm\Generator\Adapter\Symfony\SymfonyAdapter;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Support\Str;
use Esdm\Generator\Support\Version;

/**
 * Writes `modules.json` beside the compose file: which generated files hold each module of the 1001
 * map, the symbol of every function in it, and the operator-visible names (1001 section 5).
 */
final class Modules
{
    public const FORMAT = 'esdm-extensions.io/modules/v1';

    /** Fixed modules: the files that hold them (patterns over app-relative paths) and their functions. */
    private const FIXED = [
        'store' => [
            'files' => ['#^src/Shared/EventStore/(EventStore|EventStream|StoreConnection|DeadlineConnection|SqlFailure|Exchange|Schema|HashChain|Sql|PooledSql|ExecutorSql|StoreClient|StoreServer|StoreServerCommand|AppendQueue)\.php$#'],
            'functions' => ['load', 'append', 'observe', 'head', 'query', 'probe', 'recent', 'classify'],
        ],
        'write' => [
            'files' => ['#^src/Shared/EventStore/(Write|EventSchema|EventTooLarge|SchemaMismatch|Fields|Json)\.php$#', '#^src/Shared/Command/.+\.php$#'],
            'functions' => ['create', 'mutate', 'mutate_checked', 'backoff', 'assert_safe_id', 'minted_id', 'replayed'],
        ],
        'errors' => [
            'files' => ['#^src/Shared/(Errors|[A-Za-z]+Violation|IllegalTransition|SubjectNotPristine|MalformedSubject|InvalidId)\.php$#', '#^src/Shared/Http/InvalidInput\.php$#'],
            'functions' => ['subject_not_pristine', 'concurrency_conflict', 'concurrent_write', 'illegal_transition', 'guard_violation', 'invariant_violation', 'invalid_id', 'invalid_input', 'is_transient', 'is_refusal', 'is_misconfigured', 'to_http'],
        ],
        'failure' => [
            'files' => ['#^src/Shared/Subscription/(Failure|FailureKind|StoreFailure|TlsHandshake|TransientFailure|Runner)\.php$#'],
            'functions' => ['classify', 'delay', 'handle_or_halt', 'value_or_halt', 'read_or_halt'],
        ],
        'registry' => [
            'files' => ['#^src/Shared/Subscription/(Registry|MongoSubscriptions|SubscriptionState)\.php$#', '#^src/Shared/Ops/StatusBoard\.php$#', '#^src/Shared/Process/Instances\.php$#'],
            'functions' => ['register', 'retrying', 'passed', 'failed', 'halt', 'halt_process', 'retry', 'skip', 'statuses', 'halted', 'halted_processes', 'degraded'],
        ],
        'cursor' => [
            'files' => ['#^src/Shared/Subscription/MongoSubscriptions\.php$#'],
            'functions' => ['load', 'save', 'ensure', 'carry_over'],
        ],
        'subscription' => [
            'files' => ['#^src/Shared/Subscription/(Runner|Subscription|Progress|Window|Pool|Feed|Job|Again)\.php$#', '#^src/Shared/Console/ObserveCommand\.php$#'],
            'functions' => ['run', 'window.admit', 'window.done', 'lanes.queue'],
        ],
        'reaction' => [
            'files' => ['#^src/Shared/Subscription/Causation\.php$#'],
            'functions' => ['causation_id', 'minted_id'],
        ],
        'process' => [
            'files' => ['#^src/Shared/Process/.+\.php$#', '#^src/Process/.+\.php$#'],
            'functions' => ['key', 'on_event', 'on_timer', 'outbox_id', 'handle', 'commit', 'dispatch', 'tick', 'park', 'retry_instance', 'skip_instance', 'halted_instances'],
        ],
        'rows' => [
            'files' => ['#^src/Shared/Rows/.+\.php$#'],
            'functions' => ['upsert', 'delete', 'find', 'page', 'distinct', 'candidates', 'ensure_indexes'],
        ],
        'query' => [
            'files' => ['#^src/Shared/Query/(QueryEngine|QueryString|Text|BadQuery|Vocabulary)\.php$#', '#^src/[A-Za-z]+/Query/.+\.php$#'],
            'functions' => ['parse_params', 'run', 'reindex', 'words', 'sort_copy', 'stem', 'osa_distance', 'distance_m'],
        ],
        'boundary' => [
            'files' => ['#^src/[A-Za-z]+/Boundary/.+\.php$#', '#^src/Shared/Boundary/Boundaries\.php$#', '#^src/Shared/EventStore/(BoundaryCondition|EventStore)\.php$#'],
            'functions' => ['plan', 'check', 'guard', 'refuse'],
        ],
        'app' => [
            'files' => ['#^src/Shared/Ops/.+\.php$#', '#^src/Shared/Console/.+\.php$#', '#^src/Dev/.+\.php$#', '#^src/(Shared/)?External/.+\.php$#', '#^bin/(role|ops)$#', '#^compose\.yaml$#'],
            'functions' => ['main', 'probe_stores', 'health', 'health_subscriptions', 'dev_catalog', 'dev_bpmn', 'dev_events', 'ops_status', 'ops_retry', 'ops_skip', 'ops_retry_instance', 'ops_skip_instance', 'send', 'run_effects', 'signature_ok', 'fingerprint', 'seen', 'remember'],
        ],
    ];

    /** Functions required only when the model has the concern (1001 section 5.2). */
    private const CONCERNS = [
        'boundary' => ['store.query', 'write.mutate_checked', 'errors.concurrent_write', 'errors.invariant_violation', 'boundary.*'],
        'process' => ['process.*'],
        'external' => ['app.send', 'app.run_effects', 'app.signature_ok', 'app.fingerprint', 'app.seen', 'app.remember'],
        'search' => ['rows.candidates', 'query.stem', 'query.osa_distance', 'query.distance_m'],
    ];

    /**
     * @param list<array{id: string, kind: string, item: string, start: string}> $subscriptions
     * @param list<string> $handlers the outbound event handlers (0010) the app runs
     */
    public static function emit(GeneratedProject $project, StoreSeam $seam, Model $model, array $subscriptions, array $handlers): void
    {
        $paths = array_keys($project->files());
        $paths[] = 'modules.json';
        $concerns = [
            'boundary' => $model->boundaries !== [],
            'process' => $model->processManagers !== [],
            'external' => $model->externalSystems['catalog'] !== [],
            'search' => false,
        ];
        $aggregates = [];
        $readModels = [];
        $modules = [];
        foreach (self::FIXED as $id => $module) {
            $modules[$id] = ['patterns' => $module['files'], 'functions' => $module['functions']];
        }
        foreach ($model->boundedContexts as $context) {
            $ctx = Str::studly($context->name);
            foreach ($context->aggregates as $aggregate) {
                $agg = Str::studly($aggregate->name);
                $commands = array_map(static fn ($c): string => $c->name, $aggregate->commands);
                $aggregates[] = ['name' => $aggregate->name, 'commands' => $commands];
                $functions = ['evolve', 'fold', 'admit', 'subject'];
                foreach ($commands as $command) {
                    $functions[] = 'decide_' . self::snake($command);
                    $functions[] = 'run_' . self::snake($command);
                }
                $modules['aggregate.' . $aggregate->name] = [
                    'patterns' => ['#^src/' . $ctx . '/(Domain/' . $agg . '(State)?|Application/' . $agg . 'Service)\.php$#'],
                    'functions' => $functions,
                ];
            }
            foreach ($context->readModels as $readModel) {
                $search = $readModel->paradigm === 'search-index';
                $concerns['search'] = $concerns['search'] || $search;
                $readModels[] = ['name' => $readModel->name, 'search' => $search];
                $modules['projection.' . $readModel->name] = [
                    'patterns' => ['#^src/' . $ctx . '/ReadModel/' . Str::studly($readModel->name) . 'Projector\.php$#'],
                    'functions' => ['key_' . self::snake($readModel->name), 'project_' . self::snake($readModel->name)],
                ];
            }
        }
        $policies = [];
        foreach ($subscriptions as $subscription) {
            if ($subscription['kind'] === 'policy') {
                $policies[] = $subscription['item'];
            }
        }
        foreach ($model->policies as $policy) {
            if (in_array($policy->name, $policies, true)) {
                $modules['policy.' . $policy->name] = [
                    'patterns' => ['#^src/' . Str::studly(SymfonyAdapter::policyContext($policy)) . '/Policy/' . Str::studly($policy->name) . 'Policy\.php$#'],
                    'functions' => ['key_' . self::snake($policy->name), 'on_' . self::snake($policy->name)],
                ];
            }
        }

        $out = [];
        foreach ($modules as $id => $module) {
            $files = array_values(array_filter($paths, static function (string $path) use ($module): bool {
                foreach ($module['patterns'] as $pattern) {
                    if (preg_match($pattern, $path) === 1) {
                        return true;
                    }
                }

                return false;
            }));
            sort($files);
            $functions = [];
            foreach ($module['functions'] as $neutral) {
                if (self::required($id, $neutral, $concerns)) {
                    $functions[$neutral] = self::symbol($neutral);
                }
            }
            $out[$id] = ['files' => $functions === [] ? [] : $files, 'functions' => (object) $functions];
        }
        ksort($out);

        $rows = [];
        foreach ($readModels as $readModel) {
            $rows[$readModel['name']] = 'rm_' . self::snake($readModel['name']);
        }
        $instances = [];
        $inbox = [];
        foreach ($model->processManagers as $pm) {
            $instances[$pm->name] = 'pm_' . self::snake($pm->name);
            $inbox[$pm->name] = 'pm_' . self::snake($pm->name) . '_inbox';
        }
        $postgres = $seam->runtimeDirectory() === 'Stores/Postgres';
        $names = [
            'subscriptions' => $subscriptions,
            'collections' => [
                'subscriptions' => 'subscriptions',
                'inboundCalls' => 'inbound_calls',
                'rows' => (object) $rows,
                'processInstances' => (object) $instances,
                'processInbox' => (object) $inbox,
            ],
        ];
        if ($postgres) {
            $names['eventStore'] = ['table' => 'eventstore', 'appendLock' => 4711, 'notifyChannel' => 'eventstore'];
        }
        $names += [
            'roles' => ['api', 'worker', 'all'],
            'services' => ['eventstore', 'readstore', 'api', 'worker'],
            'ops' => ['status', 'retry', 'skip', 'retry-instance', 'skip-instance'],
            'healthStatus' => ['httpApi', 'eventStore', 'readStore', 'subscriptions', 'processes', 'worker'],
        ];

        $document = [
            'format' => self::FORMAT,
            'generator' => 'esdm-2-symfony',
            'generatorVersion' => Version::generator(),
            'blueprint' => Version::BLUEPRINT,
            'target' => $seam->name(),
            'language' => 'php',
            'eventStore' => $postgres ? 'postgresql' : 'eventsourcingdb',
            'readStore' => 'mongodb',
            'app' => $model->domain,
            'model' => [
                'aggregates' => $aggregates,
                'readModels' => $readModels,
                'policies' => $policies,
                'processManagers' => array_map(static fn ($pm): string => $pm->name, $model->processManagers),
                'eventHandlers' => $handlers,
                'boundaries' => array_map(static fn ($b): string => $b->name, $model->boundaries),
                'externalSystems' => array_map('strval', array_keys($model->externalSystems['catalog'])),
            ],
            'modules' => $out,
            'names' => $names,
        ];
        $project->add('modules.json', json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param array<string, bool> $concerns */
    private static function required(string $module, string $function, array $concerns): bool
    {
        foreach (self::CONCERNS as $concern => $entries) {
            if (in_array($module . '.' . $function, $entries, true) || in_array($module . '.*', $entries, true)) {
                return $concerns[$concern];
            }
        }

        return true;
    }

    /** The neutral name in PHP's case: camel, and `Type.method` for a dotted name. */
    private static function symbol(string $neutral): string
    {
        if (str_contains($neutral, '.')) {
            [$type, $method] = explode('.', $neutral, 2);

            return ucfirst(self::camel($type)) . '.' . self::camel($method);
        }

        return self::camel($neutral);
    }

    private static function camel(string $snake): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $snake))));
    }

    private static function snake(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name))), '_');
    }
}

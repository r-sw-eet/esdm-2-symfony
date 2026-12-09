<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

use Esdm\Generator\Feel\Feel;

/**
 * Turns raw ESDM documents into a resolved {@see Model}: groups by kind, builds
 * typed nodes and wires every cross-reference (command -> event, event ->
 * aggregate, read-model -> events, query -> read-model). This is the "parse +
 * map" stage; it knows nothing about any target framework.
 */
final class ModelFactory
{
    private const NAMESPACE = 'esdm-extensions.io/';
    private const LIFECYCLE_ANNOTATION = self::NAMESPACE . 'lifecycle';
    private const MAPPING_ANNOTATION = self::NAMESPACE . 'mapping';
    private const ALLOWED_ANNOTATION = self::NAMESPACE . 'allowed-while-broken';
    private const LANG_ANNOTATION = self::NAMESPACE . 'lang';

    /** Kinds that carry no behaviour a generated app could have. */
    private const DESCRIPTIVE = ['subdomain', 'context-mapping', 'entity', 'value-object', 'domain-service', 'actor', 'story'];
    private const COMPILED = [
        'domain', 'bounded-context', 'aggregate', 'event', 'command', 'state-machine', 'read-model', 'query', 'feature', 'policy',
        'dynamic-consistency-boundary', 'process-manager', 'external-system', 'event-handler',
    ];

    /** Rules that no generator compiles (0002), by kind. */
    private const NOT_COMPILED = [
        'command' => ['constraints'],
        'value-object' => ['invariants', 'constraints'],
        'entity' => ['invariants', 'constraints'],
        'domain-service' => ['rules'],
        'process-manager' => ['invariants', 'constraints'],
    ];

    /** Where an annotation of the namespace is read; an empty list is every kind. A misplaced mapping is an error of 0005. */
    private const ANNOTATIONS = [
        'lang' => [],
        'mapping' => [],
        'lifecycle' => ['command', 'event'],
        'allowed-while-broken' => ['command'],
        'facets' => ['query'],
        'search-fields' => ['read-model'],
        'geo-point' => ['read-model'],
        'search-prefix' => ['read-model'],
        'search-typos' => ['read-model'],
        'search-second-spelling' => ['read-model'],
        'search-synonyms' => ['read-model'],
        'search-stemming' => ['read-model'],
        'search-prefixes' => ['read-model'],
    ];

    private const MACHINE_KEYS = [
        'document' => ['apiVersion', 'kind', 'name', 'description', 'metadata', 'scope', 'initial', 'states', 'transitions', 'admits', 'neutral'],
        'scope' => ['domain', 'boundedContext', 'aggregate'],
        'states' => ['name', 'final', 'description'],
        'transitions' => ['on', 'to', 'description'],
        'admits' => ['command', 'from', 'when', 'description'],
    ];

    private Findings $findings;
    private string $domain = '';
    private bool $feelProject = false;

    /** @var array<string, BoundedContext> */
    private array $contexts = [];

    /** @var array<string, Aggregate> by "context/aggregate" */
    private array $aggregates = [];

    /**
     * @param list<array<string, mixed>> $documents
     * @param array<string, mixed> $options what the config adds: `rules.lang` (0002) and `reactions` (0005)
     */
    public function create(array $documents, array $options = []): Model
    {
        $this->findings = new Findings();
        $this->contexts = $this->aggregates = [];
        $language = self::record($options['rules'] ?? null)['lang'] ?? null;
        $this->feelProject = $language === 'feel';
        if ($language !== null && $language !== 'feel') {
            $this->findings->error(sprintf('0002 E5: options.rules.lang: "%s" is not a known language, only "feel" is', self::text($language)));
        }

        $byKind = $this->sorted($documents);
        $this->domain = $this->singleDomainName($byKind['domain'] ?? []);
        foreach ($byKind['bounded-context'] ?? [] as $document) {
            $this->context(self::text($document['name'] ?? ''));
        }
        $rejected = self::rejectedBy($byKind['feature'] ?? []);
        foreach ($byKind['aggregate'] ?? [] as $document) {
            $this->addAggregate($document, $rejected[self::text($document['name'] ?? '')] ?? []);
        }
        $this->addEvents($byKind['event'] ?? [], $byKind['command'] ?? []);
        foreach ($byKind['command'] ?? [] as $document) {
            $this->addCommand($document);
        }
        foreach ($byKind['state-machine'] ?? [] as $document) {
            $this->attachStateMachine($document);
        }
        foreach ($byKind['read-model'] ?? [] as $document) {
            $this->addReadModel($document);
        }
        foreach ($byKind['query'] ?? [] as $document) {
            $this->addQuery($document);
        }
        $mappings = self::record($options['reactions'] ?? null);
        $this->checkMappings($byKind, $mappings);

        return new Model(
            $this->domain,
            array_values($this->contexts),
            $this->features($byKind['feature'] ?? []),
            array_map(fn (array $d): Policy => $this->policy($d, $mappings), $byKind['policy'] ?? []),
            $this->boundaries($byKind['dynamic-consistency-boundary'] ?? []),
            array_map($this->processManager(...), $byKind['process-manager'] ?? []),
            ['catalog' => $this->externalSystems($byKind['external-system'] ?? []), 'handlers' => array_map($this->eventHandler(...), $byKind['event-handler'] ?? [])],
            $this->findings,
        );
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<string, list<array<string, mixed>>> the documents by kind, each judged as a document
     */
    private function sorted(array $documents): array
    {
        $byKind = $documented = [];
        foreach ($documents as $document) {
            $kind = self::text($document['kind'] ?? '');
            $name = self::text($document['name'] ?? '');
            $scope = self::record($document['scope'] ?? null);
            $identity = json_encode([$kind, $scope['boundedContext'] ?? null, $scope['aggregate'] ?? null, $name]);
            // two domains have an error of their own
            if (isset($documented[$identity]) && $kind !== '' && $kind !== 'domain') {
                $this->findings->error(sprintf('core: %s "%s": the model has this document twice', $kind, $name));
                continue;
            }
            $documented[$identity] = true;
            $byKind[$kind][] = $document;
            $this->judgeDocument($document, $kind, sprintf('%s "%s"', $kind, $name));
        }

        return $byKind;
    }

    /** @param array<string, mixed> $document */
    private function judgeDocument(array $document, string $kind, string $at): void
    {
        $language = $this->annotation($document, self::LANG_ANNOTATION);
        if ($language !== null && $language !== 'feel') {
            $this->findings->error(sprintf('0002 E5: %s: "%s" is not a known language, only "feel" is', $at, $language));
        }
        foreach (array_keys($this->annotations($document)) as $name) {
            if (!str_starts_with($name, self::NAMESPACE)) {
                continue;
            }
            $kinds = self::ANNOTATIONS[substr($name, strlen(self::NAMESPACE))] ?? null;
            if ($kinds === null || ($kinds !== [] && !in_array($kind, $kinds, true))) {
                $this->findings->warning(sprintf('0002 W3: %s: the annotation "%s" means nothing here', $at, $name));
            }
        }
        if (!in_array($kind, self::COMPILED, true)) {
            if (str_contains(self::text($document['apiVersion'] ?? ''), '/state-machine/')) {
                $this->findings->error(sprintf('0001 E10: %s: the kind is not state-machine', $at));
            } elseif (!in_array($kind, self::DESCRIPTIVE, true)) {
                $this->findings->warning(sprintf('0002 W2: %s: the kind is not known, the document is not compiled', $at));
            }
        }
        foreach (self::NOT_COMPILED[$kind] ?? [] as $key) {
            foreach (self::items($document[$key] ?? null) as $raw) {
                $rule = self::record($raw);
                if ($this->isFeel($document) || Feel::hasPrefix(self::text($rule['rule'] ?? ''))) {
                    $this->findings->warning(sprintf('0002 W2: %s: %s "%s" is FEEL and is not compiled', $at, $key, self::text($rule['name'] ?? '')));
                }
            }
        }
    }

    /**
     * Whether the whole document is FEEL: by the config of the project or by its annotation.
     *
     * @param array<string, mixed> $document
     */
    private function isFeel(array $document): bool
    {
        return $this->feelProject || $this->annotation($document, self::LANG_ANNOTATION) === 'feel';
    }

    /**
     * @param array<string, mixed> $document
     * @return list<NamedRule>
     */
    private function rules(array $document, string $key, string $field = 'rule'): array
    {
        return array_map(function (mixed $raw) use ($document, $field): NamedRule {
            $entry = self::record($raw);
            $rule = self::text($entry[$field] ?? '');

            return new NamedRule(self::text($entry['name'] ?? ''), Feel::withoutPrefix($rule), $this->isFeel($document) || Feel::hasPrefix($rule));
        }, self::items($document[$key] ?? null));
    }

    private function context(string $name): BoundedContext
    {
        return $this->contexts[$name] ??= new BoundedContext($name, $this->domain);
    }

    /**
     * @param list<array<string, mixed>> $features
     * @return array<string, list<string>> the invariants that rejections name, by aggregate
     */
    private static function rejectedBy(array $features): array
    {
        $named = [];
        foreach ($features as $document) {
            foreach (self::items($document['scenarios'] ?? null) as $raw) {
                $then = self::record(self::record($raw)['then'] ?? null);
                if (array_key_exists('rejection', $then)) {
                    $named[self::text(self::record($document['scope'] ?? null)['aggregate'] ?? '')][] = self::rejection($then);
                }
            }
        }

        return $named;
    }

    /**
     * The invariant a rejection names (ESDM 0.15), or the reason of an older model.
     *
     * @param array<string, mixed> $then
     */
    private static function rejection(array $then): string
    {
        $raw = self::record($then['rejection']);

        return self::text($raw['invariant'] ?? $raw['reason'] ?? 'rejected');
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $rejected the invariants that a rejection names
     */
    private function addAggregate(array $document, array $rejected): void
    {
        $contextName = self::contextOf($document);
        $identityField = self::text(self::record($document['identifiedBy'] ?? null)['field'] ?? 'id');
        $aggregate = new Aggregate(
            name: self::text($document['name'] ?? ''),
            domain: $this->domain,
            boundedContext: $contextName,
            identityField: $identityField,
            state: $this->schemaWithIdentity(Schema::fromArray(self::record($document['state'] ?? null)), $identityField),
            // one in prose that a scenario proves is enforced elsewhere, such as by the state machine
            invariants: array_values(array_filter($this->rules($document, 'invariants'), static fn (NamedRule $rule): bool => $rule->feel || !in_array($rule->name, $rejected, true))),
        );
        foreach ($this->aggregates as $other) {
            if ($other->name === $aggregate->name) {
                $this->findings->error(sprintf(
                    'core: aggregate "%s": the contexts "%s" and "%s" both have it, and event types and subjects name no context, so the streams would meet',
                    $aggregate->name,
                    $other->boundedContext,
                    $contextName,
                ));
            }
        }
        $this->context($contextName)->aggregates[] = $aggregate;
        $this->aggregates[$contextName . '/' . $aggregate->name] = $aggregate;
    }

    /** The unit of a context for its free-standing events and the commands bound to its boundaries (0007 section 8). */
    private function freeUnit(string $contextName, string $at): ?Aggregate
    {
        foreach ($this->aggregates as $other) {
            if (!$other->free && $other->name === $contextName) {
                $this->findings->error(sprintf(
                    '0007 E10: %s: the context "%s" has the name of an aggregate of "%s", so the streams would meet',
                    $at,
                    $contextName,
                    $other->boundedContext,
                ));

                return null;
            }
        }
        $key = $contextName . '/' . $contextName;
        if (!isset($this->aggregates[$key])) {
            $this->aggregates[$key] = new Aggregate($contextName, $this->domain, $contextName, 'id', new Schema([]), free: true);
            $this->context($contextName)->aggregates[] = $this->aggregates[$key];
        }

        return $this->aggregates[$key];
    }

    /** @param array<string, mixed> $document */
    private function unitOf(array $document, bool $bound): ?Aggregate
    {
        $scope = self::record($document['scope'] ?? null);
        $contextName = self::contextOf($document);
        $at = sprintf('%s "%s"', self::text($document['kind'] ?? ''), self::text($document['name'] ?? ''));
        if (!isset($scope['aggregate'])) {
            if (!$bound || isset($scope['dynamicConsistencyBoundary'])) {
                return $this->freeUnit($contextName, $at);
            }
            $this->findings->error(sprintf('0007 E7: %s: the scope names neither an aggregate nor a boundary', $at));

            return null;
        }
        $name = self::text($scope['aggregate']);
        $found = $this->aggregates[$contextName . '/' . $name] ?? null;
        if ($found === null || $found->free) {
            $this->findings->error(sprintf('core: %s: the aggregate "%s" does not exist in "%s"', $at, $name, $contextName));

            return null;
        }

        return $found;
    }

    /**
     * The commands tell which events create and delete.
     *
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $commands
     */
    private function addEvents(array $events, array $commands): void
    {
        $publishers = [];
        foreach ($commands as $document) {
            $scope = self::record($document['scope'] ?? null);
            $command = self::text($document['name'] ?? '');
            $lifecycle = Lifecycle::fromName($command, $this->annotation($document, self::LIFECYCLE_ANNOTATION));
            $names = array_map(self::text(...), self::items($document['publishes'] ?? null));
            foreach ($names as $index => $name) {
                // of several events the first creates and the last deletes; the others change what is there
                $own = ($lifecycle === Lifecycle::Create && $index > 0) || ($lifecycle === Lifecycle::Delete && $index < count($names) - 1)
                    ? Lifecycle::Mutate
                    : $lifecycle;
                $publishers[self::contextOf($document) . '/' . self::text($scope['aggregate'] ?? '') . '/' . $name][] = [$command, $own];
            }
        }

        $typed = [];
        foreach ($events as $document) {
            $aggregate = $this->unitOf($document, false);
            if ($aggregate === null) {
                continue;
            }
            $name = self::text($document['name'] ?? '');
            $annotated = $this->annotation($document, self::LIFECYCLE_ANNOTATION);
            $published = $publishers[$aggregate->boundedContext . '/' . $aggregate->name . '/' . $name] ?? [];
            $lifecycle = match (true) {
                $annotated !== null => Lifecycle::fromName($name, $annotated),
                $aggregate->free => Lifecycle::Create,
                default => $published[0][1] ?? Lifecycle::Mutate,
            };
            foreach ($annotated === null && !$aggregate->free ? $published : [] as [$command, $other]) {
                if ($other !== $lifecycle) {
                    $this->findings->error(sprintf(
                        'core: event "%s": "%s" publishes it as %s, "%s" as %s; the annotation "%s" on the event decides',
                        $name,
                        $published[0][0],
                        $lifecycle->value,
                        $command,
                        $other->value,
                        self::LIFECYCLE_ANNOTATION,
                    ));
                    break;
                }
            }
            $data = Schema::fromArray(self::record($document['data'] ?? null));
            $event = new Event(
                name: $name,
                domain: $this->domain,
                boundedContext: $aggregate->boundedContext,
                aggregate: $aggregate->name,
                data: $aggregate->free ? $data : $this->schemaWithIdentity($data, $aggregate->identityField),
                lifecycle: $lifecycle,
                type: $this->annotation($document, 'cloudevents.type') ?? sprintf('%s.%s.%s', $this->domain, $aggregate->name, $name),
            );
            $other = $typed[$event->type] ?? null;
            // the same event of an aggregate that stands in two contexts has the error of the aggregate
            if ($other !== null && ($other->aggregate !== $event->aggregate || $other->name !== $event->name)) {
                $this->findings->error(sprintf('core: event "%s": "%s" has the type "%s" too', $event->name, $other->name, $event->type));
            }
            $typed[$event->type] ??= $event;
            $aggregate->events[] = $event;
        }
    }

    /** @param array<string, mixed> $document */
    private function addCommand(array $document): void
    {
        $aggregate = $this->unitOf($document, true);
        if ($aggregate === null) {
            return;
        }
        $name = self::text($document['name'] ?? '');
        $publishes = array_map(self::text(...), self::items($document['publishes'] ?? null));
        foreach ($publishes as $event) {
            if ($aggregate->event($event) === null) {
                $this->findings->error(sprintf(
                    $aggregate->free
                        ? '0007 E7: command "%s": "%s" is not a free-standing event of "%s"'
                        : 'core: command "%s": "%s" is not an event of the aggregate "%s"',
                    $name,
                    $event,
                    $aggregate->name,
                ));
            }
        }
        if ($publishes === []) {
            $this->findings->error(sprintf('core: command "%s": it publishes no event, so it would do nothing', $name));
        }
        $lifecycle = $aggregate->free ? Lifecycle::Create : Lifecycle::fromName($name, $this->annotation($document, self::LIFECYCLE_ANNOTATION));
        $data = Schema::fromArray(self::record($document['data'] ?? null));
        if ($lifecycle !== Lifecycle::Create && !$data->has($aggregate->identityField)) {
            $this->findings->error(sprintf(
                'core: command "%s": its lifecycle is %s and it has no "%s", so it names no %s',
                $name,
                $lifecycle->value,
                $aggregate->identityField,
                $aggregate->name,
            ));
        }
        foreach ($this->context($aggregate->boundedContext)->aggregates as $other) {
            foreach ($other->commands as $command) {
                if ($command->name === $name) {
                    $this->findings->error(sprintf('core: command "%s": "%s" has a second command of this name', $name, $aggregate->boundedContext));
                }
            }
        }
        $allowed = $this->annotation($document, self::ALLOWED_ANNOTATION);
        $aggregate->commands[] = new Command(
            name: $name,
            domain: $this->domain,
            boundedContext: $aggregate->boundedContext,
            aggregate: $aggregate->name,
            data: $data,
            publishes: $publishes,
            lifecycle: $lifecycle,
            boundary: $aggregate->free ? self::text(self::record($document['scope'] ?? null)['dynamicConsistencyBoundary'] ?? '') : null,
            allowedWhileBroken: $allowed === null ? [] : array_map(trim(...), explode(',', $allowed)),
        );
    }

    /**
     * Resolves a state-machine document (0001); what it cannot attach is an error, never a skipped document.
     *
     * @param array<string, mixed> $document
     */
    private function attachStateMachine(array $document): void
    {
        $name = self::text($document['name'] ?? '');
        $fail = fn (string $code, string $message) => $this->findings->error(sprintf('0001 %s: state machine "%s": %s', $code, $name, $message));
        $scope = self::record($document['scope'] ?? null);
        $contextName = self::contextOf($document);
        $aggregateName = self::text($scope['aggregate'] ?? '');

        $unknown = static function (string $where, mixed $raw, array $keys) use ($fail): void {
            foreach (array_diff(array_map(strval(...), array_keys(self::record($raw))), $keys) as $key) {
                $fail('E10', sprintf('%s has the unknown key "%s"', $where, $key));
            }
        };
        $unknown('the document', $document, self::MACHINE_KEYS['document']);
        $unknown('scope', $scope, self::MACHINE_KEYS['scope']);
        foreach (['states', 'transitions', 'admits'] as $part) {
            foreach (self::items($document[$part] ?? null) as $i => $raw) {
                $unknown(sprintf('%s[%d]', $part, $i), $raw, self::MACHINE_KEYS[$part]);
            }
        }
        foreach (self::items($document['admits'] ?? null) as $i => $raw) {
            $admit = self::record($raw);
            if (self::items($admit['from'] ?? null) === []) {
                $fail('E7', sprintf('admits[%d] "%s" has no "from"', $i, self::text($admit['command'] ?? '')));
            }
        }

        $aggregate = $this->aggregates[$contextName . '/' . $aggregateName] ?? null;
        if ($aggregate === null || $aggregate->free) {
            $fail('E1', sprintf('the aggregate "%s" does not exist in the context "%s"', $aggregateName, $contextName));

            return;
        }
        if ($aggregate->stateMachine !== null) {
            $fail('E9', sprintf('the aggregate "%s" has the state machine "%s" already', $aggregateName, $aggregate->stateMachine->name));

            return;
        }

        $records = static fn (string $part, \Closure $build): array => array_map(
            static fn (mixed $raw): object => $build(self::record($raw)),
            self::items($document[$part] ?? null),
        );
        $aggregate->stateMachine = new StateMachine(
            boundedContext: $contextName,
            aggregate: $aggregateName,
            initial: self::text($document['initial'] ?? ''),
            states: $records('states', static fn (array $s): State => new State(self::text($s['name'] ?? ''), ($s['final'] ?? null) === true)),
            transitions: $records('transitions', static fn (array $t): Transition => new Transition(self::text($t['on'] ?? ''), self::text($t['to'] ?? ''))),
            admits: $records('admits', static fn (array $a): Admit => new Admit(
                command: self::text($a['command'] ?? ''),
                from: array_map(self::text(...), self::items($a['from'] ?? null)),
                when: isset($a['when']) ? Feel::withoutPrefix(self::text($a['when'])) : null,
            )),
            neutral: array_map(self::text(...), self::items($document['neutral'] ?? null)),
            name: $name,
        );
    }

    /** @param array<string, mixed> $document */
    private function addReadModel(array $document): void
    {
        $contextName = self::contextOf($document);
        $name = self::text($document['name'] ?? '');
        $projections = array_map(static function (mixed $raw) use ($contextName): Projection {
            $projection = self::record($raw);
            $producer = self::text($projection['boundedContext'] ?? $contextName);

            return new Projection(
                boundedContext: $producer,
                aggregate: self::text($projection['aggregate'] ?? $producer),
                event: self::text($projection['event'] ?? ''),
                rule: isset($projection['rule']) ? self::text($projection['rule']) : null,
            );
        }, self::items($document['projections'] ?? null));
        foreach ($this->contexts as $other) {
            if ($other->name !== $contextName && $other->readModel($name) !== null) {
                $this->meets('read model', $name, $other->name, $contextName);
            }
        }
        $columns = Schema::fromArray(self::record($document['schema'] ?? null));
        $this->context($contextName)->readModels[] = new ReadModel(
            name: $name,
            domain: $this->domain,
            boundedContext: $contextName,
            paradigm: isset($document['paradigm']) ? self::text($document['paradigm']) : null,
            columns: $columns,
            projections: $projections,
            annotations: $this->annotations($document),
            requiredColumns: array_map(self::text(...), self::items($columns->raw['required'] ?? null)),
            rawColumns: array_map(self::record(...), self::record($columns->raw['properties'] ?? null)),
        );
    }

    /** Rows and refusals name no context, so a name stands for one thing in the whole model. */
    private function meets(string $what, string $name, string $other, string $own): void
    {
        $this->findings->error(sprintf('core: %s "%s": the contexts "%s" and "%s" both have it', $what, $name, $other, $own));
    }

    /** @param array<string, mixed> $document */
    private function addQuery(array $document): void
    {
        $contextName = self::contextOf($document);
        $parameters = self::record($document['parameters'] ?? null);
        $this->context($contextName)->queries[] = new Query(
            name: self::text($document['name'] ?? ''),
            domain: $this->domain,
            boundedContext: $contextName,
            readModel: self::text($document['readModel'] ?? ''),
            parameters: Schema::fromArray($parameters),
            constraints: $this->rules($document, 'constraints'),
            annotations: $this->annotations($document),
            // 0008 section 1: the shape of the result says whether many rows may match
            listResult: (self::record($document['result'] ?? null)['type'] ?? null) === 'array',
            rawParameters: $parameters,
            paradigm: isset($document['paradigm']) ? self::text($document['paradigm']) : null,
            rowHasItems: (self::record(self::record(self::record($document['result'] ?? null)['properties'] ?? null)['items'] ?? null)['type'] ?? null) === 'array',
        );
    }

    private function eventRef(mixed $raw): EventRef
    {
        $ref = self::record($raw);
        $contextName = self::text($ref['boundedContext'] ?? '');

        return new EventRef($contextName, self::text($ref['aggregate'] ?? $this->unitName($contextName)), self::text($ref['event'] ?? ''));
    }

    private function commandRef(mixed $raw): CommandRef
    {
        $ref = self::record($raw);
        $contextName = self::text($ref['boundedContext'] ?? '');

        return new CommandRef(
            $contextName,
            self::text($ref['aggregate'] ?? $this->unitName($contextName)),
            self::text($ref['command'] ?? ''),
            isset($ref['dynamicConsistencyBoundary']) ? self::text($ref['dynamicConsistencyBoundary']) : null,
        );
    }

    /** Where a reference without an aggregate leads: the free unit of the context, if it has one. */
    private function unitName(string $contextName): string
    {
        return ($this->aggregates[$contextName . '/' . $contextName] ?? null)?->free === true ? $contextName : '';
    }

    /**
     * @param array<string, list<array<string, mixed>>> $byKind
     * @param array<string, mixed> $mappings of `options.reactions`
     */
    private function checkMappings(array $byKind, array $mappings): void
    {
        $policies = array_map(static fn (array $d): string => self::text($d['name'] ?? ''), $byKind['policy'] ?? []);
        foreach ($mappings as $name => $mapping) {
            if (!in_array((string) $name, $policies, true)) {
                $this->findings->error(sprintf('0005 E7: options.reactions: "%s" is not a policy of the model', $name));
            } elseif (!is_string($mapping)) {
                $this->findings->error(sprintf('0005 E4: policy "%s": the mapping in options.reactions is not a text', $name));
            }
        }
        unset($byKind['policy']);
        foreach ($byKind as $kind => $documents) {
            foreach ($documents as $document) {
                if ($this->annotation($document, self::MAPPING_ANNOTATION) !== null) {
                    $this->findings->error(sprintf('0005 E6: %s "%s": a mapping belongs to a policy only', $kind, self::text($document['name'] ?? '')));
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $mappings
     */
    private function policy(array $document, array $mappings): Policy
    {
        $name = self::text($document['name'] ?? '');
        $configured = $mappings[$name] ?? null;

        return new Policy(
            name: $name,
            domain: $this->domain,
            handles: array_map($this->eventRef(...), self::items($document['handles'] ?? null)),
            emits: array_map($this->commandRef(...), self::items($document['emits'] ?? null)),
            mapping: is_string($configured) ? $configured : $this->annotation($document, self::MAPPING_ANNOTATION) ?? '',
            constraints: $this->rules($document, 'constraints'),
        );
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return list<Boundary>
     */
    private function boundaries(array $documents): array
    {
        $contexts = $out = [];
        foreach ($documents as $document) {
            $name = self::text($document['name'] ?? '');
            $contextName = self::contextOf($document);
            foreach ($contexts[$name] ?? [] as $other) {
                $this->meets('boundary', $name, $other, $contextName);
            }
            $contexts[$name][] = $contextName;
            $keys = array_map(static function (mixed $raw): array {
                $key = self::record($raw);
                $given = static fn (string $part): ?string => isset($key[$part]) ? self::text($key[$part]) : null;

                return ['name' => self::text($key['name'] ?? ''), 'source' => self::text($key['source'] ?? ''), 'field' => $given('field'), 'value' => $given('value'), 'generator' => $given('generator')];
            }, self::items($document['identifiedBy'] ?? null));
            $out[] = new Boundary(
                name: $name,
                boundedContext: $contextName,
                keys: $keys,
                consults: array_map(fn (mixed $raw): array => [
                    'ref' => $this->eventRef($raw),
                    'criteria' => Feel::withoutPrefix(self::text(self::record($raw)['criteria'] ?? '')),
                ], self::items($document['consults'] ?? null)),
                invariants: $this->rules($document, 'invariants'),
                feel: $this->isCompiled($document, [['consults', 'criteria'], ['invariants', 'rule']]),
            );
        }

        return $out;
    }

    /** @param array<string, mixed> $document */
    private function processManager(array $document): ProcessManager
    {
        $correlated = self::record($document['correlatedBy'] ?? null);

        return new ProcessManager(
            name: self::text($document['name'] ?? ''),
            feel: $this->isCompiled($document, [['reactions', 'rule'], ['endsWhen', 'condition']]),
            correlationSource: self::text($correlated['source'] ?? ''),
            correlationField: self::text($correlated['field'] ?? ''),
            state: Schema::fromArray(self::record($document['state'] ?? null)),
            startsWhen: array_map($this->eventRef(...), self::items($document['startsWhen'] ?? null)),
            endsWhen: $this->rules($document, 'endsWhen', 'condition'),
            timers: array_map(static function (mixed $raw): array {
                $timer = self::record($raw);
                $after = self::record($timer['after'] ?? null);

                return [
                    'name' => self::text($timer['name'] ?? ''),
                    'after' => isset($timer['after']) ? ['value' => is_numeric($after['value'] ?? null) ? $after['value'] + 0 : 0, 'unit' => self::text($after['unit'] ?? '')] : null,
                    'at' => isset($timer['at']) ? self::text($timer['at']) : null,
                ];
            }, self::items($document['timers'] ?? null)),
            reactions: array_map(function (mixed $raw): array {
                $reaction = self::record($raw);
                $when = self::record($reaction['when'] ?? null);

                return [
                    'event' => isset($when['event']) ? $this->eventRef($when) : null,
                    'timer' => isset($when['timer']) ? self::text($when['timer']) : null,
                    'rule' => Feel::withoutPrefix(self::text($reaction['rule'] ?? '')),
                    'setTimers' => array_map(self::text(...), self::items($reaction['setTimers'] ?? null)),
                    'cancelTimers' => array_map(self::text(...), self::items($reaction['cancelTimers'] ?? null)),
                    'emits' => array_map($this->commandRef(...), self::items($reaction['emits'] ?? null)),
                ];
            }, self::items($document['reactions'] ?? null)),
            deliveryGuarantee: self::text($document['deliveryGuarantee'] ?? ''),
            idempotencyOwner: self::text(self::record($document['idempotency'] ?? null)['owner'] ?? ''),
        );
    }

    /**
     * Process managers and boundaries are compiled as a whole: by the declaration of the document, or when every one
     * of their strings has the prefix. A mix is an error, because half a rule set is none.
     *
     * @param array<string, mixed> $document
     * @param list<array{string, string}> $strings
     */
    private function isCompiled(array $document, array $strings): bool
    {
        if ($this->isFeel($document)) {
            return true;
        }
        $marked = [];
        foreach ($strings as [$key, $field]) {
            foreach (self::items($document[$key] ?? null) as $raw) {
                $marked[] = Feel::hasPrefix(self::text(self::record($raw)[$field] ?? ''));
            }
        }
        if (!in_array(true, $marked, true)) {
            return false;
        }
        if (in_array(false, $marked, true)) {
            $this->findings->error(sprintf(
                '0002 E6: %s "%s": some rules have the prefix "feel: " and some have not',
                self::text($document['kind'] ?? ''),
                self::text($document['name'] ?? ''),
            ));
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return array<string, array{direction: string, category: ?string, capabilities: list<string>}>
     */
    private function externalSystems(array $documents): array
    {
        $out = [];
        foreach ($documents as $document) {
            $category = $document['category'] ?? null;
            $out[self::text($document['name'] ?? '')] = [
                'direction' => self::text($document['direction'] ?? ''),
                'category' => is_string($category) ? $category : null,
                'capabilities' => array_map(self::text(...), self::items($document['capabilities'] ?? null)),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $document
     * @return array{name: string, delivery: string, handles: list<EventRef>, effects: list<array{type: string, system: string, rule: string}>, constraints: list<NamedRule>}
     */
    private function eventHandler(array $document): array
    {
        return [
            'name' => self::text($document['name'] ?? ''),
            'delivery' => self::text($document['deliveryGuarantee'] ?? ''),
            'handles' => array_map($this->eventRef(...), self::items($document['handles'] ?? null)),
            'effects' => array_map(static function (mixed $raw): array {
                $effect = self::record($raw);

                return ['type' => self::text($effect['type'] ?? ''), 'system' => self::text($effect['externalSystem'] ?? ''), 'rule' => self::text($effect['rule'] ?? '')];
            }, self::items($document['sideEffects'] ?? null)),
            'constraints' => $this->rules($document, 'constraints'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @return list<Feature>
     */
    private function features(array $documents): array
    {
        $features = [];
        foreach ($documents as $document) {
            $scope = self::record($document['scope'] ?? null);
            $name = self::text($document['name'] ?? '');
            if (!isset($scope['aggregate'])) {
                $this->findings->warning(sprintf('core: feature "%s": only a feature of an aggregate becomes a test, the document is not compiled', $name));
                continue;
            }
            $scenarios = array_map(function (mixed $raw): Scenario {
                $scenario = self::record($raw);
                $when = self::record($scenario['when'] ?? null);
                $then = self::record($scenario['then'] ?? null);

                return new Scenario(
                    name: self::text($scenario['name'] ?? ''),
                    given: $this->examples($scenario['given'] ?? null),
                    commandName: self::text($when['command'] ?? ''),
                    commandData: self::record($when['data'] ?? null),
                    thenEvents: $this->examples($then['events'] ?? null),
                    rejectionReason: array_key_exists('rejection', $then) ? self::rejection($then) : null,
                );
            }, self::items($document['scenarios'] ?? null));
            $features[] = new Feature($name, $this->domain, self::contextOf($document), self::text($scope['aggregate']), $scenarios);
        }

        return $features;
    }

    /** @return list<EventExample> */
    private function examples(mixed $raw): array
    {
        return array_map(static function (mixed $entry): EventExample {
            $example = self::record($entry);

            return new EventExample(self::text($example['event'] ?? ''), self::record($example['data'] ?? null));
        }, self::items($raw));
    }

    /** @param list<array<string, mixed>> $documents */
    private function singleDomainName(array $documents): string
    {
        $names = array_map(static fn (array $d): string => self::text($d['name'] ?? ''), $documents);

        return match (count($names)) {
            0 => throw new \RuntimeException('Model contains no `domain` document.'),
            1 => $names[0],
            default => throw new \RuntimeException(sprintf('the model has %d domains (%s), an app has one', count($names), implode(', ', $names))),
        };
    }

    private function schemaWithIdentity(Schema $schema, string $identityField): Schema
    {
        return new Schema(array_map(static fn (Field $f): Field => $f->withIdentity($f->name === $identityField), $schema->fields), $schema->raw);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, string>
     */
    private function annotations(array $document): array
    {
        return array_map(self::text(...), self::record(self::record($document['metadata'] ?? null)['annotations'] ?? null));
    }

    /** @param array<string, mixed> $document */
    private function annotation(array $document, string $key): ?string
    {
        $value = self::record(self::record($document['metadata'] ?? null)['annotations'] ?? null)[$key] ?? null;

        return $value === null ? null : self::text($value);
    }

    /** @param array<string, mixed> $document */
    private static function contextOf(array $document): string
    {
        return self::text(self::record($document['scope'] ?? null)['boundedContext'] ?? 'default');
    }

    /** @return array<string, mixed> a value as a map; everything else than one is empty */
    private static function record(mixed $value): array
    {
        return match (true) {
            $value instanceof \stdClass => (array) $value,
            is_array($value) && !array_is_list($value) => $value,
            default => [],
        };
    }

    /** @return list<mixed> */
    private static function items(mixed $value): array
    {
        return match (true) {
            $value === null => [],
            is_array($value) && array_is_list($value) => $value,
            default => [$value],
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : (string) json_encode($value));
    }
}

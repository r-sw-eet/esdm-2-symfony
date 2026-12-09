# esdm-2-symfony

A **code generator** that turns a business-process / domain model — authored as **BPMN**
(in the bundled bpmn.io editor) or as an [ESDM](https://www.esdm.io/) model (Event-Sourced
Domain Modeling — YAML documents describing an event-sourced domain) — into a **real,
runnable application**. This repo is the **PHP codegen** of the ESDM toolchain: it emits
a **Symfony** app that implements the model with **CQRS**, an **event-driven** read side and
**event sourcing**, with a choice of event store per target: **PostgreSQL** or
**EventSourcingDB**, with **MongoDB** for the read side of both,
and with ideas borrowed from [Nimbus](https://nimbus.overlap.at/) and
[OpenCQRS](https://github.com/open-cqrs/opencqrs).

> Draw the business process. The ESDM toolchain makes it run.

## The ESDM generator family

All five generators consume the same ESDM model and emit behaviorally equivalent
event-sourced applications. The proposals and shared contracts live in
[esdm-extensions](https://github.com/r-sw-eet/esdm-extensions).

| Repository                                                     | Language          | Target stack                               |
|----------------------------------------------------------------|-------------------|--------------------------------------------|
| [esdm-2-nimbus](https://github.com/r-sw-eet/esdm-2-nimbus)     | TypeScript / Deno | Nimbus + Hono                              |
| [esdm-2-symfony](https://github.com/r-sw-eet/esdm-2-symfony)   | PHP               | Symfony                                    |
| [esdm-2-python](https://github.com/r-sw-eet/esdm-2-python)     | Python            | Django                                     |
| [esdm-2-opencqrs](https://github.com/r-sw-eet/esdm-2-opencqrs) | Java              | Spring Boot + OpenCQRS                     |
| [esdm-2-rust](https://github.com/r-sw-eet/esdm-2-rust)        | Rust              | axum                                       |
| [esdm-extensions](https://github.com/r-sw-eet/esdm-extensions) | —                 | ESDM family proposals and shared contracts |

Version: v0.2.0 (the wave 3 family release: merged library example, one numbers contract, all contract checks green)

## Related projects

This is a **standalone** ESDM → Symfony codegen — it depends on no sibling repo. Two related
projects sit around it in the ESDM tooling ecosystem:

| Repo                                                           | Role                                                                                                                                                                                        |
|----------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| [esdm-extensions](https://github.com/r-sw-eet/esdm-extensions) | the **spec repo** this codegen implements — proposals 0001 (state machines), 0002 (FEEL rules), 2001 (BPMN→ESDM), 1003 (domain-console contract); owns the `esdm-extensions.io/*` namespace |
| esdm-vue-reader                                                | the stack-agnostic **domain console** — point it at a running generated app; it consumes the 1003 dev contract this codegen emits                                                           |

## Stack

The generator itself is pure PHP; the **emitted** apps run on this stack (linked to upstream
docs — no local doc mirror is kept):

| Layer                | Technology                                                                                                                                                                                                |
|----------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Model / input format | [ESDM](https://www.esdm.io/) + [esdm-extensions](https://github.com/r-sw-eet/esdm-extensions) proposals 0001-0010, 1001-1003                                                                                         |
| Generator runtime    | [PHP](https://www.php.net/) 8.2+ · [Symfony Console](https://symfony.com/doc/current/components/console.html)                                                                                             |
| Generated app        | [Symfony 7](https://symfony.com/) — CQRS, async projections                                                                                                                                               |
| HTTP server          | [FrankenPHP](https://frankenphp.dev/) in worker mode (`dunglas/frankenphp` image, Symfony 7.4's built-in worker runner)                                                                                   |
| Event sourcing       | the runtime in `runtime/`, copied into each app: append, subscriptions, process managers, search |
| Persistence          | [PostgreSQL](https://www.postgresql.org/) *or* [EventSourcingDB](https://www.eventsourcingdb.io/) for events, per target; [MongoDB](https://www.mongodb.com/) for the read side |

## How it works

```
BPMN diagram ─bpmn-2-esdm─▶ ESDM YAML ──lint──▶ parse ──▶ resolved Model ──map+emit──▶ runnable project
(authoring/)   (optional)   (model/)   (gate)   (framework-agnostic)                   (an adapter's output)
```

The model can be authored two ways — **drawn as BPMN** (then compiled to ESDM with
[bpmn-2-esdm](https://github.com/r-sw-eet/bpmn-2-esdm), proposal 2001) or **written as ESDM YAML**
by hand. From the ESDM model
onward the pipeline is identical:

0. **Author** *(optional)* — draw the business process as BPMN (in the bundled bpmn.io editor or
   any Camunda Modeler) and run `bpmn-2-esdm` to decompose it into ESDM. See *Authoring from
   BPMN* below. Or skip this and write the ESDM model directly.
1. **Lint** — before anything else, `esdmgen generate` runs the upstream `esdm lint` over
   the model directory and **aborts on any error**. The generator's own parser is lax by
   design; this gate is what guarantees code is only ever produced from a model that is
   valid against the canonical ESDM schema. Warnings print but don't block (use `--strict`
   to escalate them, `--skip-lint` to bypass the gate entirely — not recommended). See
   `src/Lint/`.
2. **Parse** — load the ESDM documents, group by `kind`, build a typed model and resolve
   every cross-reference (`command` → `event`, `event` → `aggregate`, `read-model` →
   events, `query` → `read-model`). See `src/Model/`.
3. **Map + Emit** — a **target adapter** turns that model into code for one concrete stack.
   Adapters are the *only* layer that knows about a framework/db; everything above is
   stack-agnostic. See `src/Adapter/`.

The `esdm` binary is baked into the codegen Docker image (pinned by `ESDM_VERSION` in
`docker/Dockerfile`). For local runs, place it at `tools/esdm` or set `ESDM_BIN`;
see https://www.esdm.io/getting-started/installing-esdm/.

### The production image (both targets)

Each generated app ships one image, `FROM dunglas/frankenphp:1-php8.3`, serving HTTP on `:8000`
in **worker mode**: each worker thread boots the Symfony kernel once and handles requests in a
loop (FrankenPHP's default worker count, twice the CPU count). The worker loop is the runner
built into `symfony/runtime` 7.4 (`FrankenPhpWorkerRunner`, picked when `FRANKENPHP_WORKER` is
set), so `runtime/frankenphp-symfony` is not needed. The image is built for production:
`APP_ENV=prod`, `APP_DEBUG=0`, `php.ini-production`, `composer install --no-dev` with a
`--classmap-authoritative` autoloader, the container cache warmed at build time, opcache with
`validate_timestamps=0` and preloading of Symfony's preload list (`config/preload.php`). The
worker role runs from the same image (`APP_ROLE=worker`).

The image carries its own `HEALTHCHECK` on `GET /health` at the cadence every probe of the stack
has (interval 30 s, timeout 5 s, 3 retries, start period 120 s, start interval 1 s); without it the
api would inherit the base image's probe at Docker's defaults. Every long-running service of both
stacks (stores, api, workers) has `restart: unless-stopped`.

Worker mode keeps services alive across requests; the generated services hold no per-request state.
On PostgreSQL the processes of a container share one store server (`app:event-store-server`): it owns
the connections and commits the appends that wait for each other in one transaction.

Each app has two compose files. `docker compose up` reads both and is for local work: a known secret
for the event store, ports of the stores on 127.0.0.1, the domain console. `docker compose -f compose.yaml
up -d` deploys: it needs the secret (`POSTGRES_PASSWORD` or `ESDB_API_TOKEN`) and publishes the api only.
Both need Docker Compose 2.24 or later. The README of the app has the details, also what to do when the
worker ends with exit 78 because its read store is newer than the event store.

Whoever deployed an app of an earlier version with plain `docker compose up`:

- From now on name the file, `docker compose -f compose.yaml up -d`, or the stack runs with the known secret, the
  console open and the api on 127.0.0.1 only.
- Delete the `.env` the earlier version wrote into the app. The generator writes none any more and leaves the old
  one alone, and compose would take the known token from it.
- PostgreSQL keeps the password in its volume, and it was `app` so far. Change it before the first start:
  `docker compose exec eventstore psql -U app -c '\password app'`.

To run an app's emitted GWT tests, add the dev dependencies in a throwaway container:
`docker compose run --rm --no-deps api sh -c 'composer install -q && vendor/bin/phpunit'`.

### Event order on PostgreSQL

Every reader of the PostgreSQL store follows the `eventstore` table by `id > cursor`. That is only
safe when ids commit in id order: an id drawn at insert time but committed after a higher one is
skipped for good. Every append is therefore one transaction under the append lock (advisory lock
4711), which also checks the 0007 boundaries and writes the hash chain. `php scripts/feed-order.php`
shows it against a live stack.

### The worker

One worker runs every projection, policy, process manager and outbound handler, on both targets
(`runtime/Shared/Subscription/`, `runtime/Shared/Process/`):

- **One runner, many processes.** PHP has no threads, so the runner hands its tasks to forked
  processes. Events of one key are handled in order, other keys side by side. The runner itself never
  waits for a handler, so one that stands still holds up nobody.
- **One feed per group.** A process of its own reads the store (PostgreSQL: after a notification,
  EventSourcingDB: the observe stream) and hands over every event that has arrived.
- **The cursor moves over the events without a gap** and is saved in bursts. An event handled again
  after a crash has no second effect: every command of a policy or process manager carries its
  causation (`<subscription>:<event>:<index>`) into the events it writes, and a create mints its id
  from it (UUIDv5). A client cannot set a causation.
- **Each command of a policy or process manager is a write of its own.** A command of a process
  manager leaves the outbox of its instance only once the store took it.

The event store keeps its events in the named volume `esdb-data`, as MongoDB keeps the read models
built from them, so a recreated container starts with both or neither. EventSourcingDB takes no
API token under 32 characters with a stored data directory; the generated stack uses the
placeholder `dev-insecure-token-do-not-use-in-production` (the same in every generator of the
family), to be replaced by a real secret anywhere else.

### Concurrency and failures (both targets)

Both targets follow the ESDM family runtime contract that esdm-2-nimbus sets:

- **A lost race decides again.** A mutate appends on the version it read (EventSourcingDB: the
  subject's newest event id; PostgreSQL: the playhead). When another writer moved the subject, it
  reads again and decides again after a jittered pause, at most 3 times, then answers
  `409 CONCURRENCY_CONFLICT` (`"<command> lost 3 concurrent writes"`). 0007 boundary writes use the
  same loop. A create on a subject that has events answers `409 SUBJECT_NOT_PRISTINE`
  (`"Subject /<root>/<id> already has events"`), for concurrent same-id creates too.
- **Subscriptions halt, never skip.** Projections, policies, process-manager feeds and outbound
  handlers follow one rule (`runtime/Shared/Subscription/`): a transient failure (a lost race, an
  unreachable store) retries with a backoff capped at 30 s until it passes, any other one 3 times.
  Then that subscription halts on the event, logged as `CRITICAL`, its cursor before the event,
  while the others go on. A transient failure neither counts as one of the three nor clears the
  ones counted so far; the pause grows with every try of either kind. Everything a subscription
  does for an event is under the rule: reading the feed, decoding the event, finding the instance,
  building the command. A restart keeps the
  count and the halt; `ops retry` and `ops skip` end a halt.
- **Policies and process managers keep a lost race.** The subscription retries the event of a policy; a process manager keeps such a command in its outbox. Only
  a domain refusal is final.
- **A process instance halts on its own.** The commands of one instance go out strictly in order.
  A command that fails for a reason no retry gets past (anything but a lost race, an unreachable
  store or a domain refusal) is tried 3 times with the rule's backoff; then that instance halts
  with a `CRITICAL` log, applies and sends nothing more, and the manager's other instances go on.
- **The client of MongoDB has its bounds.** It waits 5 s for a server, 10 s for a connection and 10 s for an
  answer. The PHP driver has no connection pool: each process has one connection, so there is no pool size to
  set, and no life time of a connection either (the driver checks an idle one before it is used again).
- **Every subscription keeps a durable cursor** in MongoDB (`subscriptions`), so a restart never replays
  history. A new process manager or handler starts at the end of the store, so the `api` service waits
  until the `worker` is healthy, which it is once every start position is set.
- **`GET /health`** answers 200 with `status.subscriptions` `OK`, `DEGRADED`, `HALTED` or `ERROR`,
  `haltedSubscriptions` and `degraded`; `GET /health/subscriptions` lists every subscription. Both use the nimbus
  entry `{id, state, event: {id, type} | null, error, attempts, since}`, `state` one of `running`,
  `retrying`, `halted` (running: `event` and `error` null, `attempts` 0). The ids are the same on both targets: a
  projection `<read_model>_1`, a policy `policy_<policy>_1`, `pm_<manager>_1`, `handler_<handler>_1`.
  A subscription that halted on a read names the position it could not read after, with the type
  `read-after`. Halted process instances are in `status.processes` (`OK`, `HALTED`, `ERROR` when the store cannot be asked) and
  `haltedProcesses`, one entry `{id: "pm_<manager>_1", instance, command, error, attempts, since}` each.

### Adapters (one per framework + db + ES library)

This codegen ships two targets:

| Target                        | Stack                                                                                                                                                                                                                                                                         | Output slug              |
|-------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------|
| `symfony-patchlevel-postgres` | Symfony 7 + PostgreSQL (event store, hash-chained) + MongoDB (read models)                                                                                                                                                                      | `generated/symfony`      |
| `symfony-eventsourcingdb`     | Symfony 7 + EventSourcingDB (event store) + MongoDB (read models); wire-compatible with the esdm-2-nimbus targets — subject `/<aggregate>/<id>`, type `domain.aggregate.event-name`, `{ payload, nimbusMeta }` data envelope — so a store is interchangeable between codegens | `generated/symfony-esdb` |

Every target — across codegens — emits the same HTTP contract (`POST /<context>/<command>`,
`GET /<context>/<query>`), so a client can't tell which backend is behind it. Each target writes
into its own subdirectory — `generated/<stack>/` (e.g. `generated/symfony`) — so multiple stacks
never collide.

New PHP targets (other frameworks, databases, or event stores) plug in by implementing
`Esdm\Generator\Adapter\Adapter` (`name`, `description`, `slug`, `generate`) and registering in
`AdapterRegistry`.

### What the Symfony adapter emits — ESDM kind → Symfony/PHP

| ESDM kind                                  | Generated code                                                                                                                                                                                                                                                                              |
|--------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `aggregate`                                | a pure state fold (`<Agg>State`) and a pure decider (`<Agg>::<command>()`: guards in, `DomainEvent`s out) |
| `event`                                    | a type constant, its schema (checked before the append) and its lifecycle |
| `command`                                  | command DTO + a method on the aggregate's application service                                                                                                                                                                                                                               |
| `read-model`                               | a projector that writes a MongoDB collection `rm_*` (insert, update, delete by the lifecycle of the event) |
| `query`                                    | a `GET` API endpoint reading the read model                                                                                                                                                                                                                                                 |
| `bounded-context`                          | a PSR-4 module (`src/<Context>/…`) + a REST controller                                                                                                                                                                                                                                      |
| `policy`                                   | a subscription that reacts to an event and sends a command (cross-aggregate EDA) |
| `state-machine` (ext, 0001)                | a `$status` field + apply-time transitions + decide guards on commands (illegal transition → 409)                                                                                                                                                                                           |
| `admits[].when` FEEL (ext, 0002)           | the FEEL predicate compiled to a precondition guard in the aggregate (violation → 409)                                                                                                                                                                                                      |
| `feature` (GWT)                            | an executable PHPUnit test over the decider (given, when, then, incl. rejection) per scenario |
| query parameters (ext, 0008)               | FEEL selector constraints, `page`/`pageSize`/`sort`, 400 on a misfit request; phone-book text sort. Every query answers `{items, total}` (lists page at 50, a lookup without a match is `{items: [], total: 0}`, not 404); without the annotation the constraints are prose and not applied |
| search index (ext, 0009)                   | word search over weighted fields (prefix, typo, second spelling, synonyms, light stemming), facets, distance; `hits` per item                                                                                                                                                               |
| `dynamic-consistency-boundary` (ext, 0007) | invariants over the instance's events, checked in one locked transaction (PostgreSQL) or under a bounded EventQL precondition with three attempts (EventSourcingDB); 409 `INVARIANT_VIOLATION`                                                                                              |
| `process-manager` (ext, 0006)              | instances and timers in MongoDB, deterministic command ids, commands sent through the app's own route after the commit |
| external-systems wiring (ext, 0010)        | a typed client per outbound system (auth, retry, log), event handlers that call it after the commit, and `/hooks/<system>/...` routes that check the token and send one command                                                                                                             |

It also emits the **domain-console contract** (esdm-extensions proposal 1003) — a small
HTTP surface for local work (`GET /_dev/catalog`, `GET /_dev/bpmn`, `GET /_dev/events`, plus CORS; on only
with `DEV_CONSOLE=true`, which `compose.override.yaml` sets)
that lets the stack-agnostic viewer **esdm-vue-reader** (sibling repo) drive the app:
fire commands, watch them become events, watch the async projections update — for verifying
behaviour before any end-user UI exists. The same viewer serves apps from every codegen; it
has a **Domain console** tab (commands / read models / event stream, with per-row lifecycle
views and a FEEL value picker) and an **Author (BPMN)** tab embedding the **bpmn.io** modeler
loaded with the app's own diagram (proposal 2001).

The non-mechanical bits ESDM does not encode (which command *creates* vs *mutates* vs
*deletes* an aggregate) are derived from a verb heuristic on the document name, overridable
with an `esdm-extensions.io/lifecycle` annotation.

### What differs between the two targets

Only the event store: its client, its append, its feed and its probe (`runtime/Stores/Postgres/`,
`runtime/Stores/Esdb/`). On EventSourcingDB an append carries the store's own preconditions
(`isSubjectPristine`, `isSubjectOnEventId`, `isEventQlQueryTrue` for a 0007 boundary). The app speaks
the v2 API of EventSourcingDB (1.3.0 or newer), so a proxy in front of the store must let the HTTP
method `QUERY` through. On PostgreSQL the
same conditions are checked in the transaction of the append, and the log is hash-chained: `ops verify`
audits the chain and exits 1 at the first row that was changed, deleted or reordered.

### Everything comes from the model — no manual-code seam

There is deliberately **no** hand-written-code escape hatch in the generated apps. Behavior that
would tempt one is modeled instead, in agreement with ESDM philosophy:

- Reactions ("whenever X happened, do Y") are **policies** — model documents, generated by every
  codegen of the family.
- Multi-step flows with external answers are modeled as processes: the answer comes back as a
  command and becomes an event.
- Integrations that leave the system (brokers, mail, external APIs) consume the **event stream**
  downstream; every state change is already an event, so consumers need nothing from the
  generated app.

This keeps the whole behavioral surface inside the model→code equivalence the codegens are held
to — nothing per-target, nothing written twice, nothing invisible to the model. (A per-aggregate
command/projection hook seam existed briefly and was removed for exactly this reason.)

## Quick start (everything is dockerized)

**From a BPMN diagram** — the headline path: a drawn process becomes a running app.

```sh
# 1. compile the BPMN to ESDM, then generate the Symfony app
bpmn-2-esdm examples/orders                                # authoring/order.bpmn → model/*.yaml
docker compose run --rm codegen generate examples/orders    # ESDM → runnable project

# 2. run it: PostgreSQL + write/query API + async projection worker
cd examples/orders/generated/symfony && docker compose up -d --build

# 3. drive the lifecycle (each command is event-sourced; read side is an async projection)
curl -s -XPOST localhost:8080/orders/place-order -d '{"customerName":"Acme","total":100}'
# or visually: run the esdm-vue-reader viewer and connect it to http://localhost:8080 —
# its Author (BPMN) tab shows the very diagram the app was generated from
```

**From an ESDM model** — for the YAML-authored example apps (todo, manufacturing):

```sh
docker compose run --rm codegen generate examples/todo
cd examples/todo/generated/symfony && docker compose up -d --build
curl -s -XPOST localhost:8080/tasks/add-task -d '{"title":"Buy milk"}'   # write side (event sourced)
curl -s localhost:8080/tasks/list-tasks                                  # read side (projection)
docker compose run --rm --no-deps api sh -c 'composer install -q && vendor/bin/phpunit'  # GWT scenarios as tests
```

For the visual tour, point the **esdm-vue-reader** viewer (sibling repo) at
`http://localhost:8080` — the app serves it the 1003 catalog, event stream and diagram, and the
generated stack allows CORS in dev so the viewer connects from its own origin. You can also run
the generator without Docker (`composer install && php bin/esdmgen generate examples/todo`) — it only
needs pure-PHP dependencies.

## Tests

```sh
scripts/test.sh            # every test of the core tier on real stores, in the PHP of the generated apps; needs Docker
scripts/test.sh --full     # both tiers
scripts/test.sh tests/Live/SearchTest.php
```

A test of the shared catalog (`blueprint/tests.json` in esdm-extensions) names its ID in a comment
`blueprint-test: <ID>`.

## Conformance

Implements blueprint 0.3 ([esdm-extensions/blueprint](https://github.com/r-sw-eet/esdm-extensions/blob/main/blueprint/BLUEPRINT.md)).

```sh
scripts/conformance.sh todo      # C4 against ../esdm-extensions/conformance
scripts/conformance-full.sh      # both conformance levels: C4, then level 2
```

`scripts/conformance-full.sh [app ...]` (default todo, directory, search, library, external-systems) is the one entry
point for both conformance levels: C4 (`scripts/conformance.sh <app>`, ports 1812x) per app, then level 2, the load
conformance of the sibling `../esdm-bench` (`esdm-bench conform --target <t>`, ports 18170/18179) on
both targets: concurrent writers, search narrowing, read-model indexes, odd inputs. Every target
must pass both. Exit code 0 on a pass, 1 on a failed check. `L2_ONLY=1` skips C4.

## Example apps (`examples/`)

Each app is a self-contained model plus its generated output: the first two are written as ESDM
YAML, the rest are **drawn as BPMN** (under `authoring/`) and compiled with `bpmn-2-esdm`. They get
progressively more complex to push the generator further.

| App                                                                                                       | Demonstrates                                                                                                                                                                                                                                                                                                                                                                               |
|-----------------------------------------------------------------------------------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `examples/todo`                                                                                           | one aggregate; commands/events; **two read models** from one log (active + a `deleted-tasks` archive); GWT scenarios; the 1003 console contract                                                                                                                                                                                                                                            |
| `examples/manufacturing`                                                                                  | RFQ→quote: **two bounded contexts** (intake, quoting), two aggregates, an event-driven **`policy`** (a website request auto-drafts a quote), numeric fields, status lifecycle, GWT                                                                                                                                                                                                         |
| `examples/orders`                                                                                         | **authored as BPMN** (proposal 2001): `authoring/order.bpmn` → `bpmn-2-esdm` → ESDM → code. State machine + FEEL guard (`ship-order when paidAmount >= total`) are derived from the flow graph + a condition expression                                                                                                                                                                    |
| `examples/commerce`                                                                                       | a two-pool collaboration (Sales + Warehouse) → **two contexts/aggregates**, two state machines, two FEEL guards, and a **cross-pool message flow → `policy`** (approving an order auto-registers a shipment)                                                                                                                                                                               |
| `examples/courses` | the shared example of the write side: one command with several events, invariants of an aggregate, commands bound to a boundary, a policy that sends two commands; its C4 scenario runs against both targets |
| `examples/directory`, `examples/search`, `examples/users`, `examples/trials`, `examples/external-systems` | the example models of esdm-extensions proposals 0008, 0009, 0007, 0006 and 0010, one each; their C4 scenarios run against both targets. The wiring files of 0010 sit in `examples/external-systems/external-systems/` (`--wiring` points elsewhere)                                                                                                                                        |
| `examples/factory`                                                                                        | **the big one** — a five-pool collaboration (Sales · Production · Quality Control · Warehouse · Accounting) → **5 contexts/aggregates**, 5 state machines, FEEL guards, a **quality-gate loop** (fail → rework → re-inspect) and an XOR credit decision, plus a **4-policy chain** threading an order all the way to a settled invoice. One `factory.bpmn`, editable in the **Author** tab |

> Generated code lives in `examples/<app>/generated/` and is disposable — never edit it by
> hand; change the model and regenerate.

## Authoring from BPMN (proposal 2001)

For a non-programmer audience, the ESDM model itself can be *generated* from a **BPMN** diagram
(drawn in any bpmn.io / Camunda Modeler editor) instead of hand-written.
[bpmn-2-esdm](https://github.com/r-sw-eet/bpmn-2-esdm) decomposes the diagram into the three ESDM
streams — core, [0001] state machine, [0002] FEEL — and writes them to `model/`, ready for
`generate`. It is a separate tool because its output is stack-agnostic ESDM: the same mapper feeds
every generator in the family, and this repo's own copy moved there.

```sh
bpmn-2-esdm examples/orders                               # examples/orders/authoring/*.bpmn → examples/orders/model/*.yaml
docker compose run --rm codegen generate examples/orders   # ESDM → runnable app (as usual)
```

The lifecycle and guards are read from the **sequence-flow graph**: a command's admissible source
states are the resulting states of its predecessor tasks, final states are those with no
downstream task, and a flow `conditionExpression` becomes a FEEL guard. Each **pool** becomes a
bounded-context + aggregate, and a **message flow across pools** becomes a `policy` (an event in
one context dispatching a command in another). Things BPMN cannot express (aggregate state names,
field types) ride on small `esdm:` extension hints. The diagram is editable in the
esdm-vue-reader viewer's **Author** tab. See `examples/commerce/authoring/commerce.bpmn` (the
two-pool example) and [proposal 2001 in esdm-extensions](https://github.com/r-sw-eet/esdm-extensions/blob/main/proposals/2001-bpmn-to-esdm-mapper.md).

## Layout

```
src/Lint/       esdm lint gate — validates the model before generation
src/Model/      parse ESDM YAML → resolved, framework-agnostic model
src/Feel/       FEEL subset compiler (proposal 0002) — parser, compiler, validator
src/Adapter/    target adapters (symfony-patchlevel-postgres, symfony-eventsourcingdb); Common/ holds the 0006 to 0010 compilers both share
runtime/        PHP copied into generated apps (stores, subscriptions, process managers, queries, external calls)
src/Console/    the `esdmgen` CLI (generate, targets)
bin/esdmgen     CLI entrypoint
examples/<name>/    model/ (ESDM input) · authoring/ (optional BPMN) · esdmgen.yaml · generated/<stack>/ (output)
docker/Dockerfile  the generator's own container image
compose.yaml    runs the dockerized generator
tests/          the generator's own tests, the shared vectors (tests/Vectors) and the tests on real stores (tests/Live)
```

## Status

All five example apps are generated and **verified end-to-end in Docker**: commands append events
to the PostgreSQL event store, the worker projects them asynchronously into read-model tables, and
the query API reads them back (eventually consistent). The BPMN-authored apps go the whole way from
a drawn diagram — `examples/factory` runs a single order across **five bounded contexts** (sales →
production → quality control → warehouse → accounting), through a **quality-gate loop** and a
**four-policy chain**, ending in a settled invoice; every state guard and FEEL condition was
checked live.

Redis (snapshots) and a message broker (RabbitMQ / Symfony Messenger) are deliberately **not**
required by this target — Postgres alone is the event store, projection store and subscription
cursor. They remain opt-in capabilities for future adapters.

## License

[MIT](LICENSE) © 2026 Ralf Süss

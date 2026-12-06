# esdm-2-symfony

A **code generator** that turns a business-process / domain model — authored as **BPMN**
(in the bundled bpmn.io editor) or as an [ESDM](https://www.esdm.io/) model (Event-Sourced
Domain Modeling — YAML documents describing an event-sourced domain) — into a **real,
runnable application**. This repo is the **PHP codegen** of the ESDM toolchain: it emits
a **Symfony** app that implements the model with **CQRS**, an **event-driven** read side and
**event sourcing**, with a choice of event store per target: **PostgreSQL** with
[patchlevel/event-sourcing](https://event-sourcing.patchlevel.io/) as the runtime, or
**EventSourcingDB** + **MongoDB** via the official
[EventSourcingDB PHP SDK](https://github.com/thenativeweb/eventsourcingdb-client-php),
with ideas borrowed from [Nimbus](https://nimbus.overlap.at/) and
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
| [esdm-extensions](https://github.com/r-sw-eet/esdm-extensions) | the **spec repo** this codegen implements — proposals 0001 (state machines), 0002 (FEEL rules), 0003 (BPMN→ESDM), 0004 (domain-console contract); owns the `esdm-extensions.io/*` namespace |
| esdm-vue-reader                                                | the stack-agnostic **domain console** — point it at a running generated app; it consumes the 0004 dev contract this codegen emits                                                           |

## Stack

The generator itself is pure PHP; the **emitted** apps run on this stack (linked to upstream
docs — no local doc mirror is kept):

| Layer                | Technology                                                                                                                                                                                                |
|----------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Model / input format | [ESDM](https://www.esdm.io/) + [esdm-extensions](https://github.com/r-sw-eet/esdm-extensions) proposals 0001–0004                                                                                         |
| Generator runtime    | [PHP](https://www.php.net/) 8.2+ · [Symfony Console](https://symfony.com/doc/current/components/console.html)                                                                                             |
| Generated app        | [Symfony 7](https://symfony.com/) — CQRS, async projections                                                                                                                                               |
| HTTP server          | [FrankenPHP](https://frankenphp.dev/) in worker mode (`dunglas/frankenphp` image, Symfony 7.4's built-in worker runner)                                                                                   |
| Event sourcing       | [patchlevel/event-sourcing](https://event-sourcing.patchlevel.io/) *or* the official [EventSourcingDB PHP SDK](https://github.com/thenativeweb/eventsourcingdb-client-php), per target                    |
| Persistence          | [Doctrine DBAL](https://www.doctrine-project.org/) on [PostgreSQL](https://www.postgresql.org/) *or* [EventSourcingDB](https://www.eventsourcingdb.io/) + [MongoDB](https://www.mongodb.com/), per target |

## How it works

```
BPMN diagram ─bpmn-2-esdm─▶ ESDM YAML ──lint──▶ parse ──▶ resolved Model ──map+emit──▶ runnable project
(authoring/)   (optional)   (model/)   (gate)   (framework-agnostic)                   (an adapter's output)
```

The model can be authored two ways — **drawn as BPMN** (then compiled to ESDM with
[bpmn-2-esdm](https://github.com/r-sw-eet/bpmn-2-esdm), proposal 0003) or **written as ESDM YAML**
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
background consoles (`app:subscription:lane`, `app:observe`, `app:process-managers`)
run from the same image with their own command, unchanged.

The image carries its own `HEALTHCHECK` on `GET /health` at the cadence every probe of the stack
has (interval 30 s, timeout 5 s, 3 retries, start period 120 s, start interval 1 s); without it the
api would inherit the base image's probe at Docker's defaults. Every long-running service of both
stacks (stores, api, workers) has `restart: unless-stopped`.

Worker mode keeps services alive across requests. The generated services hold no per-request
state (no statics, no mutable properties outside the consoles); the PostgreSQL target adds
`OpenTransactionGuard`, which rolls back any transaction a request left open on its long-lived
DBAL connections, so a leaked transaction (and its advisory locks) can never carry into the
next request. The EventSourcingDB SDK is required at `^1.6`, which closes a stream that a
caller stops reading early, so one shared client survives half-read streams.

To run an app's emitted GWT tests, add the dev dependencies in a throwaway container:
`docker compose run --rm --no-deps api sh -c 'composer install -q && vendor/bin/phpunit'`.

### Event order on PostgreSQL

Every reader of the PostgreSQL store (projections, policies, process managers, outbound handlers,
`/_dev/events`) follows the `eventstore` table by `id > cursor`. That is only safe when ids commit
in id order: an id drawn at insert time but committed after a higher one is skipped for good.
patchlevel's `DoctrineDbalStore` takes `pg_advisory_xact_lock(lock_id)` as the first statement of
every append transaction (`transactional()`; `locking` defaults to true in 3.22); the generator
sets `locking: true` and `lock_id` explicitly and requires `^3.22`. The hash-chain trigger takes
the same lock id (re-entrant inside the store's transaction), so it never orders against the
store. `php scripts/feed-order.php` proves it against a live stack: a held insert plus a
concurrent append, then 16 writers x 150 appends, each while a reader follows the feed.

### Subscription lanes on PostgreSQL

Both targets run the same subscription runner (`Fanout`, one `app:observe <id>` worker per
subscription) and the same `app:process-managers` worker; only the stream differs. On PostgreSQL
`EventStream` reads the events after the cursor in pages of at most `Budget::READ_AHEAD` and, at
the end of the events, waits for the store's `eventstore` notification. Every append is one
transaction under the append lock (advisory lock 4711), which keeps ids committing in id order,
and a 0007 boundary is checked inside that transaction. Each policy or process-manager command
is a send of its own, as on EventSourcingDB (below).

### Subscription lanes on EventSourcingDB

Each subscription is an `app:observe <id>` worker and the process managers share one
`app:process-managers` worker. Every request to the store is a round trip of its own, so a lane that
sends one per reaction can never do more reactions per second than the store answers requests.
The follow-up path is therefore built around the pass, not the event:

- **A lane takes every event that has arrived.** `EventStream` reads the observe stream itself and
  hands over what the socket holds (at most `Budget::READ_AHEAD`, the bound on the lane's memory),
  so a lane that fell behind catches up in bursts and an idle lane
  still gets each event as it arrives. Opening and reading the stream is a step under the failure
  rule (`Fanout::read`): a stream the store closed or cannot serve is read again after the rule's
  pause, anything else (a refused token, a malformed line) halts the lane's subscriptions on the
  third failure. An event is decoded inside its subscription's step for the same reason.
- **Each policy or process-manager command is a send of its own**, as on every target of the
  family. The durable cursor still moves once per burst, behind the last event handled; an event
  handled again after a crash is a no-op (below). A command the store refuses is therefore sent
  exactly three times before its subscription or instance halts (1002 section 6), a lost race is
  retried without a count, and a domain refusal is final after one send.
- **A process-manager pass sends its commands after its reactions.** A command leaves its
  instance's outbox only once the store took its write. The pending and due lookups read a page
  (`READ_AHEAD`) through an index on `process_instance`, and the next pass goes on behind the
  instance the last one stopped at.
- **A reaction handed in again has one effect.** Every command a policy or process manager sends
  carries its causation (`Causation::of(reactor, source event id, index)` for a policy, the outbox
  command's id for a process manager) into the events it writes (`nimbusMeta.causationid`, the
  field the nimbus and rust targets use). A mutate whose causation is already among its subject's
  events is done and writes nothing; a create mints its id from the causation (UUIDv5), so its
  second sending meets the subject it wrote and answers that id. A client cannot set a causation:
  it travels as a request attribute inside the process, never as a header.
- **A read model is handled event by event.** Its rows are in MongoDB, there is no store write to
  hold.

The store and MongoDB do not commit together, so delivery stays at least once: a crash between a
run's write and its cursor move hands those events in again, and the causation makes that a
no-op. What bounds a process pass after that is the one read per command that replays the
aggregate it decides on.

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
  building the command. On PostgreSQL the subscription engine holds the error state, the
  emitted `SubscriptionRetryStrategy` decides the retries and `LaneSubscriptionStore` takes a retry
  after a transient failure off the stored count; on EventSourcingDB the observe worker
  fans the stream out through `Fanout`. A restart resumes a halted subscription at its event.
- **Policies and process managers keep a lost race.** A policy rethrows `CONCURRENCY_CONFLICT`, so
  the subscription retries the event; a process manager keeps such a command in its outbox. Only
  a domain refusal is final.
- **A process instance halts on its own.** The commands of one instance go out strictly in order.
  A command that fails for a reason no retry gets past (anything but a lost race, an unreachable
  store or a domain refusal) is tried 3 times with the rule's backoff; then that instance halts
  with a `CRITICAL` log, applies and sends nothing more, and the manager's other instances go on.
- **Every subscription keeps a durable cursor.** EventSourcingDB policies store theirs in MongoDB
  (`subscription_cursors`), so a restart never replays history. A new process manager or handler
  starts at the feed's end, so the `api` service waits until the `process` worker is healthy,
  which it is once every start position is set.
- **`GET /health`** answers 200 with `status.subscriptions` `OK` or `HALTED` and
  `haltedSubscriptions`; `GET /health/subscriptions` lists every subscription. Both use the nimbus
  entry `{id, state, event: {id, type} | null, error, attempts, since}`, `state` one of `running`,
  `retrying`, `halted` (running: `event` and `error` null, `attempts` 0). The ids are the same on both targets: a
  projection `<read_model>_1`, a policy `<policy>`, `pm_<manager>_1`, `handler_<handler>_1`.
  A subscription that halted on a read names the position it could not read after, with the type
  `read-after`. Halted process instances are in `status.processes` (`OK`, `HALTED`, `ERROR` when the store cannot be asked) and
  `haltedProcesses`, one entry `{id: "pm_<manager>_1", instance, step, error, since}` each.

### Adapters (one per framework + db + ES library)

This codegen ships two targets:

| Target                        | Stack                                                                                                                                                                                                                                                                         | Output slug              |
|-------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------|
| `symfony-patchlevel-postgres` | Symfony 7 + patchlevel/event-sourcing + PostgreSQL (CQRS, ES, async projections; hash-chained event log)                                                                                                                                                                      | `generated/symfony`      |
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
| `aggregate`                                | `#[Aggregate]` root (`BasicAggregateRoot`) with `#[Id]`, factories, `#[Apply]`                                                                                                                                                                                                              |
| `event`                                    | `#[Event]` class, constructor-promoted from `data`                                                                                                                                                                                                                                          |
| `command`                                  | command DTO + a method on the aggregate's application service                                                                                                                                                                                                                               |
| `read-model`                               | `#[Projector]` (builds an `rm_*` table) + a query-side finder                                                                                                                                                                                                                               |
| `query`                                    | a `GET` API endpoint reading the read model                                                                                                                                                                                                                                                 |
| `bounded-context`                          | a PSR-4 module (`src/<Context>/…`) + a REST controller                                                                                                                                                                                                                                      |
| `policy`                                   | a patchlevel **processor** that reacts to an event and dispatches a command (cross-aggregate EDA)                                                                                                                                                                                           |
| `state-machine` (ext, 0001)                | a `$status` field + apply-time transitions + decide guards on commands (illegal transition → 409)                                                                                                                                                                                           |
| `admits[].when` FEEL (ext, 0002)           | the FEEL predicate compiled to a precondition guard in the aggregate (violation → 409)                                                                                                                                                                                                      |
| `feature` (GWT)                            | an executable PHPUnit `AggregateRootTestCase` (given→when→then, incl. rejection) per scenario                                                                                                                                                                                               |
| query parameters (ext, 0008)               | FEEL selector constraints, `page`/`pageSize`/`sort`, 400 on a misfit request; phone-book text sort. Every query answers `{items, total}` (lists page at 50, a lookup without a match is `{items: [], total: 0}`, not 404); without the annotation the constraints are prose and not applied |
| search index (ext, 0009)                   | word search over weighted fields (prefix, typo, second spelling, synonyms, light stemming), facets, distance; `hits` per item                                                                                                                                                               |
| `dynamic-consistency-boundary` (ext, 0007) | invariants over the instance's events, checked in one locked transaction (PostgreSQL) or under a bounded EventQL precondition with three attempts (EventSourcingDB); 409 `INVARIANT_VIOLATION`                                                                                              |
| `process-manager` (ext, 0006)              | a `process` worker: one ordered feed, durable instances and timers, deterministic command ids, commands sent through the app's own route after the commit                                                                                                                                   |
| external-systems wiring (ext, 0010)        | a typed client per outbound system (auth, retry, log), event handlers that call it after the commit, and `/hooks/<system>/...` routes that check the token and send one command                                                                                                             |

It also emits the **domain-console contract** (esdm-extensions proposal 0004) — a small
dev-only HTTP surface (`GET /_dev/catalog`, `GET /_dev/bpmn`, `GET /_dev/events`, plus CORS)
that lets the stack-agnostic viewer **esdm-vue-reader** (sibling repo) drive the app:
fire commands, watch them become events, watch the async projections update — for verifying
behaviour before any end-user UI exists. The same viewer serves apps from every codegen; it
has a **Domain console** tab (commands / read models / event stream, with per-row lifecycle
views and a FEEL value picker) and an **Author (BPMN)** tab embedding the **bpmn.io** modeler
loaded with the app's own diagram (proposal 0003).

The non-mechanical bits ESDM does not encode (which command *creates* vs *mutates* vs
*deletes* an aggregate) are derived from a verb heuristic on the document name, overridable
with an `esdm-extensions.io/lifecycle` annotation.

### What the EventSourcingDB adapter emits — the same kinds, a different runtime

The `symfony-eventsourcingdb` target keeps the app shape and HTTP surface identical but swaps
the runtime: an `aggregate` becomes a **pure state fold** (`<Agg>State::apply`) plus a **pure
decider** (`<Agg>::<command>()` — guards in, `DomainEvent`s out); the application service
replays the subject `/<aggregate>/<id>` from EventSourcingDB, runs the decider and appends
with a write precondition (`IsSubjectPristine` on create, `IsSubjectPopulated` on mutate —
violations map to 409). A `read-model` becomes a MongoDB projector (`rm_*` collection,
`_position` = last projected event id, applied only over an absent or older one) plus a finder; projections and `policy` reactions run in
a long-lived `app:observe` worker that reads the store's observe stream (`EventStream`). GWT `feature`s
compile to plain PHPUnit tests over the pure decider.

The **`symfony-patchlevel-postgres`** target additionally hash-chains its event log in-database
(pgcrypto, `BEFORE INSERT` trigger installed by the generated `app:eventstore:hashchain`
command); `app:eventstore:verify` audits the chain in pure SQL and exits non-zero at the first
tampered, deleted or reordered row.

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
`http://localhost:8080` — the app serves it the 0004 catalog, event stream and diagram, and the
generated stack allows CORS in dev so the viewer connects from its own origin. You can also run
the generator without Docker (`composer install && php bin/esdmgen generate examples/todo`) — it only
needs pure-PHP dependencies.

## Conformance

Implements blueprint 0.3 ([esdm-extensions/blueprint](https://github.com/r-sw-eet/esdm-extensions/blob/main/blueprint/BLUEPRINT.md)).

```sh
scripts/conformance.sh todo      # C4 against ../esdm-extensions/conformance (this runner is the oracle)
scripts/conformance-full.sh      # both conformance levels: C4, then level 2
```

`scripts/conformance-full.sh [app ...]` (default todo, directory, search, library) is the one entry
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
| `examples/todo`                                                                                           | one aggregate; commands/events; **two read models** from one log (active + a `deleted-tasks` archive); GWT scenarios; the 0004 console contract                                                                                                                                                                                                                                            |
| `examples/manufacturing`                                                                                  | RFQ→quote: **two bounded contexts** (intake, quoting), two aggregates, an event-driven **`policy`** (a website request auto-drafts a quote), numeric fields, status lifecycle, GWT                                                                                                                                                                                                         |
| `examples/orders`                                                                                         | **authored as BPMN** (proposal 0003): `authoring/order.bpmn` → `bpmn-2-esdm` → ESDM → code. State machine + FEEL guard (`ship-order when paidAmount >= total`) are derived from the flow graph + a condition expression                                                                                                                                                                    |
| `examples/commerce`                                                                                       | a two-pool collaboration (Sales + Warehouse) → **two contexts/aggregates**, two state machines, two FEEL guards, and a **cross-pool message flow → `policy`** (approving an order auto-registers a shipment)                                                                                                                                                                               |
| `examples/directory`, `examples/search`, `examples/users`, `examples/trials`, `examples/external-systems` | the example models of esdm-extensions proposals 0008, 0009, 0007, 0006 and 0010, one each; their C4 scenarios run against both targets. The wiring files of 0010 sit in `examples/external-systems/external-systems/` (`--wiring` points elsewhere)                                                                                                                                        |
| `examples/factory`                                                                                        | **the big one** — a five-pool collaboration (Sales · Production · Quality Control · Warehouse · Accounting) → **5 contexts/aggregates**, 5 state machines, FEEL guards, a **quality-gate loop** (fail → rework → re-inspect) and an XOR credit decision, plus a **4-policy chain** threading an order all the way to a settled invoice. One `factory.bpmn`, editable in the **Author** tab |

> Generated code lives in `examples/<app>/generated/` and is disposable — never edit it by
> hand; change the model and regenerate.

## Authoring from BPMN (proposal 0003)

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
two-pool example) and [proposal 0003 in esdm-extensions](https://github.com/r-sw-eet/esdm-extensions/blob/main/proposals/0003-bpmn-to-esdm-mapper.md).

## Layout

```
src/Lint/       esdm lint gate — validates the model before generation
src/Model/      parse ESDM YAML → resolved, framework-agnostic model
src/Feel/       FEEL subset compiler (proposal 0002) — parser, compiler, validator
src/Bpmn/       BPMN → ESDM mapper (proposal 0003) — parser + decomposition
src/Adapter/    target adapters (symfony-patchlevel-postgres, symfony-eventsourcingdb); Common/ holds the 0006 to 0010 compilers both share
runtime/        PHP copied into generated apps (query engine, process runner, external calls); autoloaded as App\ for the tests
src/Console/    the `esdmgen` CLI (generate, targets)
bin/esdmgen     CLI entrypoint
examples/<name>/    model/ (ESDM input) · authoring/ (optional BPMN) · esdmgen.yaml · generated/<stack>/ (output)
docker/Dockerfile  the generator's own container image
compose.yaml    runs the dockerized generator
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

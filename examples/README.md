# Examples

Self-contained example apps for this generator — one directory per model. Each
`examples/<app>/` holds the **source**: `model/*.esdm.yaml` (+ `*.statemachine.yaml`
and FEEL guards), an optional `authoring/*.bpmn`, and an `esdmgen.yaml` whose default target
is the one for PostgreSQL. The models are codegen-neutral — keep them in sync with
the equivalent apps in any other ESDM codegen.

Generate an app's runnable Symfony output for PostgreSQL into
its own **gitignored** `generated/symfony-postgres/` subdir:

```sh
# dockerized generator — recommended (local PHP lacks pdo_pgsql)
docker compose run --rm codegen generate examples/todo

# or the generator directly, if you have PHP + composer
php bin/esdmgen generate examples/todo
```

Apps authored as BPMN (`authoring/`) are mapped to `model/` with
[bpmn-2-esdm](https://github.com/r-sw-eet/bpmn-2-esdm) before they are generated here.

Or generate every app at once with the batch driver:

```sh
composer examples            # generate all: examples/<app>/generated/{symfony-postgres,symfony-esdb}/
composer smoke               # smoke gate: temp dir, fail loudly, write nothing
scripts/examples.sh [--check]  # same, without composer
```

Run a generated app — it brings its own PostgreSQL + api + worker stack:

```sh
cd examples/todo/generated/symfony-postgres && docker compose up -d --build
```

`generated/` is disposable — never edit it by hand; change the model and regenerate.

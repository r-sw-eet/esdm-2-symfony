<?php

declare(strict_types=1);

namespace App\Shared\Rows;

use App\Shared\Query\QueryEngine;
use App\Shared\Query\Vocabulary;
use App\Shared\Subscription\MongoSubscriptions;
use MongoDB\BSON\Document;
use MongoDB\Collection;
use MongoDB\Database;

/** One read model in the read store: its rows, with the sort copies and words kept beside the columns. */
final readonly class ReadTable
{
    /** Raised when the sort copy, the word rule or the stemmer gives other values for the same text. */
    private const DERIVED_VERSION = 1;

    /** Per collection the definition its rows follow, and how far an upgrade is. */
    public const MARKS = 'derived_fields';

    public const UPGRADE_BATCH = 500;

    /** Derived fields of this size go out at once: the store takes 16 MB, and a worker holds no batch of large rows. */
    private const UPGRADE_BYTES = 4_194_304;

    /** A delete is remembered for a day, and then until no event before it can be handled again. */
    public const DELETED_KEEP_MS = 86_400_000;
    public const DELETED_SWEEP_MS = 3_600_000;

    private const AS_ARRAYS = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    /**
     * @param list<string> $columns the first one is the key
     * @param list<array{0: array<string, int>, 1?: array<string, mixed>}> $indexes
     * @param list<string> $sorted the columns a list orders by as text
     * @param array<string, mixed>|null $search
     * @param array<string, string> $formerly the columns that had another name in an older release, by that name
     */
    public function __construct(
        private Database $database,
        public string $name,
        public string $subscription,
        public array $columns,
        private array $indexes,
        private array $sorted = [],
        private ?array $search = null,
        private bool $removes = false,
        private array $formerly = [],
    ) {
    }

    public function rows(): Collection
    {
        return $this->database->selectCollection($this->name);
    }

    /** @param array<string, mixed> $row the columns as the event gives them */
    public function insert(array $row, int $position): void
    {
        $row += QueryEngine::reindex($row, $this->sorted, $this->search);
        $deleted = $this->removes ? Rows::deleted($this->rows()) : null;
        $write = fn (array $more) => Rows::upsert($this->rows(), $this->columns[0], $row + $more, $position, $deleted);
        $this->search === null ? $write([]) : $this->words()->write((string) $row[$this->columns[0]], $position, $row, $write);
    }

    /** @param array<string, mixed> $set the columns the event states */
    public function update(string $key, array $set, int $position): void
    {
        $changed = array_map('strval', array_keys($set));
        $derived = [];
        $parts = QueryEngine::reindex($set, array_values(array_intersect($this->sorted, $changed)), $this->searched($changed));
        foreach ($parts as $part => $fields) {
            foreach ($fields as $field => $value) {
                $derived[$part . '.' . $field] = $value;
            }
        }
        $write = fn (array $more) => Rows::update($this->rows(), $this->columns[0], $key, $set + $derived + $more, $position);
        $this->searched($changed) === null ? $write([]) : $this->words()->write($key, $position, $parts, $write);
    }

    public function delete(string $key, int $position): void
    {
        $remove = fn () => Rows::delete($this->rows(), $this->columns[0], $key, $position, Rows::deleted($this->rows()));
        $this->search === null ? $remove() : $this->words()->remove($key, $position, $remove);
    }

    /** Names everything the sort copies and words depend on; weights, synonyms and facets apply when a query runs. */
    public function definition(): string
    {
        $parts = ['v' . self::DERIVED_VERSION];
        if ($this->sorted !== []) {
            $parts[] = 'sort ' . implode(',', $this->sorted);
        }
        if ($this->search !== null) {
            $parts[] = 'words ' . implode(',', array_column($this->search['fields'], 'field'));
            array_push($parts, ...array_keys(array_filter(['second' => $this->search['second'], 'stem' => $this->search['stemming']])));
        }

        return implode(' ', $parts);
    }

    /** Whether the rows have the fields of this release, so that answers miss none. */
    public function isUpgraded(): bool
    {
        return $this->mark() === $this->definition();
    }

    /** Both roles make the indexes. Rows whose columns have their old names get them first, from the worker. */
    public function ensureIndexes(): void
    {
        $this->ensureCollections();
        if (!$this->hasOldNames()) {
            Rows::ensureIndexes($this->rows(), $this->indexes);
        }
    }

    /**
     * Gives every row the derived fields of this release, unless the mark of the collection says it has them. It goes
     * on where an upgrade before it stopped, and two workers may do it at once.
     *
     * @param \Closure(string): void $log
     */
    public function upgrade(\Closure $log): void
    {
        $this->ensureCollections();
        if ($this->hasOldNames()) {
            $this->renameColumns();
        }
        Rows::ensureIndexes($this->rows(), $this->indexes);
        $marks = $this->database->selectCollection(self::MARKS, self::AS_ARRAYS);
        $definition = $this->definition();
        if ($this->mark() === $definition) {
            $this->settleWords();

            return;
        }
        $fresh = ['definition' => $definition, 'after' => null];
        $marks->updateOne(['_id' => $this->name], ['$setOnInsert' => ['upgrading' => $fresh]], ['upsert' => true]);
        $marks->updateOne(['_id' => $this->name, 'upgrading.definition' => ['$ne' => $definition]], ['$set' => ['upgrading' => $fresh]]);
        $after = $marks->findOne(['_id' => $this->name])['upgrading']['after'] ?? null;
        $log(sprintf('%s: upgrade of the rows to "%s" starts %s', $this->name, $definition, $after === null ? 'at the first row' : 'after ' . $after));
        $seen = 0;
        $last = null;
        do {
            $batch = $this->rows()->find($after === null ? [] : ['_id' => ['$gt' => $after]], ['sort' => ['_id' => 1], 'limit' => self::UPGRADE_BATCH] + self::AS_ARRAYS);
            $writes = [];
            $count = $bytes = 0;
            foreach ($batch as $row) {
                $count++;
                $last = $row['_id'];
                $derived = QueryEngine::reindex($row, $this->sorted, $this->search);
                $stored = array_intersect_key($row, $derived);
                ksort($stored);
                ksort($derived);
                // PHP takes "007" and "7" for equal without the third sign
                if ($stored !== $derived) {
                    // a row that a projection wrote since the read has its derived fields already
                    $set = Document::fromPHP($derived);
                    $writes[] = ['updateOne' => [['_id' => $row['_id'], Rows::POSITION => $row[Rows::POSITION] ?? null], ['$set' => $set]]];
                    $bytes += strlen((string) $set);
                }
                if ($bytes >= self::UPGRADE_BYTES) {
                    $this->rows()->bulkWrite($writes, ['ordered' => false]);
                    $writes = [];
                    $bytes = 0;
                }
            }
            if ($writes !== []) {
                $this->rows()->bulkWrite($writes, ['ordered' => false]);
            }
            $seen += $count;
            if ($count === self::UPGRADE_BATCH) {
                $after = $last;
                $marks->updateOne(['_id' => $this->name, 'upgrading.definition' => $definition], ['$max' => ['upgrading.after' => $after]]);
                if ($seen % (20 * self::UPGRADE_BATCH) === 0) {
                    $log(sprintf('%s: %d rows looked at', $this->name, $seen));
                }
            }
        } while ($count === self::UPGRADE_BATCH);
        $this->settleWords();
        // another release that upgrades to its own definition keeps its progress
        $marks->updateOne(['_id' => $this->name, 'upgrading.definition' => $definition], ['$set' => ['definition' => $definition], '$unset' => ['upgrading' => '']]);
        $log(sprintf('%s: upgrade done, %d rows looked at', $this->name, $seen));
    }

    /** Forgets the deletes older than a day that lie below the stored cursor, where no event is delivered again. */
    public function forgetDeletes(): void
    {
        $position = $this->removes ? (new MongoSubscriptions($this->database))->load($this->subscription) : null;
        if ($position !== null) {
            $at = (new \DateTimeImmutable('@' . (time() - intdiv(self::DELETED_KEEP_MS, 1000))))->format('Y-m-d\TH:i:s.v\Z');
            Rows::deleted($this->rows())->deleteMany(['at' => ['$lt' => $at], 'position' => ['$lt' => $position]]);
        }
    }

    /** Made at boot: the first write to a missing collection waits for the disk, and every lane behind it. */
    private function ensureCollections(): void
    {
        foreach (array_keys(array_filter(['_vocabulary' => $this->search !== null, '_deleted' => $this->removes])) as $part) {
            Rows::ensureCollection($this->database, $this->name . $part);
        }
    }

    private function words(): Vocabulary
    {
        return new Vocabulary($this->rows(), $this->columns[0], (array) $this->search);
    }

    private function mark(): ?string
    {
        return $this->database->selectCollection(self::MARKS)->findOne(['_id' => $this->name])['definition'] ?? null;
    }

    /** Makes the vocabulary equal to the words the rows hold, before the projections write. */
    private function settleWords(): void
    {
        if ($this->search !== null) {
            $this->words()->reconcile();
        }
    }

    /**
     * @param list<string> $changed
     * @return array<string, mixed>|null the search settings for these columns alone, null when none is searched
     */
    private function searched(array $changed): ?array
    {
        $fields = array_values(array_filter($this->search['fields'] ?? [], static fn (array $f): bool => in_array($f['field'], $changed, true)));

        return $fields === [] ? null : ['fields' => $fields] + (array) $this->search;
    }

    private function hasOldNames(): bool
    {
        if ($this->formerly === [] || $this->mark() !== null) {
            return false;
        }
        $old = array_map(static fn (string $name): array => [$name => ['$exists' => true]], array_keys($this->formerly));

        return $this->rows()->findOne(['$or' => $old], ['projection' => ['_id' => 1]]) !== null;
    }

    /** An index on an old name would hold one value for every row once the columns are renamed, so it goes first. */
    private function renameColumns(): void
    {
        foreach ($this->rows()->listIndexes() as $index) {
            if (array_intersect_key((array) $index->getKey(), $this->formerly) !== []) {
                $this->rows()->dropIndex($index->getName());
            }
        }
        $old = array_map(static fn (string $name): array => [$name => ['$exists' => true]], array_keys($this->formerly));
        $this->rows()->updateMany(['$or' => $old], ['$rename' => $this->formerly]);
    }
}

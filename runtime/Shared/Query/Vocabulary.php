<?php

declare(strict_types=1);

namespace App\Shared\Query;

use App\Shared\Rows\Rows;
use MongoDB\Collection;

/**
 * The words the rows of a search index hold (0009), one document per word in `<collection>_vocabulary`,
 * beside one version document. A reader keeps its copy until the version moves; a writer adds and drops
 * words by what the row holds after its write, read back, never by the event.
 */
final class Vocabulary
{
    /** A word is a string, so the version document can never be taken for one. */
    private const VERSION_ID = 0;
    private const WORD_DOCS = ['_id' => ['$type' => 'string']];
    private const PARTS = ['_words', '_second'];
    private const LOST = '_lost';
    private const UNANNOUNCED = 'unannounced';

    /** @var array<string, array{version: int, words: list<string>}> per vocabulary, the copy and its version */
    private static array $cached = [];

    /** @var array<string, bool> per vocabulary: the word set changed, or may have, since the version last moved */
    private static array $changed = [];

    private readonly Collection $vocabulary;

    /** @var list<string> where a row holds its words */
    private readonly array $paths;

    /** @param array<string, mixed> $search */
    public function __construct(private readonly Collection $rows, private readonly string $keyField, array $search)
    {
        $this->vocabulary = new Collection($this->rows->getManager(), $this->rows->getDatabaseName(), $this->rows->getCollectionName() . '_vocabulary');
        $paths = [];
        foreach ($search['fields'] as $field) {
            array_push($paths, ...array_map(static fn (string $part): string => $part . '.' . $field['field'], $search['second'] ? self::PARTS : [self::PARTS[0]]));
        }
        $this->paths = $paths;
    }

    /**
     * The stored words; the version is read before the words, so a change after that read moves it again.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $name = $this->vocabulary->getNamespace();
        $doc = $this->vocabulary->findOne(['_id' => self::VERSION_ID], ['typeMap' => ['root' => 'array']]);
        $version = (int) ($doc['version'] ?? 0);
        $hit = self::$cached[$name] ?? null;
        if ($hit !== null && $hit['version'] === $version) {
            return $hit['words'];
        }
        $words = [];
        foreach ($this->vocabulary->find(self::WORD_DOCS, ['projection' => ['_id' => 1], 'typeMap' => ['root' => 'array']]) as $word) {
            $words[] = (string) $word['_id'];
        }
        self::$cached[$name] = ['version' => $version, 'words' => $words];

        return $words;
    }

    /**
     * One write of a row: the vocabulary then gains and loses words by what the row holds when it is read back, so a
     * write the position guard refused adds none of the event's words. `$write` gets what to store beside the row:
     * the words it may give up, so that a failed attempt is settled by the next one, in whichever process.
     *
     * @param array<string, mixed> $derived the words of the columns that change
     * @param \Closure(array<string, mixed>): void $write
     */
    public function write(string $key, int $position, array $derived, \Closure $write): void
    {
        $before = $this->stored($key);
        $old = self::held($before);
        $given = self::lost($before);
        $repeated = $given !== null || ($before !== null && ($before['_position'] ?? -1) >= $position);
        $lost = ($given ?? []) + $old;
        $write($lost === [] || ($given === null && array_diff_key($old, self::held(self::planned($before, $derived))) === []) ? [] : [self::LOST => self::listed($lost)]);
        $after = $this->stored($key);
        $now = self::held($after);
        $this->add(self::listed($repeated ? $now : array_diff_key($now, $old)), $repeated);
        $this->drop(self::listed(array_diff_key($lost, $now)));
        if (self::lost($after) !== null) {
            $this->rows->updateOne([$this->keyField => $key, '_position' => $after['_position'] ?? null], ['$unset' => [self::LOST => '']]);
        }
        $this->announce($repeated);
    }

    /**
     * The removal of a row: its words go first, while the row still tells them, as if it were gone already. So an
     * attempt that fails half way is repeated whole.
     *
     * @param \Closure(): void $remove
     */
    public function remove(string $key, int $position, \Closure $remove): void
    {
        $before = $this->stored($key);
        if ($before !== null && ($before['_position'] ?? -1) < $position) {
            $this->drop(self::listed((self::lost($before) ?? []) + self::held($before)), [$this->keyField => ['$ne' => $key]]);
        }
        $remove();
        // a newer event may have written the row meanwhile
        $this->add(self::listed(self::held($this->stored($key))), true);
        $this->announce(true);
    }

    /**
     * Makes the vocabulary equal to the words the rows hold; run at start, before the projections write.
     */
    public function reconcile(): void
    {
        $held = Rows::words($this->rows, $this->paths);
        $known = [];
        foreach ($this->vocabulary->find(self::WORD_DOCS, ['projection' => ['_id' => 1], 'typeMap' => ['root' => 'array']]) as $doc) {
            $known[(string) $doc['_id']] = true;
        }
        foreach (array_chunk(self::listed(array_diff_key($held, $known)), 1000) as $missing) {
            $this->add($missing);
        }
        $this->drop(self::listed(array_diff_key($known, $held)));
        $this->announce(true);
    }

    /**
     * A numeric word is an integer key in a PHP array: the words as text again.
     *
     * @param array<array-key, true> $set
     * @return list<string>
     */
    private static function listed(array $set): array
    {
        return array_map('strval', array_keys($set));
    }

    /** @return array<string, mixed>|null the fields of a row that tell its words */
    private function stored(string $key): ?array
    {
        return $this->rows->findOne([$this->keyField => $key], [
            'projection' => ['_position' => 1, self::LOST => 1] + array_fill_keys(self::PARTS, 1),
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed> $derived
     * @return array<string, mixed>
     */
    private static function planned(?array $before, array $derived): array
    {
        $planned = [];
        foreach (self::PARTS as $part) {
            $planned[$part] = ($derived[$part] ?? []) + (array) ($before[$part] ?? []);
        }

        return $planned;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<array-key, true> the words the row holds, none without a row
     */
    private static function held(?array $row): array
    {
        $words = [];
        foreach (self::PARTS as $part) {
            foreach ((array) ($row[$part] ?? []) as $list) {
                $words += array_fill_keys((array) $list, true);
            }
        }

        return $words;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<array-key, true>|null the words an attempt that is not settled yet gave up, null when there is none
     */
    private static function lost(?array $row): ?array
    {
        return isset($row[self::LOST]) ? array_fill_keys($row[self::LOST], true) : null;
    }

    /**
     * Called by the lane that just wrote the row holding the words; it also clears the mark of a drop in
     * flight, which then finds its mark gone and keeps the word.
     *
     * @param list<string> $words
     * @param bool $repeated most of them are there already, so only the others are written
     */
    private function add(array $words, bool $repeated = false): void
    {
        if ($repeated && $words !== []) {
            $known = $this->vocabulary->distinct('_id', ['_id' => ['$in' => $words], 'leaving' => ['$exists' => false]]);
            $words = array_values(array_diff($words, $known));
        }
        if ($words === []) {
            return;
        }
        $upsert = static fn (string|int $id, array $update): array => ['updateOne' => [['_id' => $id], $update, ['upsert' => true]]];
        $added = null;
        try {
            $added = $this->vocabulary->bulkWrite([
                ...array_map(static fn (string $word): array => $upsert($word, ['$unset' => ['leaving' => '']]), $words),
                // a worker that dies before it announces leaves this mark for the next attempt or boot
                $upsert(self::VERSION_ID, ['$set' => [self::UNANNOUNCED => true]]),
            ], ['ordered' => false])->getUpsertedCount();
        } finally {
            // an answer that never came may have added words all the same
            if ($added !== 0) {
                self::$changed[$this->vocabulary->getNamespace()] = true;
            }
        }
    }

    /**
     * Drops words no row holds any more. A row that takes a word in between clears its mark and keeps it.
     * Every drop runs to its end before a failure is told, so a retry never meets one still in flight.
     *
     * @param list<string> $words
     * @param array<string, mixed> $others the rows that may hold them, every one unless told
     */
    private function drop(array $words, array $others = []): void
    {
        if ($words === []) {
            return;
        }
        $failure = null;
        foreach ($words as $word) {
            try {
                $this->dropWord($word, $others + ['$or' => array_map(static fn (string $path): array => [$path => $word], $this->paths)]);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param array<string, mixed> $holding */
    private function dropWord(string $word, array $holding): void
    {
        $holds = fn (): bool => $this->rows->findOne($holding, ['projection' => ['_id' => 1]]) !== null;
        if ($holds()) {
            return;
        }
        $mark = bin2hex(random_bytes(16));
        if ($this->vocabulary->updateOne(['_id' => $word], ['$set' => ['leaving' => $mark]])->getMatchedCount() === 0 || $holds()) {
            return;
        }
        $this->vocabulary->updateOne(['_id' => self::VERSION_ID], ['$set' => [self::UNANNOUNCED => true]], ['upsert' => true]);
        $dropped = null;
        try {
            $dropped = $this->vocabulary->deleteOne(['_id' => $word, 'leaving' => $mark])->getDeletedCount();
        } finally {
            if ($dropped !== 0) {
                self::$changed[$this->vocabulary->getNamespace()] = true;
            }
        }
    }

    /** Moves the version after a change of the word set, so every reader drops its copy. */
    private function announce(bool $repeated): void
    {
        $name = $this->vocabulary->getNamespace();
        $mark = [self::UNANNOUNCED => true];
        if (!(self::$changed[$name] ?? false) && !($repeated && $this->vocabulary->findOne(['_id' => self::VERSION_ID] + $mark) !== null)) {
            return;
        }
        $this->vocabulary->updateOne(['_id' => self::VERSION_ID], ['$inc' => ['version' => 1], '$unset' => [self::UNANNOUNCED => '']], ['upsert' => true]);
        self::$changed[$name] = false;
    }
}

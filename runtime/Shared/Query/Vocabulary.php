<?php

declare(strict_types=1);

namespace App\Shared\Query;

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
    private const WORDS = '_words';

    /** @var array<string, array{version: int, words: list<string>}> per vocabulary, the copy and its version */
    private static array $cached = [];

    /** @var array<string, array<string, array<string, true>>> per vocabulary and row key: the words a write not yet settled gave up */
    private static array $open = [];

    /** @var array<string, bool> per vocabulary: the word set changed, or may have, since the version last moved */
    private static array $changed = [];

    public static function of(Collection $rows): Collection
    {
        return new Collection($rows->getManager(), $rows->getDatabaseName(), $rows->getCollectionName() . '_vocabulary');
    }

    /**
     * The stored words; the version is read before the words, so a change after that read moves it again.
     *
     * @return list<string>
     */
    public static function words(Collection $vocabulary): array
    {
        $name = $vocabulary->getNamespace();
        $doc = $vocabulary->findOne(['_id' => self::VERSION_ID], ['typeMap' => ['root' => 'array']]);
        $version = (int) ($doc['version'] ?? 0);
        $hit = self::$cached[$name] ?? null;
        if ($hit !== null && $hit['version'] === $version) {
            return $hit['words'];
        }
        $words = [];
        foreach ($vocabulary->find(self::WORD_DOCS, ['projection' => ['_id' => 1], 'typeMap' => ['root' => 'array']]) as $word) {
            $words[] = (string) $word['_id'];
        }
        self::$cached[$name] = ['version' => $version, 'words' => $words];

        return $words;
    }

    /**
     * One write of a row: `$write` changes it in one step; the vocabulary then gains and loses words by
     * what the row holds when read back. A write the position guard refused adds none of the event's words.
     *
     * @param \Closure(): void $write
     */
    public static function write(Collection $rows, Collection $vocabulary, string $keyField, string $key, \Closure $write): void
    {
        $name = $vocabulary->getNamespace();
        $old = self::held($rows, $keyField, $key);
        // an entry still open is a failed attempt: its write may have landed, so every word settles again
        $retried = self::$open[$name][$key] ?? null;
        $lost = ($retried ?? []) + $old;
        self::$open[$name][$key] = $lost;
        $write();
        $now = self::held($rows, $keyField, $key);
        self::add($vocabulary, self::listed($retried !== null ? $now : array_diff_key($now, $old)));
        self::drop($rows, $vocabulary, self::listed(array_diff_key($lost, $now)));
        unset(self::$open[$name][$key]);
        self::announce($vocabulary);
    }

    /** Makes the vocabulary equal to the words the rows hold; run at start, before the projections write. */
    public static function reconcile(Collection $rows, Collection $vocabulary): void
    {
        $held = [];
        foreach ($rows->distinct(self::WORDS) as $word) {
            $held[(string) $word] = true;
        }
        $known = [];
        foreach ($vocabulary->find(self::WORD_DOCS, ['projection' => ['_id' => 1], 'typeMap' => ['root' => 'array']]) as $doc) {
            $known[(string) $doc['_id']] = true;
        }
        foreach (array_chunk(self::listed(array_diff_key($held, $known)), 1000) as $missing) {
            self::add($vocabulary, $missing);
        }
        self::drop($rows, $vocabulary, self::listed(array_diff_key($known, $held)));
        self::$changed[$vocabulary->getNamespace()] = true;
        self::announce($vocabulary);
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

    /** @return array<string, true> the words the row stores, none without a row */
    private static function held(Collection $rows, string $keyField, string $key): array
    {
        $row = $rows->findOne([$keyField => $key], ['projection' => [self::WORDS => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        $words = [];
        foreach ((array) ($row[self::WORDS] ?? []) as $word) {
            $words[(string) $word] = true;
        }

        return $words;
    }

    /**
     * Called by the lane that just wrote the row holding the words; it also clears the mark of a drop in
     * flight, which then finds its mark gone and keeps the word.
     *
     * @param list<string> $words
     */
    private static function add(Collection $vocabulary, array $words): void
    {
        if ($words === []) {
            return;
        }
        $added = null;
        try {
            $added = $vocabulary->bulkWrite(
                array_map(static fn (string $word): array => ['updateOne' => [['_id' => $word], ['$unset' => ['leaving' => '']], ['upsert' => true]]], $words),
                ['ordered' => false],
            )->getUpsertedCount();
        } finally {
            // an answer that never came may have added words all the same
            if ($added !== 0) {
                self::$changed[$vocabulary->getNamespace()] = true;
            }
        }
    }

    /**
     * Drops words no row holds any more. A row that takes a word in between clears its mark and keeps it.
     * Every drop runs to its end before a failure is told, so a retry never meets one still in flight.
     *
     * @param list<string> $words
     */
    private static function drop(Collection $rows, Collection $vocabulary, array $words): void
    {
        $failure = null;
        foreach ($words as $word) {
            try {
                self::dropWord($rows, $vocabulary, $word);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function dropWord(Collection $rows, Collection $vocabulary, string $word): void
    {
        $holds = static fn (): bool => $rows->findOne([self::WORDS => $word], ['projection' => ['_id' => 1]]) !== null;
        if ($holds()) {
            return;
        }
        $mark = bin2hex(random_bytes(16));
        if ($vocabulary->updateOne(['_id' => $word], ['$set' => ['leaving' => $mark]])->getMatchedCount() === 0 || $holds()) {
            return;
        }
        $dropped = null;
        try {
            $dropped = $vocabulary->deleteOne(['_id' => $word, 'leaving' => $mark])->getDeletedCount();
        } finally {
            if ($dropped !== 0) {
                self::$changed[$vocabulary->getNamespace()] = true;
            }
        }
    }

    /** Moves the version after a change of the word set, so every reader drops its copy. */
    private static function announce(Collection $vocabulary): void
    {
        $name = $vocabulary->getNamespace();
        if (!(self::$changed[$name] ?? false)) {
            return;
        }
        self::$changed[$name] = false;
        try {
            $vocabulary->updateOne(['_id' => self::VERSION_ID], ['$inc' => ['version' => 1]], ['upsert' => true]);
        } catch (\Throwable $e) {
            self::$changed[$name] = true;

            throw $e;
        }
    }
}

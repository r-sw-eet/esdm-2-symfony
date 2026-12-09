<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Tests\Live\App;
use Esdm\Generator\Tests\Live\LiveTestCase;

/** The shared vectors of what a store writes and how it is read. */
final class StoreVectorsTest extends LiveTestCase
{
    // blueprint-test: V.store-time
    public function testTheTimeOfAnEvent(): void
    {
        $suite = Vectors::load('store-time');
        $answers = static fn (array $of): array => array_column($of['cases'], 'input');
        Vectors::checkAll($suite, self::inApp(App::ESDB, <<<'PHP'
        return array_map(static fn (array $i): array => ['value' => App\Shared\Process\Core::event(StoredEvent::fromArray(['id' => '1', 'subject' => '/a/1', 'type' => 't', 'time' => $i['time'], 'data' => new stdClass()]))['time']], $input);
        PHP, $answers($suite)));

        // PostgreSQL keeps microseconds: what has more digits can never stand in the store
        $held = ['cases' => array_values(array_filter($suite['cases'], static fn (array $case): bool => preg_match('/\.\d{7,}/', $case['input']['time']) !== 1))] + $suite;
        Vectors::checkAll($held, self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        return array_map(static function (int $n, array $i): array {
            change(sprintf("INSERT INTO eventstore (source, subject, type, payload, correlation_id, time) VALUES ('s', '/a/%d', 't', '{}', 'c', '%s')", $n, $i['time']));
            foreach (store()->load('/a/' . $n) as $event) {
                return ['value' => App\Shared\Process\Core::event($event)['time']];
            }
            return ['value' => null];
        }, array_keys($input), $input);
        PHP, $answers($held)));
    }

    // blueprint-test: V.hash-chain
    public function testTheTriggerOfTheStoreHashesTheChain(): void
    {
        $suite = Vectors::load('hash-chain');
        // the text of `data` as the file has it: an empty object is no empty list
        $data = array_map(static fn (object $case): string => json_encode($case->input->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), json_decode((string) file_get_contents(Vectors::FOLDER . 'hash-chain.json'))->cases);
        [$answers, $verified] = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        $text = static fn (?string $value): string => $value === null ? 'NULL' : "'" . str_replace("'", "''", $value) . "'";
        $answers = [];
        foreach ($input['cases'] as $n => $i) {
            change(sprintf(
                'INSERT INTO eventstore (id, source, subject, type, payload, correlation_id, causation_id, time) VALUES (%d, %s)',
                $i['id'],
                implode(', ', array_map($text, [$i['source'], $i['subject'], $i['type'], json_encode(App\Shared\EventStore\Json::decode($input['data'][$n]), JSON_THROW_ON_ERROR), $i['correlation'], $i['causation'], $i['time']])),
            ));
            $row = sql('SELECT predecessor_hash, hash FROM eventstore WHERE id = ' . (int) $i['id'])[0];
            $answers[] = ['value' => ['predecessorHash' => $row['predecessor_hash'], 'hash' => $row['hash']]];
        }
        $got = ops('verify');
        return [$answers, [$got['code'], $got['answer']]];
        PHP, ['cases' => array_column($suite['cases'], 'input'), 'data' => $data]);
        Vectors::checkAll($suite, $answers);
        self::assertSame([0, ['intact' => true, 'brokenAt' => null, 'checked' => count($suite['cases']), 'unchecked' => 0]], $verified);
    }
}

<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The app of `courses`: several events of one command, invariants, bound commands and a policy with several commands. */
final class CoursesTest extends LiveTestCase
{
    private const MODEL = 'model/courses.esdm.yaml';

    private const APP = <<<'PHP'
    use Kit\Sender;
    define('POLICY', 'policy_bill_and_tell_1');
    define('OPENED', 'courses.course.course-opened');
    define('BOOKED', 'courses.enrolment.seat-booked');
    $open = static fn (array $data = []): array => post('/enrolment/open-course', $data + ['title' => 'Yoga', 'seats' => 5, 'minimum' => 1]);
    $opened = static fn (array $data = []): string => $open($data)['body']['id'];
    $book = static fn (string $course, string $student, mixed $price = 10): array => post('/enrolment/book-seat', ['course' => $course, 'student' => $student, 'price' => $price]);
    $code = static fn (array $a): int|string => $a['status'] === 200 ? 200 : implode(' ', array_filter([$a['status'], $a['body']['details']['errorCode'], $a['body']['details']['invariant'] ?? null]));
    $send = static fn (string $name, array $data): int|string => $code(post('/enrolment/' . $name, $data));
    $types = static fn (): array => array_map(static fn (StoredEvent $e): string => substr((string) strrchr($e->type, '.'), 1), events());
    $data = static fn (string $type, string $field): array => array_map(static fn (StoredEvent $e): mixed => $e->payload[$field] ?? null, events($type));
    $state = static fn (string $id): array => [status($id)['state'], status($id)['attempts']];
    $list = static fn (string $name): array => get('/enrolment/' . $name . '?pageSize=200')['body']['items'];
    $lines = static fn (string $text): array => array_values(array_filter(Kit\printed(), static fn (string $l): bool => str_contains($l, $text)));
    /** The first sends of the second command of the policy fail with an error that counts. */
    $failing = static function (int $times): void {
        Sender::$first = static function (string $type) use ($times): void {
            if (str_ends_with($type, 'add-notice') && nth('failed') <= $times) {
                throw new RuntimeException('no');
            }
        };
    };
    boot();
    started();

    PHP;

    private const DELETE = ['esdm-extensions.io/lifecycle: mutate', 'esdm-extensions.io/lifecycle: delete'];

    private const CHEAP = [
        "name: invoice\nscope: { domain: courses, boundedContext: office }\n",
        "name: invoice\nmetadata: { annotations: { esdm-extensions.io/lang: feel } }\nscope: { domain: courses, boundedContext: office }\ninvariants: [{ name: cheap, rule: price < 100 }]\n",
    ];

    // blueprint-test: R9-1.several-events-are-one-write
    #[DataProvider('targets')]
    public function testTheEventsOfOneCommandAreStoredTogetherOrNotAtAll(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $refused = $send('close-course', ['id' => $id, 'minimum' => 99]);
        $after = count(events());
        $head = store()->head();
        $GLOBALS['appends'] = [];
        $closed = $send('close-course', ['id' => $id, 'minimum' => 3]);
        return [$refused, $after, $closed, array_slice($types(), 1), store()->head() - $head, $GLOBALS['appends']];
        PHP, files: self::beforeAppend($target, '$GLOBALS[\'appends\'][] = count($events);'));
        self::assertSame(['409 INVARIANT_VIOLATION the-minimum-fits-the-seats', 1, 200, ['minimum-changed', 'course-closed'], 2, [2]], $got);
    }

    // blueprint-test: R9-1.only-the-last-event-deletes
    #[DataProvider('targets')]
    public function testOnlyTheLastEventOfADeleteRemovesTheRow(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $pid = feed('courses_1');
        $send('change-minimum', ['id' => $id, 'minimum' => 2]);
        settled('courses_1');
        $changed = array_column($list('list-courses'), 'minimum');
        $closed = $send('close-course', ['id' => $id, 'minimum' => 3]);
        settled('courses_1');
        stop($pid);
        return [$changed, $closed, $list('list-courses')];
        PHP, [self::DELETE]);
        self::assertSame([[2], 200, []], $got);
    }

    // blueprint-test: R9-2.broken-invariant-stores-nothing
    #[DataProvider('targets')]
    public function testACommandThatWouldBreakAnInvariantStoresNothing(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $told = static fn (array $a): array => [$a['status'], $a['body']['message'], $a['body']['details']];
        $low = $told($open(['seats' => 0, 'minimum' => 0]));
        $both = $told($open(['seats' => 0, 'minimum' => 5]));
        $id = $opened();
        return [$low, $both, $told(post('/enrolment/change-minimum', ['id' => $id, 'minimum' => 6])), $send('change-minimum', ['id' => $id, 'minimum' => 5]), $types()];
        PHP);
        $seats = [409, 'open-course breaks a-course-has-seats', ['errorCode' => 'INVARIANT_VIOLATION', 'command' => 'open-course', 'invariant' => 'a-course-has-seats']];
        $minimum = [409, 'change-minimum breaks the-minimum-fits-the-seats', ['errorCode' => 'INVARIANT_VIOLATION', 'command' => 'change-minimum', 'invariant' => 'the-minimum-fits-the-seats']];
        self::assertSame([$seats, $seats, $minimum, 200, ['course-opened', 'minimum-changed']], $got);
    }

    // blueprint-test: R9-2.null-does-not-hold
    #[DataProvider('targets')]
    public function testAnInvariantThatGivesNullIsBroken(string $target): void
    {
        $refused = '409 INVARIANT_VIOLATION a-course-has-seats';
        self::assertSame([$refused, $refused, 200], self::courses($target, <<<'PHP'
        return [$code($open()), $code($open(['details' => new stdClass()])), $code($open(['details' => ['rooms' => 1]]))];
        PHP, [['rule: seats >= 1', 'rule: details.rooms >= 1']]));
    }

    // blueprint-test: R9-2.lost-race-judges-again
    #[DataProvider('targets')]
    public function testAfterALostRaceTheInvariantsJudgeTheNewState(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $tries = 0;
        $GLOBALS['rival'] = static function () use (&$tries, $id): void {
            if (++$tries === 1) {
                append('/course/' . $id, OPENED, ['id' => $id, 'title' => 'Yoga', 'seats' => 2, 'minimum' => 0, 'status' => 'open']);
            }
        };
        return [$send('change-minimum', ['id' => $id, 'minimum' => 4]), $types()];
        PHP, files: self::beforeAppend($target, 'isset($GLOBALS[\'rival\']) && $GLOBALS[\'rival\']();'));
        self::assertSame(['409 INVARIANT_VIOLATION the-minimum-fits-the-seats', ['course-opened', 'course-opened']], $got);
    }

    // blueprint-test: R9-2.stored-events-are-not-judged
    #[DataProvider('targets')]
    public function testStoredEventsThatBreakAnInvariantStayReadable(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        append('/course/old', OPENED, ['id' => 'old', 'title' => 'Old', 'seats' => 1, 'minimum' => 9, 'status' => 'open']);
        $pid = feed('courses_1');
        settled('courses_1');
        stop($pid);
        return [array_column($list('list-courses'), 'minimum'), $state('courses_1'), $send('change-details', ['id' => 'old', 'details' => new stdClass()]), $send('change-minimum', ['id' => 'old', 'minimum' => 1])];
        PHP);
        self::assertSame([[9], ['running', 0], '409 INVARIANT_VIOLATION the-minimum-fits-the-seats', 200], $got);
    }

    // blueprint-test: R9-3.every-event-sends-every-command
    #[DataProvider('targets')]
    public function testEveryEventOfAPolicySendsEveryCommand(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        $book($course, 's1');
        post('/enrolment/book-guest', ['course' => $course, 'student' => 's2', 'price' => 20]);
        $at = array_map(static fn (StoredEvent $e): string => $e->id, array_slice(events(), 1));
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        $causes = static fn (string $type): array => array_map(static fn (StoredEvent $e): array => [$e->payload['student'], str_replace([':' . $at[0] . ':', ':' . $at[1] . ':'], [':first:', ':second:'], (string) $e->causationId)], events($type));
        $sorted = static function (array $list): array { sort($list); return $list; };
        return [$sorted($causes('courses.invoice.invoice-raised')), $sorted($causes('courses.notice.notice-written'))];
        PHP);
        $of = static fn (int $index): array => [['s1', 'policy_bill_and_tell_1:first:' . $index], ['s2', 'policy_bill_and_tell_1:second:' . $index]];
        self::assertSame([$of(0), $of(1)], $got);
    }

    // blueprint-test: R9-3.refused-command-does-not-stop-the-next
    #[DataProvider('targets')]
    public function testARefusedCommandOfAPolicyDoesNotStopTheNextOne(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        $book($course, 's1', 500);
        $id = events(BOOKED)[0]->id;
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$state(POLICY), array_slice($types(), 2), count($lines('refused')), count($lines(POLICY . ':' . $id . ':0'))];
        PHP, [self::CHEAP]);
        self::assertSame([['running', 0], ['notice-written'], 1, 1], $got);
    }

    // blueprint-test: R9-3.retry-sends-only-what-is-missing
    #[DataProvider('targets')]
    public function testARetryOfAPolicyRepeatsNoCommandThatTookEffect(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $failing(2);
        $course = $opened();
        $book($course, 's1');
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [array_slice($types(), 2), status(POLICY)['state'], count(array_keys(noted(), 'failed', true))];
        PHP);
        self::assertSame([['invoice-raised', 'notice-written'], 'running', 3], $got);
    }

    // blueprint-test: R10-7.refused-command-before-a-failing-one
    #[DataProvider('targets')]
    public function testARefusedCommandIsPassedAgainWhenTheNextOneFails(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $failing(2);
        $course = $opened();
        $book($course, 's1', 500);
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$state(POLICY), array_slice($types(), 2)];
        PHP, [self::CHEAP]);
        self::assertSame([['running', 0], ['notice-written']], $got);
    }

    // blueprint-test: R9-18.field-nothing-gives-has-its-default
    #[DataProvider('targets')]
    public function testACommandFieldThatNothingGivesTakesItsDefault(string $target): void
    {
        self::assertSame(['Your seat is paid for.'], self::courses($target, <<<'PHP'
        $book($opened(), 's1');
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return $data('courses.notice.notice-written', 'text');
        PHP));
    }

    // blueprint-test: R9-4.false-constraint-ends-the-reaction
    #[DataProvider('targets')]
    public function testAPolicyDoesNothingForAnEventItsConstraintDoesNotHoldFor(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        $book($course, 's1', 0);
        $free = events(BOOKED)[0]->id;
        $book($course, 's2', 1);
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        $told = $lines('only-paid-seats');
        return [$data('courses.invoice.invoice-raised', 'student'), $data('courses.notice.notice-written', 'student'), $state(POLICY), stored()->load(POLICY) >= store()->head() - 2,
            count($told), str_contains($told[0] ?? '', 'INFO') && preg_match('/\b' . $free . '\b/', $told[0] ?? '') === 1];
        PHP);
        self::assertSame([['s2'], ['s2'], ['running', 0], true, 1, true], $got);
    }

    // blueprint-test: R9-4.null-does-not-hold
    #[DataProvider('targets')]
    public function testAConstraintOfAPolicyThatGivesNullDoesNotHold(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        post('/enrolment/book-guest', ['course' => $course, 'student' => 's1']);
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$types(), count(sent()), $state(POLICY), count($lines('only-paid-seats'))];
        PHP, [[
            "    price: { type: number, default: 0 }\n  required: [booking, course, student, price]",
            "    price: { type: number }\n  required: [booking, course, student]",
        ]]);
        self::assertSame([['course-opened', 'guest-booked'], 0, ['running', 0], 1], $got);
    }

    // blueprint-test: R9-5.bound-command-writes-its-own-stream
    #[DataProvider('targets')]
    public function testACommandOfABoundaryWritesAStreamOfItsOwn(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        $first = $book($course, 's1');
        $none = $book('nowhere', 's1');
        $again = $book($course, 's1');
        $id = $first['body']['id'];
        return [
            [$first['status'], array_keys($first['body'])],
            array_map(static fn (StoredEvent $e): array => [$e->subject === '/enrolment/' . $id, $e->payload['booking'] === $id, $e->payload['channel']], events(BOOKED)),
            [$none['status'], $none['body']['message']],
            [$again['status'], $again['body']['details']['invariant'], $again['body']['details']['boundary']],
        ];
        PHP);
        self::assertSame([[200, ['id']], [[true, true, 'web']], [409, 'book-seat breaks the-course-exists of booking'], [409, 'one-seat-at-a-time', 'one-seat-per-student']], $got);
    }

    // blueprint-test: R9-5.last-seat-goes-to-one-of-eight
    #[DataProvider('targets')]
    public function testTheLastSeatGoesToOneOfEight(string $target): void
    {
        $path = 'src/Shared/EventStore/EventStore.php';
        // nobody writes before all eight have read the boundary
        $held = preg_replace('/function append\([^\n]*\): void\n    \{\n/', "$0        (\$GLOBALS['beforeAppend'] ?? static fn () => null)();\n", App::files('courses', $target)[$path], -1, $count);
        self::assertSame(1, $count);
        [$codes, $stored, $raced] = self::courses($target, <<<'PHP'
        $course = $opened(['seats' => 1]);
        $GLOBALS['beforeAppend'] = static function (): void {
            $GLOBALS['beforeAppend'] = null;
            note('has read');
            until(static fn (): bool => count(noted()) === 8, 30_000);
        };
        $calls = [];
        for ($n = 0; $n < 8; $n++) {
            $calls[] = static fn (): int|string => $send($n % 2 === 0 ? 'book-seat' : 'book-guest', ['course' => $course, 'student' => 's' . $n, 'price' => 1]);
        }
        return [together($calls), count(events()) - 1, count(noted())];
        PHP, files: [$path => $held]);
        self::assertSame([1, 1, 8], [count(array_keys($codes, 200, true)), $stored, $raced]);
        foreach (array_filter($codes, is_string(...)) as $refused) {
            self::assertMatchesRegularExpression('/^409 (INVARIANT_VIOLATION|CONCURRENT_WRITE)/', $refused);
        }
        self::assertCount(7, array_filter($codes, is_string(...)));
    }

    public function testAnEventOnABoundaryThatIsTooLargeForTheStoreIs413(): void
    {
        $got = self::courses(App::ESDB, <<<'PHP'
        $course = $opened();
        $noted = static fn (string $note): array => post('/enrolment/book-seat', ['course' => $course, 'student' => 's1', 'price' => 1, 'note' => $note]);
        $large = $noted(str_repeat('x', 100_000));
        unset($large['headers']);
        return [$large, count(events(BOOKED)), $noted('x')['status']];
        PHP, [
            ["    channel: { type: string }\n  required: [booking, course, student, price, channel]\n", "    channel: { type: string }\n    note: { type: string }\n  required: [booking, course, student, price, channel]\n"],
            ["    price: { type: number, minimum: 0 }\n  required: [course, student, price]\npublishes: [seat-booked]\n", "    price: { type: number, minimum: 0 }\n    note: { type: string }\n  required: [course, student, price]\npublishes: [seat-booked]\n"],
        ]);
        self::assertSame([['status' => 413, 'body' => OperationsTest::EVENT_TOO_LARGE], 0, 200], $got);
    }

    // blueprint-test: R11-20.event-above-the-limit-of-the-store-is-413
    public function testAKeyThatMakesTheQueryOfABoundaryTooLargeIs413(): void
    {
        $got = self::courses(App::ESDB, <<<'PHP'
        $course = $opened();
        $answers = array_map(static fn (int $size): array => array_diff_key($book($course, str_repeat('x', $size)), ['headers' => 0]), [100_000, 1_000_000]);
        return [$answers, count(events(BOOKED)), $book($course, 's1')['status']];
        PHP);
        $large = ['status' => 413, 'body' => OperationsTest::EVENT_TOO_LARGE];
        self::assertSame([[$large, $large], 0, 200], $got);
    }

    // blueprint-test: R10-11.twenty-bookings-on-twenty-seats
    #[DataProvider('targets')]
    public function testTwentyBookingsAtOnceOnTwentySeatsAreAllAccepted(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened(['seats' => 20]);
        $codes = together(array_map(static fn (int $n): Closure => static fn (): int|string => $code($book($course, 's' . $n)), range(1, 20)));
        return [array_values(array_unique($codes)), count(events(BOOKED)), $code($book($course, 'late'))];
        PHP);
        self::assertSame([[200], 20, '409 INVARIANT_VIOLATION no-more-students-than-seats'], $got);
    }

    // blueprint-test: R10-12.one-read-for-all-boundaries
    #[DataProvider('targets')]
    public function testACommandThatTouchesThreeBoundariesReadsTheStoreOnce(string $target): void
    {
        $path = 'src/Shared/Boundary/Boundaries.php';
        $text = App::files('courses', $target)[$path];
        $counted = str_replace(['$store->head()', '$store->query('], ['(\Kit\note(\'head\') ?? $store->head())', '(\Kit\note(\'query\') ?? $store)->query('], $text, $count);
        self::assertSame(2, $count);
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        unlink(Kit\notes());
        return [$code($book($course, 's1')), noted()];
        PHP, files: [$path => $counted]);
        self::assertSame([200, ['head', 'query']], $got);
    }

    // blueprint-test: R9-6.each-free-standing-event-inserts-its-row
    #[DataProvider('targets')]
    public function testEachFreeStandingEventInsertsItsRow(string $target): void
    {
        self::assertSame([2, true], self::courses($target, <<<'PHP'
        $course = $opened();
        $ids = [post('/enrolment/book-guest', ['course' => $course, 'student' => 's1'])['body']['id'], $book($course, 's2')['body']['id']];
        $pid = feed('bookings_1');
        settled('bookings_1');
        stop($pid);
        $rows = array_column($list('list-bookings'), 'booking');
        sort($ids);
        sort($rows);
        return [count($rows), $rows === $ids];
        PHP));
    }

    /** The details of a course, as JSON texts. */
    private const OPEN = [
        '{}',
        '{"a":{"b":{"c":[1,[2,[3]],{"d":null}]}},"e":[],"f":"","g":{}}',
        '{"whole":[0,-5,2147483648,9007199254740991],"decimal":[1.5,0.1,1e-7,12345.678901]}',
        '{"a.b":1,"c":{"d.e":{"f":2}},".":3,"":4,"x$y":5}',
        '{"_id":1,"_position":5,"revision":"x","snake_case":1,"camelCase":2,"n":{"_id":2}}',
        '{"text":"$title","list":["$$ROOT"],"date":"2020-01-01T00:00:00Z","ü\\n":"😀"}',
        '{"10":"a","2":"b","constructor":1,"toString":2,"length":3}',
        '{"0":"a","1":{"0":[]}}',
    ];

    // blueprint-test: R9-12.open-value-travels-unchanged
    #[DataProvider('targets')]
    public function testAnOpenValueComesBackAsItWasSent(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        use App\Shared\EventStore\Json;
        use App\Shared\Values\Values;
        env('DEV_CONSOLE', 'true');
        $row = static fn (string $id): mixed => array_column(Json::decode(Kit\text('/enrolment/list-courses?pageSize=200'))['items'], 'details', 'id')[$id];
        $pid = feed('courses_1');
        $seen = [];
        foreach ($input as $details) {
            $id = post('/enrolment/open-course', '{"title":"T","seats":5,"minimum":1,"details":' . $details . '}')['body']['id'];
            $other = $opened(['details' => ['old' => ['left' => 1], 'a' => ['left' => 1]]]);
            settled('courses_1');
            post('/enrolment/change-details', '{"id":"' . $other . '","details":' . $details . '}');
            settled('courses_1');
            $logged = array_filter(Json::decode(Kit\text('/_dev/events')), static fn (array $e): bool => $e['aggregate_id'] === $id || ($e['aggregate_id'] === $other && str_ends_with($e['event'] ?? $e['type'], 'details-changed')));
            $wanted = Json::decode($details);
            foreach ([$row($id), $row($other), ...array_column(array_column($logged, 'payload'), 'details')] as $value) {
                $seen[$details][] = Values::same($wanted, $value) ? 'same' : json_encode($value);
            }
        }
        stop($pid);
        return $seen;
        PHP, input: self::OPEN);
        self::assertSame(array_fill_keys(self::OPEN, array_fill(0, 4, 'same')), $got);
    }

    // blueprint-test: R9-12.open-value-that-cannot-be-kept-is-refused
    #[DataProvider('targets')]
    public function testAKeyOrANumberThatCannotBeKeptIsRefused(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $seen = [];
        foreach (['{"$set":{"a":1}}', '{"a":[{"$ref":"x"}]}', '{"a":{"__proto__":{"b":1}}}', '{"_bsontype":"ObjectId"}', '{"n":9007199254740993}', '{"n":[1e300]}'] as $details) {
            foreach (['open-course' => '"title":"T","seats":5,"minimum":1', 'change-details' => '"id":"' . $id . '"'] as $name => $rest) {
                $answer = post('/enrolment/' . $name, '{' . $rest . ',"details":' . $details . '}');
                $seen[json_encode([$answer['status'], $answer['body']['details']['errorCode'] ?? null, array_column($answer['body']['details']['issues'] ?? [], 'path')])] = true;
            }
        }
        return [array_keys($seen), count(events())];
        PHP);
        self::assertSame([['[400,"INVALID_INPUT",[["data","details"]]]'], 1], $got);
    }

    // blueprint-test: R9-12.stored-open-value-is-not-refused
    #[DataProvider('targets')]
    public function testAStoredEventWithSuchAKeyIsProjected(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        append('/course/old', OPENED, ['id' => 'old', 'title' => 'Old', 'seats' => 5, 'minimum' => 1, 'status' => 'open', 'details' => ['$kind' => 'x']]);
        $pid = feed('courses_1');
        settled('courses_1');
        stop($pid);
        return [array_column($list('list-courses'), 'details', 'id'), $state('courses_1'), $send('change-minimum', ['id' => 'old', 'minimum' => 2])];
        PHP);
        self::assertSame([['old' => ['$kind' => 'x']], ['running', 0], 200], $got);
    }

    // blueprint-test: R9-13.half-a-character-is-refused
    #[DataProvider('targets')]
    public function testHalfACharacterInABodyIsRefused(string $target): void
    {
        [$refused, $whole, $titles] = self::courses($target, <<<'PHP'
        $bodies = ['{"title":"\ud800","seats":5}', '{"title":"T","seats":5,"details":{"a":["\udc00x"]}}', '{"title":"T","seats":5,"details":{"\ud800":1}}'];
        return [array_map(static fn (string $b): int|string => $code(post('/enrolment/open-course', $b)), $bodies), post('/enrolment/open-course', '{"title":"😀","seats":5}')['status'], $data(OPENED, 'title')];
        PHP);
        foreach ($refused as $answer) {
            self::assertContains($answer, ['400 INVALID_INPUT', '400 INVALID_BODY']);
        }
        self::assertSame([3, 200, ['😀']], [count($refused), $whole, $titles]);
    }

    // blueprint-test: R9-15.event-default-stands-in
    #[DataProvider('targets')]
    public function testAnEventFieldTakesItsDefaultWhereTheCommandLeavesItOut(string $target): void
    {
        self::assertSame([200, 200, [0, 7]], self::courses($target, <<<'PHP'
        $course = $opened();
        return [$send('book-guest', ['course' => $course, 'student' => 's1']), $send('book-guest', ['course' => $course, 'student' => 's2', 'price' => 7]), $data('courses.enrolment.guest-booked', 'price')];
        PHP));
    }

    // blueprint-test: R9-15.event-takes-a-field-of-the-state
    #[DataProvider('targets')]
    public function testAnEventFieldTheCommandHasNotComesFromTheState(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $send('close-course', ['id' => $id, 'minimum' => 1]);
        return array_diff_key(events('courses.course.course-closed')[0]->payload, ['id' => 1]);
        PHP, [[
            "    status: { type: string, default: closed }\n  required: [id, status]",
            "    status: { type: string, default: closed }\n    title: { type: string }\n    details: { type: object }\n  required: [id, status, title]",
        ]]);
        self::assertEquals(['status' => 'closed', 'title' => 'Yoga'], $got);
    }

    private const ONE_INVOICE = <<<'YAML'
        kind: dynamic-consistency-boundary
        name: one-invoice-per-student
        metadata: { annotations: { esdm-extensions.io/lang: feel } }
        scope: { domain: courses, boundedContext: office }
        identifiedBy:
          - { name: student, source: command-payload, field: student }
        consults:
          - { boundedContext: office, aggregate: invoice, event: invoice-raised, criteria: event.student = student }
        invariants:
          - { name: only-one, rule: count(events) <= 1 }
        ---
        apiVersion: schema.esdm.io/core/v1
        kind: policy
        name: bill-and-tell

        YAML;

    // blueprint-test: R9-16.repeated-create-is-recognised-first
    #[DataProvider('targets')]
    public function testACreateThatAReactionRepeatsIsRecognisedBeforeItsBoundaryIsJudged(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened();
        $handle = wired()[POLICY]->handle;
        $book($course, 's1');
        [$first] = events(BOOKED);
        $handle($first);
        $handle($first);
        $repeated = count($lines('refused'));
        $send('release-seat', ['course' => $course, 'student' => 's1']);
        $book($course, 's1');
        $handle(events(BOOKED)[1]);
        return [$repeated, count($lines('refused')), count(events('courses.invoice.invoice-raised')), count(events('courses.notice.notice-written'))];
        PHP, [["kind: policy\nname: bill-and-tell\n", self::ONE_INVOICE]]);
        self::assertSame([0, 1, 1, 2], $got);
    }

    private const NOTE = [
        [
            "    details: { type: object, description: 'Open: whatever the school writes down, kept as it is.' }\n  required: [id, title, seats, minimum]\ninvariants:\n",
            "    details: { type: object, description: 'Open: whatever the school writes down, kept as it is.' }\n    note: { type: string }\n    rooms: { type: integer, default: 3 }\n  required: [id, title, seats, minimum]\ninvariants:\n"
                . "  - { name: no-empty-note, rule: 'note = null or note != \"\"' }\n  - { name: rooms-by-default, rule: rooms = 3 }\n",
        ],
        [
            "    id: { type: string }\n    minimum: { type: integer }\n  required: [id, minimum]\n---",
            "    id: { type: string }\n    minimum: { type: integer }\n    note: { type: string }\n  required: [id, minimum]\n---",
        ],
        [
            "    id: { type: string }\n    minimum: { type: integer }\n  required: [id, minimum]\npublishes: [minimum-changed]\n",
            "    id: { type: string }\n    minimum: { type: integer }\n    note: { type: string }\n  required: [id, minimum]\npublishes: [minimum-changed]\n",
        ],
    ];

    // blueprint-test: R10-1.unset-state-field-is-null
    #[DataProvider('targets')]
    public function testAStateFieldNoEventHasSetIsNullOrItsDefault(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $first = $open();
        $change = static fn (array $with): int|string => $send('change-minimum', ['id' => $first['body']['id']] + $with);
        return [$code($first), $change(['minimum' => 2]), $change(['minimum' => 3, 'note' => 'x']), $change(['minimum' => 4])];
        PHP, [...self::NOTE, ['{ command: change-minimum, from: [open] }', '{ command: change-minimum, from: [open], when: "note = null" }', 'model/course.statemachine.yaml']]);
        self::assertSame([200, 200, 200, '409 GUARD_VIOLATION'], $got);
    }

    // blueprint-test: R10-2.delete-is-not-judged-by-its-aggregate
    #[DataProvider('targets')]
    public function testACommandThatEndsAnAggregateIsNotJudgedByItsInvariants(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        append('/course/old', OPENED, ['id' => 'old', 'title' => 'Old', 'seats' => 0, 'minimum' => 5, 'status' => 'open']);
        return [$send('change-minimum', ['id' => 'old', 'minimum' => 0]), $send('close-course', ['id' => 'old', 'minimum' => 7]), count(events())];
        PHP, [self::DELETE]);
        self::assertSame(['409 INVARIANT_VIOLATION a-course-has-seats', 200, 3], $got);
    }

    // blueprint-test: R10-2.boundary-judges-a-delete
    #[DataProvider('targets')]
    public function testACommandThatEndsAnAggregateIsJudgedByEveryBoundary(string $target): void
    {
        $consulted = static fn (string $event): string => "  - boundedContext: enrolment\n    aggregate: course\n    event: " . $event . "\n    criteria: event.id = course\n";
        $got = self::courses($target, <<<'PHP'
        $id = $opened();
        $book($id, 's1');
        $before = $send('close-course', ['id' => $id, 'minimum' => 1]);
        $send('release-seat', ['course' => $id, 'student' => 's1']);
        return [$before, $send('close-course', ['id' => $id, 'minimum' => 1])];
        PHP, [
            self::DELETE,
            [
                "  - name: no-more-students-than-seats\n",
                "  - name: nobody-is-left-behind\n    rule: >-\n      count(events[type = \"course-closed\"]) = 0 or\n"
                    . "      count(events[type in [\"seat-booked\", \"guest-booked\"]]) = count(events[type = \"seat-released\"])\n  - name: no-more-students-than-seats\n",
            ],
            [
                "consults:\n" . $consulted('course-opened') . "  - boundedContext: enrolment\n    event: seat-booked\n",
                "consults:\n" . $consulted('course-closed') . $consulted('course-opened') . "  - boundedContext: enrolment\n    event: seat-booked\n",
            ],
        ]);
        self::assertSame(['409 INVARIANT_VIOLATION nobody-is-left-behind', 200], $got);
    }

    // blueprint-test: R10-2.allowed-command-repairs-a-boundary
    #[DataProvider('targets')]
    public function testACommandPassesABrokenRuleOfABoundaryWhenTheModelAllowsIt(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        $course = $opened(['seats' => 1]);
        foreach (['s1', 's2', 's3'] as $student) {
            append('/enrolment/b-' . $student, BOOKED, ['booking' => 'b-' . $student, 'course' => $course, 'student' => $student, 'price' => 1, 'channel' => 'web']);
        }
        $release = static fn (string $student): int|string => $send('release-seat', ['course' => $course, 'student' => $student]);
        return [$release('s1'), $code($book($course, 's4')), $release('s9'), $release('s2'), $release('s3')];
        PHP);
        self::assertSame([200, '409 INVARIANT_VIOLATION no-more-students-than-seats', '409 INVARIANT_VIOLATION only-a-booked-seat-is-released', 200, 200], $got);
    }

    // blueprint-test: R10-2.allowed-command-repairs-an-aggregate
    #[DataProvider('targets')]
    public function testACommandPassesABrokenRuleOfItsAggregateWhenTheModelAllowsIt(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        append('/course/old', OPENED, ['id' => 'old', 'title' => 'Old', 'seats' => 5, 'minimum' => 9, 'status' => 'open']);
        return array_map(static fn (int $minimum): int|string => $send('change-minimum', ['id' => 'old', 'minimum' => $minimum]), [8, 3, 6, 5]);
        PHP, [[
            "kind: command\nname: change-minimum\n",
            "kind: command\nname: change-minimum\nmetadata: { annotations: { esdm-extensions.io/allowed-while-broken: the-minimum-fits-the-seats } }\n",
        ]]);
        self::assertSame([200, 200, '409 INVARIANT_VIOLATION the-minimum-fits-the-seats', 200], $got);
    }

    // blueprint-test: R10-3.values-are-checked-at-the-door
    #[DataProvider('targets')]
    public function testTheValuesOfACommandAreCheckedForACallerAndNotForAPolicy(string $target): void
    {
        $head = "name: raise-invoice\nscope: { domain: courses, boundedContext: office, aggregate: invoice }\ndata:\n  type: object\n  properties:\n    course: { type: string }\n";
        $got = self::courses($target, <<<'PHP'
        $raise = static function (array $data): int|string {
            $answer = post('/office/raise-invoice', $data + ['course' => 'c', 'student' => 's', 'price' => 5]);

            return $answer['status'] === 200 ? 200 : implode(' ', [$answer['status'], $answer['body']['details']['errorCode'], ...array_map(static fn (array $i): string => implode('.', $i['path']), $answer['body']['details']['issues'])]);
        };
        $seen = [$raise([]), $raise(['price' => 6]), $raise(['student' => '😀😀😀']), $raise(['student' => '😀😀😀😀']), $raise(['lines' => [['text' => 'a'], ['text' => 'c']]])];
        $title = $open(['title' => ''])['status'];
        $book($opened(), 'student', 10);
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$seen, $title, $state(POLICY), array_map(static fn (StoredEvent $e): array => [$e->payload['student'], $e->payload['price']], events('courses.invoice.invoice-raised'))];
        PHP, [[
            $head . "    student: { type: string }\n    price: { type: number }\n",
            $head . "    student: { type: string, maxLength: 3 }\n    price: { type: number, maximum: 5 }\n    lines: { type: array, items: { type: object, properties: { text: { type: string, enum: [a, b] } } } }\n",
        ]]);
        self::assertSame([
            [200, '400 INVALID_INPUT data.price', 200, '400 INVALID_INPUT data.student', '400 INVALID_INPUT data.lines.1.text'],
            400,
            ['running', 0],
            [['s', 5], ['😀😀😀', 5], ['student', 10]],
        ], $got);
    }

    // blueprint-test: R10-9.stored-open-value-passes-a-policy
    #[DataProvider('targets')]
    public function testAPolicyPassesOnAnOpenValueThatNoCallerCouldSend(string $target): void
    {
        $got = self::courses($target, <<<'PHP'
        append('/enrolment/b1', BOOKED, ['booking' => 'b1', 'course' => 'c1', 'student' => 's1', 'price' => 5, 'channel' => 'web', 'details' => ['$kind' => 'x', 'n' => 2]]);
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$data('courses.invoice.invoice-raised', 'details'), $state(POLICY)];
        PHP, [
            [
                "    channel: { type: string }\n  required: [booking, course, student, price, channel]\n",
                "    channel: { type: string }\n    details: { type: object }\n  required: [booking, course, student, price, channel]\n",
            ],
            [
                "    price: { type: number }\n  required: [course, student, price]\npublishes: [invoice-raised]\n",
                "    price: { type: number }\n    details: { type: object }\n  required: [course, student, price]\npublishes: [invoice-raised]\n",
            ],
            [
                "    price: { type: number }\n  required: [id, course, student, price]\n---\napiVersion: schema.esdm.io/core/v1\nkind: command\nname: raise-invoice\n",
                "    price: { type: number }\n    details: { type: object }\n  required: [id, course, student, price]\n---\napiVersion: schema.esdm.io/core/v1\nkind: command\nname: raise-invoice\n",
            ],
        ]);
        self::assertEquals([[['$kind' => 'x', 'n' => 2]], ['running', 0]], $got);
    }

    // blueprint-test: R10-10.date-time-is-stored-in-utc
    #[DataProvider('targets')]
    public function testADateTimeOfACallerIsStoredInUtcWithMilliseconds(string $target): void
    {
        $fields = "    starts: { type: string, format: date-time }\n    breaks: { type: array, items: { type: string, format: date-time } }\n";
        $got = self::courses($target, <<<'PHP'
        $codes = [];
        foreach ([['2026-01-01T00:30:00+02:00', '2026-06-01T12:00:00.1239Z'], ['2026-01-01T00:30:00'], ['2026-02-30T00:30:00Z']] as $times) {
            $codes[] = $code($open(['starts' => $times[0], 'breaks' => array_slice($times, 1)]));
        }
        return [$codes, $data(OPENED, 'starts'), $data(OPENED, 'breaks')];
        PHP, [
            ["    minimum: { type: integer, default: 0 }\n", "    minimum: { type: integer, default: 0 }\n" . $fields],
            ["    status: { type: string, default: open }\n", "    status: { type: string, default: open }\n" . $fields],
        ]);
        self::assertSame([[200, '400 INVALID_INPUT', '400 INVALID_INPUT'], ['2025-12-31T22:30:00.000Z'], [['2026-06-01T12:00:00.123Z']]], $got);
    }

    private const LAB = "apiVersion: schema.esdm.io/core/v1\nkind: domain\nname: lab\n---\napiVersion: schema.esdm.io/core/v1\nkind: bounded-context\nname: desk\nscope: { domain: lab }\n";

    /** @param list<string> $required */
    private static function unit(string $aggregate, string $id, string $fields, array $required, string $command, string $sent, string $lifecycle, string $event): string
    {
        $head = static fn (string $kind, string $name): string => "---\napiVersion: schema.esdm.io/core/v1\nkind: " . $kind . "\nname: " . $name . "\n";
        $scope = 'scope: { domain: lab, boundedContext: desk, aggregate: ' . $aggregate . " }\n";
        $needs = implode(', ', $required);

        return $head('event', $event) . $scope . 'data: { type: object, properties: { ' . $fields . ' }, required: [' . $needs . "] }\n"
            . $head('command', $command) . 'metadata: { annotations: { esdm-extensions.io/lifecycle: ' . $lifecycle . " } }\n" . $scope . 'data: { type: object, properties: { ' . $sent . ' }, required: [' . $needs . "] }\npublishes: [" . $event . "]\n";
    }

    private static function aggregate(string $name, string $id, string $fields): string
    {
        return "---\napiVersion: schema.esdm.io/core/v1\nkind: aggregate\nname: " . $name . "\nscope: { domain: lab, boundedContext: desk }\nidentifiedBy: { source: state, field: " . $id . " }\nstate: { type: object, properties: { " . $fields . ' }, required: [' . $id . "] }\n";
    }

    private static function policy(string $name, string $emits): string
    {
        return "---\napiVersion: schema.esdm.io/core/v1\nkind: policy\nname: " . $name . "\nscope: { domain: lab }\ndeliveryGuarantee: at-most-once\nhandles: [{ boundedContext: desk, aggregate: left, event: left-opened }]\nemits: [" . $emits . "]\n";
    }

    // blueprint-test: R9-17.several-targets-have-one-lane
    #[DataProvider('targets')]
    public function testAPolicyThatActsOnSeveralAggregatesTakesItsEventsOneByOne(string $target): void
    {
        $text = ': { type: string }';
        $model = self::LAB
            . self::aggregate('left', 'id', 'id' . $text . ', right' . $text)
            . self::unit('left', 'id', 'id' . $text . ', right' . $text, ['id', 'right'], 'open-left', 'id' . $text . ', right' . $text, 'create', 'left-opened')
            . self::unit('left', 'id', 'id' . $text, ['id'], 'mark-left', 'id' . $text, 'mutate', 'left-marked')
            . self::aggregate('right', 'right', 'right' . $text)
            . self::unit('right', 'right', 'right' . $text, ['right'], 'open-right', 'right' . $text, 'create', 'right-opened')
            . self::unit('right', 'right', 'right' . $text, ['right'], 'mark-right', 'right' . $text, 'mutate', 'right-marked')
            . self::policy('mark-both', '{ boundedContext: desk, aggregate: left, command: mark-left }, { boundedContext: desk, aggregate: right, command: mark-right }');
        $got = self::inApp($target, <<<'PHP'
        use Kit\Sender;
        boot();
        started();
        Sender::$goesOn = false;
        Sender::$first = static function (string $type, array $data): void {
            note($data['id'] ?? $data['right']);
            if (count(noted()) === 1) {
                until(static fn (): bool => is_file(Kit\notes() . '.go'));
            }
        };
        foreach ([1, 2] as $n) {
            append('/left/l' . $n, 'lab.left.left-opened', ['id' => 'l' . $n, 'right' => 'r']);
        }
        $pid = feed('policy_mark_both_1');
        until(static fn (): bool => noted() !== []);
        usleep(500_000);
        $before = noted();
        touch(Kit\notes() . '.go');
        settled('policy_mark_both_1');
        stop($pid);
        return [$before, noted()];
        PHP, model: $model);
        self::assertSame([['l1'], ['l1', 'r', 'l2', 'r']], $got);
    }

    // blueprint-test: R10-4.taken-subject-is-final-for-a-policy
    #[DataProvider('targets')]
    public function testACreateOfAPolicyOnASubjectOfSomebodyElseIsRefusedOnce(string $target): void
    {
        $text = ': { type: string }';
        $model = self::LAB
            . self::aggregate('left', 'left', 'left' . $text . ', right' . $text)
            . self::unit('left', 'left', 'left' . $text . ', right' . $text, ['left'], 'open-left', 'left' . $text . ', right' . $text, 'create', 'left-opened')
            . self::aggregate('right', 'right', 'right' . $text)
            . self::unit('right', 'right', 'right' . $text, ['right'], 'open-right', 'right' . $text, 'create', 'right-opened')
            . self::policy('open-the-right', '{ boundedContext: desk, aggregate: right, command: open-right }');
        $got = self::inApp($target, <<<'PHP'
        define('POLICY', 'policy_open_the_right_1');
        boot();
        started();
        $warnings = static fn (): int => count(array_filter(Kit\printed(), static fn (string $l): bool => str_contains($l, 'WARNING') && str_contains($l, 'open-the-right')));
        $left = static fn (string $left, string $right) => append('/left/' . $left, 'lab.left.left-opened', ['left' => $left, 'right' => $right]);
        $left('l1', 'r1');
        (wired()[POLICY]->handle)(events()[0]);
        (wired()[POLICY]->handle)(events()[0]);
        $own = $warnings();
        $left('l2', 'r1');
        $left('l3', 'r3');
        $pid = feed(POLICY);
        settled(POLICY);
        stop($pid);
        return [$own, $warnings(), [status(POLICY)['state'], status(POLICY)['attempts']], array_map(static fn (StoredEvent $e): string => $e->payload['right'], events('lab.right.right-opened'))];
        PHP, model: $model);
        self::assertSame([0, 1, ['running', 0], ['r1', 'r3']], $got);
    }

    /** Runs PHP in the path of every write, right before the append. @return array<string, string> */
    private static function beforeAppend(string $target, string $php): array
    {
        $path = 'src/Shared/EventStore/Write.php';
        $text = preg_replace('/^( +)(?=\$this->store->append\()/m', '$1' . addcslashes($php, '\\$') . "\n$1", App::files('courses', $target)[$path], -1, $count);
        self::assertGreaterThan(0, $count);

        return [$path => $text];
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string}> $edits the old and the new text, and the file when it is not the model
     * @param array<string, string> $files
     */
    private static function courses(string $target, string $body, array $edits = [], array $files = [], mixed $input = null): mixed
    {
        $changes = array_map(static fn (array $e): array => ['file' => $e[2] ?? self::MODEL, 'from' => $e[0], 'to' => $e[1]], $edits);

        return self::inApp($target, self::APP . $body, $input, 'courses', $changes, files: $files);
    }
}

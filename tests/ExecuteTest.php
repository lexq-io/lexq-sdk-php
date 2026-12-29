<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Attempt;
use LexQ\Client;
use LexQ\Internal\Clock;
use LexQ\Internal\MemoryStore;
use LexQ\Internal\NoAnswer;
use LexQ\LexqException;
use LexQ\Outcome;
use LexQ\Source;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\FakeClock;
use LexQ\Tests\Support\FakeLexQ;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @phpstan-import-type Respond from FakeLexQ
 * @phpstan-import-type Options from CallTestCase
 */
final class ExecuteTest extends CallTestCase
{
    public function testACallThatGetsNoAnswerEndsAtItsDeadline(): void
    {
        $client = $this->connect([FakeLexQ::hangs()]);
        $began = $this->clock->now();
        $result = self::call($client);
        self::assertSame(15 * FakeClock::SECOND, $this->clock->now() - $began);
        self::assertSame('deadline after 2 attempts', self::ended($result));
        self::assertSame(Source::Fallback, $result->source);
        self::assertSame('fallback', $result->value);
        $error = self::error($result);
        self::assertSame('LexQ did not answer within the 15000 ms deadline', $error->getMessage());
        [$first, $second] = $error->attempts;
        self::assertEquals(new Attempt(Outcome::Timeout, null, null, 10_000), $first);
        self::assertSame(Outcome::Timeout, $second->outcome);
        // The rest of the 15 seconds, less a wait of 50 to 100 ms.
        self::assertGreaterThanOrEqual(4900, $second->durationMs);
        self::assertLessThanOrEqual(4950, $second->durationMs);
        self::assertCount(2, $this->lexq->requests);
    }

    /**
     * @param Options $options
     * @param array{deadlineMs?: int, retries?: bool} $call
     */
    #[DataProvider('deadlines')]
    public function testDeadlines(array $options, array $call, int $seconds, string $ended): void
    {
        $client = $this->connect([FakeLexQ::hangs()], $options);
        $began = $this->clock->now();
        $result = self::call($client, ...$call);
        self::assertSame($ended, self::ended($result));
        // Less than a second is the wait before a second attempt.
        self::assertSame($seconds, intdiv($this->clock->now() - $began, FakeClock::SECOND));
    }

    /** @return iterable<string, array{Options, array{deadlineMs?: int, retries?: bool}, int, string}> */
    public static function deadlines(): iterable
    {
        yield "the client's" => [['deadlineMs' => 3000], [], 3, 'deadline after 1 attempts'];
        yield "the call's over the client's" => [['deadlineMs' => 3000], ['deadlineMs' => 4000], 4, 'deadline after 1 attempts'];
        yield 'the whole deadline for one attempt without retries' => [[], ['retries' => false], 15, 'deadline after 1 attempts'];
        yield 'the attempt timeout when it used up the one retry' => [[], ['deadlineMs' => 60_000], 20, 'timeout after 2 attempts'];
        yield 'a shorter attempt timeout' => [['attemptTimeoutMs' => 1000], [], 2, 'timeout after 2 attempts'];
        yield 'an attempt timeout as long as the deadline' => [['attemptTimeoutMs' => 15_000], [], 15, 'deadline after 1 attempts'];
    }

    public function testTheDeadlineCountsFromTheStartOfTheCall(): void
    {
        // As when it takes 40 ms to write the request: only the first look at the clock comes before it.
        $clock = new class implements Clock {
            private int $looks = 0;

            public function now(): int
            {
                return $this->looks++ === 0 ? 0 : 40 * FakeClock::MILLISECOND;
            }

            public function date(): float
            {
                return 0.0;
            }

            public function sleep(int $nanoseconds): void {}
        };
        $given = 0;
        $client = $this->connect([static function (FakeClock $clock, int $timeout) use (&$given): NoAnswer {
            $given = $timeout;
            return new NoAnswer();
        }]);
        self::call(self::replaceNetwork($client, $this->lexq, $clock, new MemoryStore($clock)), deadlineMs: 100);
        self::assertSame(60 * FakeClock::MILLISECOND, $given);
    }

    public function testATimeoutNamesTheTimeoutOfTheAttempt(): void
    {
        $client = $this->connect([FakeLexQ::hangs()], ['attemptTimeoutMs' => 1234]);
        self::assertSame('LexQ did not answer within the 1234 ms attempt timeout', self::error(self::call($client))->getMessage());
    }

    public function testADecisionAfterATimeout(): void
    {
        $client = $this->connect([FakeLexQ::hangs(), FakeLexQ::decides()]);
        $result = self::call($client);
        self::assertSame(Source::LexQ, $result->source);
        self::assertSame('trace-1', $result->decision?->traceId);
        self::assertNull($result->error);
        self::assertNull($result->value);
    }

    /**
     * @param list<Respond> $answers
     * @param array{deadlineMs?: int, retries?: bool} $call
     * @param list<array{int, int}> $waits the shortest and the longest wait before each further request, in milliseconds
     */
    #[DataProvider('retries')]
    public function testRetries(array $answers, array $call, array $waits, string $ended): void
    {
        $client = $this->connect($answers);
        self::assertSame($ended, self::ended(self::call($client, ...$call)));
        self::assertCount(count($waits) + 1, $this->lexq->requests);
        foreach ($waits as $index => [$shortest, $longest]) {
            $waited = $this->lexq->requests[$index + 1]->at - $this->lexq->requests[$index]->at;
            self::assertGreaterThanOrEqual($shortest * FakeClock::MILLISECOND, $waited);
            self::assertLessThanOrEqual($longest * FakeClock::MILLISECOND, $waited);
        }
    }

    /** @return iterable<string, array{list<Respond>, array{deadlineMs?: int, retries?: bool}, list<array{int, int}>, string}> */
    public static function retries(): iterable
    {
        $decides = FakeLexQ::decides();
        $drops = FakeLexQ::drops();
        $hangs = FakeLexQ::after(1, FakeLexQ::hangs());
        $fails = FakeLexQ::fails(...);
        $longer = [1000, 1500];
        yield '502 once' => [[$fails(502, 'X-001')], [], [[50, 100]], 'response 502 X-001 after 2 attempts'];
        yield '504 once' => [[FakeLexQ::raw(504, '')], [], [[50, 100]], 'response 504 after 2 attempts'];
        yield 'a lost connection once' => [[$drops], [], [[50, 100]], 'connection after 2 attempts'];
        yield '502, 504, and a lost connection share the one retry' => [[$fails(502), $drops], [], [[50, 100]], 'connection after 2 attempts'];
        yield 'a timeout and then a 504 share it' => [[$hangs, $fails(504), $decides], [], [[10_050, 10_100]], 'response 504 after 2 attempts'];
        yield 'a 504 and then a timeout share it' => [[$fails(504), $hangs, $decides], ['deadlineMs' => 60_000], [[50, 100]], 'timeout after 2 attempts'];
        yield 'a lost connection and then a 504 share it' => [[$drops, $fails(504), $decides], [], [[50, 100]], 'response 504 after 2 attempts'];
        yield '503 up to four attempts' => [[$fails(503)], [], [[50, 100], [100, 200], [200, 400]], 'response 503 after 4 attempts'];
        yield '503 leaves the one retry' => [[$fails(503), $fails(502), $fails(503), $decides], [], [[50, 100], [100, 200], [200, 400]], 'decision'];
        yield '429 leaves it' => [[$fails(429), $fails(502), $decides], [], [$longer, [100, 200]], 'decision'];
        yield 'I-002 leaves it' => [[$fails(409, 'I-002'), $drops, $decides], [], [$longer, [100, 200]], 'decision'];
        yield '502 after a 503 after a 502' => [[$fails(502), $fails(503), $fails(502)], [], [[50, 100], [100, 200]], 'response 502 after 3 attempts'];
        yield '429 without Retry-After' => [[$fails(429, 'C-007')], [], [$longer, $longer, $longer], 'response 429 C-007 after 4 attempts'];
        yield '429 with seconds' => [[$fails(429, retryAfter: '2'), $decides], [], [[2000, 2000]], 'decision'];
        yield '429 with a date' => [[$fails(429, retryAfter: 'Tue, 10 Nov 2026 00:00:07 GMT'), $decides], [], [[7000, 7000]], 'decision'];
        yield '429 with a Retry-After of another form' => [[$fails(429, retryAfter: 'soon'), $decides], [], [$longer], 'decision'];
        yield '429 past the deadline' => [[$fails(429, retryAfter: '15')], [], [], 'response 429 after 1 attempts'];
        yield '429 with a Retry-After longer than an int holds' => [[$fails(429, retryAfter: '99999999999999999999')], ['deadlineMs' => 86_400_000], [], 'response 429 after 1 attempts'];
        yield 'Retry-After counts for no other status' => [[$fails(503, retryAfter: '5'), $decides], [], [[50, 100]], 'decision'];
        yield 'nor for I-002' => [[$fails(409, 'I-002', '5'), $decides], [], [$longer], 'decision'];
        yield 'I-002' => [[$fails(409, 'I-002')], [], [$longer, $longer, $longer], 'response 409 I-002 after 4 attempts'];
        yield 'I-002 with another status' => [[$fails(502, 'I-002'), $fails(400, 'I-002'), $decides], [], [$longer, $longer], 'decision'];
        yield 'a wait that ends at the deadline' => [[$fails(429, retryAfter: '1')], ['deadlineMs' => 1000], [], 'response 429 after 1 attempts'];
        yield 'a backoff that ends past the deadline' => [[FakeLexQ::after(960, $fails(503))], ['deadlineMs' => 1000], [], 'response 503 after 1 attempts'];
        yield 'none when they are off' => [[$fails(503)], ['retries' => false], [], 'response 503 after 1 attempts'];
        foreach (['P-0031', 'p-003', 'B-001'] as $code) {
            yield "503 with $code, which only resembles a code of the table" => [[$fails(503, $code), $decides], [], [[50, 100]], 'decision'];
        }
    }

    #[DataProvider('finalAnswers')]
    public function testAnswersThatAreNotSentAgain(int $status, string $code): void
    {
        $client = $this->connect([FakeLexQ::fails($status, $code)]);
        self::assertSame('response ' . trim("$status $code") . ' after 1 attempts', self::ended(self::call($client)));
    }

    /** @return iterable<string, array{int, string}> */
    public static function finalAnswers(): iterable
    {
        foreach (['I-001', 'B-008', 'P-003'] as $code) {
            foreach ([400, 403, 409, 429, 500, 502, 503, 504] as $status) {
                yield "$status with $code" => [$status, $code];
            }
        }
        foreach ([400, 401, 403, 404, 408, 409, 413, 415, 422, 500, 501, 505, 599] as $status) {
            yield (string) $status => [$status, ''];
        }
        foreach (['i-002', 'I-0021', 'I-002X', 'XI-002'] as $code) {
            yield "409 with $code, which only resembles I-002" => [409, $code];
        }
    }

    #[DataProvider('retriesOnAndOff')]
    public function testRetriesCanBeTurnedOffAndOn(?bool $client, ?bool $call, int $attempts): void
    {
        $client = $this->connect([FakeLexQ::fails(503)], $client === null ? [] : ['retries' => $client]);
        self::assertCount($attempts, self::error(self::call($client, retries: $call))->attempts);
    }

    /** @return iterable<string, array{?bool, ?bool, int}> */
    public static function retriesOnAndOff(): iterable
    {
        yield 'on by default' => [null, null, 4];
        yield 'off for the client' => [false, null, 1];
        yield 'off for the client, on for the call' => [false, true, 4];
        yield 'on for the client, off for the call' => [true, false, 1];
    }

    public function testEveryAttemptSendsTheSameKeyAndBytes(): void
    {
        $client = $this->connect([FakeLexQ::fails(503), FakeLexQ::fails(503), FakeLexQ::decides()]);
        $facts = ['b' => 1, 'a' => [['z' => 0.1, 'y' => "\u{2028}"]], 'c' => null];
        self::call($client, $facts, ['trafficKey' => 'k']);
        self::call($client, $facts, idempotencyKey: 'checkout-1');
        self::assertCount(4, $this->lexq->requests);
        [$first, $second, $third, $other] = $this->lexq->requests;
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $first->idempotencyKey);
        foreach ([$second, $third] as $request) {
            self::assertSame([$first->idempotencyKey, $first->body], [$request->idempotencyKey, $request->body]);
        }
        self::assertSame('checkout-1', $other->idempotencyKey);
    }

    public function testEachCallGetsItsOwnKey(): void
    {
        $client = $this->connect([FakeLexQ::decides()]);
        self::call($client);
        self::call($client);
        self::assertNotSame($this->lexq->requests[0]->idempotencyKey, $this->lexq->requests[1]->idempotencyKey);
    }

    public function testTheErrorListsEveryAttempt(): void
    {
        $client = $this->connect([
            FakeLexQ::hangs(),
            FakeLexQ::fails(503, 'X-001'),
            FakeLexQ::fails(429, 'C-007', '0'),
            FakeLexQ::after(20, FakeLexQ::fails(400, 'P-015')),
        ]);
        $error = self::error(self::call($client));
        self::assertEquals([
            new Attempt(Outcome::Timeout, null, null, 10_000),
            new Attempt(Outcome::Response, 503, 'X-001', 0),
            new Attempt(Outcome::Response, 429, 'C-007', 0),
            new Attempt(Outcome::Response, 400, 'P-015', 20),
        ], $error->attempts);
        self::assertSame($this->lexq->requests[0]->idempotencyKey, $error->idempotencyKey);
    }

    /** @param Respond $last */
    #[DataProvider('endsWithoutAnAnswer')]
    public function testAnErrorTakesNothingFromAnEarlierAnswer(\Closure $last, string $reason): void
    {
        $early = FakeLexQ::raw(503, '{"result":"ERROR","errorCode":"X-001","message":"It failed.","data":{"traceId":"trace-early"}}');
        $client = $this->connect([$early, $last], ['attemptTimeoutMs' => 1000]);
        $error = self::error(self::call($client, idempotencyKey: 'key-1', deadlineMs: $reason === 'deadline' ? 900 : 60_000));
        self::assertSame($reason, $error->reason->value);
        self::assertSame([null, null, null, 'key-1'], [$error->status, $error->errorCode, $error->traceId, $error->idempotencyKey]);
        self::assertSame(503, $error->attempts[0]->status);
    }

    /** @return iterable<string, array{Respond, string}> */
    public static function endsWithoutAnAnswer(): iterable
    {
        yield 'the deadline' => [FakeLexQ::hangs(), 'deadline'];
        yield 'a timeout' => [FakeLexQ::hangs(), 'timeout'];
        yield 'a lost connection' => [FakeLexQ::drops(), 'connection'];
    }

    public function testTheFallbackGetsTheErrorAndHasAllTheTimeItWants(): void
    {
        $client = $this->connect([FakeLexQ::fails(400, 'P-015')]);
        $got = null;
        $result = $client->execute('g', [], function (LexqException $error) use (&$got): int {
            $got = $error;
            $this->clock->sleep(60 * FakeClock::SECOND);
            return 7;
        });
        self::assertSame(Source::Fallback, $result->source);
        self::assertSame(7, $result->value);
        self::assertSame($got, $result->error);
        self::assertNull($result->decision);
    }

    public function testAnExceptionOfTheFallbackComesOutOfTheCall(): void
    {
        $client = $this->connect([FakeLexQ::fails(400, 'P-015')]);
        $thrown = new \DomainException('no value');
        try {
            $client->execute('g', [], static fn(LexqException $error): never => throw $thrown);
            self::fail('the call returned');
        } catch (\DomainException $caught) {
            self::assertSame($thrown, $caught);
        }
    }

    /** @param \Closure(Client, callable(LexqException): never): mixed $call */
    #[DataProvider('invalidArguments')]
    public function testInvalidArguments(string $message, \Closure $call): void
    {
        $client = $this->connect([FakeLexQ::decides()]);
        try {
            $call($client, static fn(LexqException $error): never => self::fail('the fallback ran'));
            self::fail('the call returned');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame([], $this->lexq->requests);
    }

    /** @return iterable<string, array{string, \Closure(Client, callable(LexqException): never): mixed}> */
    public static function invalidArguments(): iterable
    {
        $dots = 'groupId cannot be "%s": in a URL it moves the request to another path';
        $deadline = 'deadlineMs must be from 1 to 86400000 milliseconds';
        $list = '%s must be an array with string keys or a stdClass, not a list';
        yield 'an empty group ID' => ['groupId is empty', static fn(Client $client, callable $fallback) => $client->execute('', [], $fallback)];
        yield 'the group ID .' => [sprintf($dots, '.'), static fn(Client $client, callable $fallback) => $client->execute('.', [], $fallback)];
        yield 'the group ID ..' => [sprintf($dots, '..'), static fn(Client $client, callable $fallback) => $client->execute('..', [], $fallback)];
        yield 'a group ID not in UTF-8' => ['groupId is not valid UTF-8', static fn(Client $client, callable $fallback) => $client->execute("g\xff", [], $fallback)];
        yield 'a surrogate in a group ID' => ['groupId is not valid UTF-8', static fn(Client $client, callable $fallback) => $client->execute("g\xed\xa0\x80", [], $fallback)];
        yield 'a deadline of 0' => [$deadline, static fn(Client $client, callable $fallback) => $client->execute('g', [], $fallback, deadlineMs: 0)];
        yield 'a negative deadline' => [$deadline, static fn(Client $client, callable $fallback) => $client->execute('g', [], $fallback, deadlineMs: -1)];
        yield 'a deadline of more than a day' => [$deadline, static fn(Client $client, callable $fallback) => $client->execute('g', [], $fallback, deadlineMs: 86_400_001)];
        yield 'facts that are a list' => [sprintf($list, 'facts'), static fn(Client $client, callable $fallback) => $client->execute('g', ['a'], $fallback)];
        yield 'contexts that are a list' => [sprintf($list, 'contexts'), static fn(Client $client, callable $fallback) => $client->execute('g', [], $fallback, ['a'])];
    }

    public function testArgumentsOfTheWrongTypeAndAMissingFallback(): void
    {
        $client = $this->connect([FakeLexQ::decides()]);
        $execute = new \ReflectionMethod($client, 'execute');
        foreach ([
            [\ArgumentCountError::class, ['g', []]],
            [\TypeError::class, ['g', [], null]],
            [\TypeError::class, ['g', [], 'no such function']],
            [\TypeError::class, ['g', new \ArrayObject(), 'strlen']],
            [\TypeError::class, ['g', [], 'strlen', new \DateTime()]],
        ] as [$expected, $arguments]) {
            try {
                $execute->invoke($client, ...$arguments);
                self::fail('the call returned');
            } catch (\TypeError $error) {
                self::assertSame($expected, $error::class);
            }
        }
        self::assertSame([], $this->lexq->requests);
    }
}

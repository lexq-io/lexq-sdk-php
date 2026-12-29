<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

use LexQ\Client;
use LexQ\ExecuteResult;
use LexQ\Internal\Answer;
use LexQ\Internal\BreakerStore;
use LexQ\Internal\NoAnswer;
use LexQ\LexqException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the circuit breaker does, wherever it keeps its state.
 *
 * @phpstan-import-type Respond from FakeLexQ
 * @phpstan-import-type Options from CallTestCase
 */
abstract class BreakerTestCase extends CallTestCase
{
    private Client $client;

    /** Returns an empty store. */
    abstract protected function newStore(): BreakerStore;

    /**
     * Makes a client without retries, whose calls $this->calls() makes.
     *
     * @param Options $options
     */
    private function start(array $options = [], ?BreakerStore $store = null): void
    {
        $this->client = $this->connect([FakeLexQ::decides()], $options + ['retries' => false], $store ?? $this->newStore());
    }

    /**
     * Makes calls that each reach LexQ and get this answer.
     *
     * @param Respond $answer
     */
    private function calls(int $count, \Closure $answer, ?int $deadlineMs = null, ?bool $retries = null): void
    {
        $this->lexq->answer($answer);
        for ($call = 0; $call < $count; $call++) {
            $before = count($this->lexq->requests);
            self::call($this->client, deadlineMs: $deadlineMs, retries: $retries);
            self::assertGreaterThan($before, count($this->lexq->requests), 'a call did not reach LexQ');
        }
    }

    private function assertOpen(): void
    {
        $before = count($this->lexq->requests);
        self::assertSame('breaker_open after 0 attempts', self::ended(self::call($this->client)));
        self::assertCount($before, $this->lexq->requests);
    }

    public function testItOpensAfterCountedCallsInARow(): void
    {
        $this->start();
        $this->calls(5, FakeLexQ::fails(503));
        $began = $this->clock->now();
        $result = self::call($this->client);
        self::assertSame('breaker_open after 0 attempts', self::ended($result));
        self::assertSame('The circuit breaker is open, so the call did not reach LexQ', self::error($result)->getMessage());
        self::assertNotNull(self::error($result)->idempotencyKey);
        self::assertSame($began, $this->clock->now());
        $this->clock->sleep(10 * FakeClock::SECOND - 1);
        $this->assertOpen();
        $this->clock->sleep(1);
        $this->calls(1, FakeLexQ::decides());
        $this->calls(4, FakeLexQ::fails(503));
        $this->calls(1, FakeLexQ::decides());
    }

    public function testItCountsCallsAndNotAttempts(): void
    {
        $this->start(['breakerThreshold' => 2]);
        $this->calls(2, FakeLexQ::fails(503), retries: true);
        $this->assertOpen();
    }

    /** @param Respond $counted */
    #[DataProvider('whatCounts')]
    public function testWhatItCounts(\Closure $counted): void
    {
        $this->start(['breakerThreshold' => 2]);
        $this->calls(2, $counted);
        $this->assertOpen();
    }

    /** @return iterable<string, array{Respond}> */
    public static function whatCounts(): iterable
    {
        yield 'a deadline' => [FakeLexQ::hangs()];
        yield 'a lost connection' => [FakeLexQ::drops()];
        yield 'a 500' => [FakeLexQ::fails(500, 'C-004')];
        yield 'a 599' => [FakeLexQ::raw(599, '')];
        yield 'a 502 that is HTML' => [FakeLexQ::raw(502, '<html>')];
        yield 'a 503 with SUCCESS' => [FakeLexQ::raw(503, FakeLexQ::DECISION)];
        yield 'a 500 with I-002' => [FakeLexQ::fails(500, 'I-002')];
        yield 'a 500 with B-008' => [FakeLexQ::fails(500, 'B-008')];
        yield 'a 500 with no code' => [FakeLexQ::raw(500, '{"result":"ERROR"}')];
        yield 'a 500 with P-0031, which only resembles P-003' => [FakeLexQ::fails(500, 'P-0031')];
        yield 'a 500 with p-003' => [FakeLexQ::fails(500, 'p-003')];
    }

    public function testItCountsATimeout(): void
    {
        $this->start(['breakerThreshold' => 1]);
        $this->calls(1, FakeLexQ::hangs(), deadlineMs: 60_000, retries: true);
        $this->assertOpen();
    }

    public function testItCountsADeadlineAfterAnAttemptThatGotAnAnswer(): void
    {
        $this->start(['breakerThreshold' => 1, 'retries' => true]);
        $this->lexq->answer(FakeLexQ::fails(503), FakeLexQ::hangs());
        self::assertSame('deadline after 2 attempts', self::ended(self::call($this->client, deadlineMs: 5000)));
        $this->assertOpen();
    }

    /** @param Respond $reset */
    #[DataProvider('whatResets')]
    public function testWhatResetsTheCount(\Closure $reset): void
    {
        $this->start(['breakerThreshold' => 2]);
        for ($round = 0; $round < 3; $round++) {
            $this->calls(1, FakeLexQ::fails(503));
            $this->calls(1, $reset);
        }
    }

    /** @return iterable<string, array{Respond}> */
    public static function whatResets(): iterable
    {
        yield 'a decision' => [FakeLexQ::decides()];
        yield 'P-003' => [FakeLexQ::fails(500, 'P-003')];
        yield 'P-003 on a 503' => [FakeLexQ::fails(503, 'P-003')];
        yield 'a 400' => [FakeLexQ::fails(400, 'P-015')];
        yield 'a 429' => [FakeLexQ::fails(429)];
        yield 'I-002' => [FakeLexQ::fails(409, 'I-002')];
        yield 'a redirect' => [FakeLexQ::raw(302, '')];
        yield 'a 200 that is not JSON' => [FakeLexQ::raw(200, '<html>')];
        yield 'a 600' => [FakeLexQ::raw(600, '')];
    }

    /** @param \Closure(self): ExecuteResult<string> $sendsNothing */
    #[DataProvider('callsThatSendNothing')]
    public function testACallThatSendsNothingLeavesTheCountAndTheTrialAlone(string $ended, \Closure $sendsNothing): void
    {
        $this->start(['breakerThreshold' => 2]);
        $this->calls(1, FakeLexQ::fails(503));
        self::assertSame($ended, self::ended($sendsNothing($this)));
        // The call neither added to the count nor set it back to zero.
        $this->calls(1, FakeLexQ::fails(503));
        $this->assertOpen();
        // Nor does such a call use up the trial.
        $this->clock->sleep(10 * FakeClock::SECOND);
        self::assertSame($ended, self::ended($sendsNothing($this)));
        $this->calls(3, FakeLexQ::decides());
    }

    /** @return iterable<string, array{string, \Closure(self): ExecuteResult<string>}> */
    public static function callsThatSendNothing(): iterable
    {
        yield 'an invalid request' => ['invalid_input after 0 attempts', static fn(self $test) => self::call($test->client, ['a' => NAN])];
        yield 'a call whose deadline is over before its first attempt' => ['deadline after 0 attempts', static function (self $test): ExecuteResult {
            $test->clock->tick = FakeClock::MILLISECOND;
            try {
                return self::call($test->client, deadlineMs: 1);
            } finally {
                $test->clock->tick = 0;
            }
        }];
    }

    public function testACallThatAnExceptionEndsLeavesTheCountAndTheTrialAlone(): void
    {
        // As when the handler of a signal throws one while the call waits.
        $interrupt = static fn(): never => throw new \DomainException('interrupted');
        $this->start(['breakerThreshold' => 2]);
        $this->calls(1, FakeLexQ::fails(503));
        $this->interrupted($interrupt);
        $this->calls(1, FakeLexQ::fails(503));
        $this->assertOpen();
        $this->clock->sleep(10 * FakeClock::SECOND);
        $this->interrupted($interrupt);
        $this->calls(3, FakeLexQ::decides());
    }

    /** @param Respond $interrupt */
    private function interrupted(\Closure $interrupt): void
    {
        $this->lexq->answer($interrupt);
        $before = count($this->lexq->requests);
        try {
            $this->client->execute('g', [], static fn(LexqException $error): never => self::fail('the fallback ran'));
            self::fail('the call returned');
        } catch (\Throwable $thrown) {
            self::assertInstanceOf(\DomainException::class, $thrown);
            self::assertCount($before + 1, $this->lexq->requests);
        }
    }

    public function testAnInvalidRequestIsNamedAsOneWhileItIsOpen(): void
    {
        $this->start(['breakerThreshold' => 1]);
        $this->calls(1, FakeLexQ::fails(503));
        self::assertSame('invalid_input after 0 attempts', self::ended(self::call($this->client, idempotencyKey: '')));
    }

    /** @param Respond $answer */
    #[DataProvider('trials')]
    public function testTheTrial(\Closure $answer, bool $closes): void
    {
        $this->start(['breakerThreshold' => 2, 'breakerCooldownMs' => 5000]);
        $this->calls(2, FakeLexQ::fails(503));
        $this->assertOpen();
        $this->clock->sleep(5 * FakeClock::SECOND);
        // The trial takes a second, in which other calls get the fallback.
        $this->calls(1, FakeLexQ::after(1000, function (FakeClock $clock, int $timeout) use ($answer) {
            $this->assertOpen();
            return $answer($clock, $timeout);
        }), deadlineMs: 2000);
        self::assertCount(3, $this->lexq->requests);
        if ($closes) {
            // Closed, the breaker counts from zero.
            $this->calls(1, FakeLexQ::fails(503));
            $this->calls(1, FakeLexQ::decides());
            // When it opens again, the place of the trial is free.
            $this->calls(2, FakeLexQ::fails(503));
            $this->assertOpen();
            $this->clock->sleep(5 * FakeClock::SECOND);
            $this->calls(1, FakeLexQ::decides());
            return;
        }
        // The cool-down starts over when the trial ends.
        $this->clock->sleep(5 * FakeClock::SECOND - 1);
        $this->assertOpen();
        $this->clock->sleep(1);
        $this->calls(1, FakeLexQ::decides());
        $this->calls(1, FakeLexQ::decides());
    }

    /** @return iterable<string, array{Respond, bool}> */
    public static function trials(): iterable
    {
        yield 'a decision closes the breaker' => [FakeLexQ::decides(), true];
        yield 'an answer that does not count closes it' => [FakeLexQ::fails(400, 'P-015'), true];
        yield 'P-003 closes it' => [FakeLexQ::fails(500, 'P-003'), true];
        yield 'a 429 closes it' => [FakeLexQ::fails(429), true];
        yield 'a counted failure opens it again' => [FakeLexQ::fails(503), false];
        yield 'a deadline opens it again' => [FakeLexQ::hangs(), false];
    }

    public function testTheTrialGoesThroughWithItsRetries(): void
    {
        $this->start(['breakerThreshold' => 1, 'retries' => true]);
        $this->calls(1, FakeLexQ::fails(503), retries: false);
        $this->clock->sleep(10 * FakeClock::SECOND);
        $this->lexq->answer(FakeLexQ::fails(503), FakeLexQ::decides());
        self::assertSame('decision', self::ended(self::call($this->client)));
        self::assertCount(3, $this->lexq->requests);
    }

    public function testACallFromBeforeItOpenedDoesNotCloseIt(): void
    {
        $this->start(['breakerThreshold' => 1]);
        $this->lexq->answer(FakeLexQ::after(1000, function (FakeClock $clock, int $timeout) {
            // Another call fails while this one waits.
            $this->calls(1, FakeLexQ::fails(503));
            return FakeLexQ::decides()($clock, $timeout);
        }));
        self::assertSame('decision', self::ended(self::call($this->client)));
        $this->assertOpen();
    }

    public function testACallThatFailsWhileItIsOpenDoesNotStartTheCoolDownAgain(): void
    {
        $this->start(['breakerThreshold' => 1]);
        $this->lexq->answer(FakeLexQ::after(1000, function (FakeClock $clock, int $timeout) {
            $this->calls(1, FakeLexQ::fails(503));
            $clock->sleep(9 * FakeClock::SECOND);
            return FakeLexQ::fails(503)($clock, $timeout);
        }));
        self::call($this->client);
        $this->assertOpen();
        $this->clock->sleep(FakeClock::SECOND);
        $this->calls(1, FakeLexQ::decides());
    }

    /** @param Respond $answer */
    #[DataProvider('lateAnswers')]
    public function testACallThatEndsLateLetsNoSecondTrialIn(\Closure $answer): void
    {
        $this->start(['breakerThreshold' => 1]);
        $late = $this->waitingCall($answer);
        $this->calls(1, FakeLexQ::fails(503));
        $this->clock->sleep(10 * FakeClock::SECOND);
        $trial = $this->waitingCall(FakeLexQ::decides());
        try {
            $late->resume();
        } catch (\DomainException) {
            // It ends the call, not the test.
        }
        $this->assertOpen();
        $trial->resume();
        $this->calls(1, FakeLexQ::decides());
    }

    /** @return iterable<string, array{Respond}> */
    public static function lateAnswers(): iterable
    {
        yield 'with a decision' => [FakeLexQ::decides()];
        yield 'with a failure that counts' => [FakeLexQ::fails(503)];
        yield 'with an exception' => [static fn(): never => throw new \DomainException('interrupted')];
    }

    /**
     * Starts a call that gets its answer when the fiber is resumed.
     *
     * @param Respond $answer
     *
     * @return \Fiber<mixed, mixed, mixed, mixed>
     */
    private function waitingCall(\Closure $answer): \Fiber
    {
        $this->lexq->answer(static function (FakeClock $clock, int $timeout) use ($answer): Answer|NoAnswer {
            \Fiber::suspend();
            return $answer($clock, $timeout);
        });
        $call = new \Fiber(fn(): ExecuteResult => self::call($this->client));
        $call->start();
        self::assertTrue($call->isSuspended());
        return $call;
    }

    public function testTheTrialHoldsItsPlaceALittleLongerThanItCanTake(): void
    {
        $store = new RecordingStore($this->newStore());
        $this->start(['breakerThreshold' => 1], $store);
        $this->calls(1, FakeLexQ::fails(503));
        $this->clock->sleep(10 * FakeClock::SECOND);
        $this->calls(1, FakeLexQ::fails(503), deadlineMs: 7900);
        // The breaker opened without an end, and the trial had 7 seconds and 5 more.
        self::assertSame([0, 12], $store->seconds);
    }

    public function testItCanBeTurnedOff(): void
    {
        $this->start(['breaker' => false, 'breakerThreshold' => 1]);
        $this->calls(20, FakeLexQ::fails(503));
    }
}

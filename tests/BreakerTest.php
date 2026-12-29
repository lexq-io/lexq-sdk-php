<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Internal\Breaker;
use LexQ\Internal\BreakerStore;
use LexQ\Internal\MemoryStore;
use LexQ\Tests\Support\BreakerTestCase;
use LexQ\Tests\Support\FakeClock;
use LexQ\Tests\Support\FakeLexQ;
use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\RecordingStore;
use LexQ\Tests\Support\Statements;
use PHPUnit\Framework\Attributes\DataProvider;

/** The circuit breaker of one client object. */
final class BreakerTest extends BreakerTestCase
{
    protected function newStore(): BreakerStore
    {
        return new MemoryStore($this->clock);
    }

    public function testATrialThatEndsLateLeavesTheNextOneItsPlace(): void
    {
        $store = $this->newStore();
        $store->set('opened', 0);
        $breaker = new Breaker($store, $this->clock, 1, 1000);
        $late = $breaker->enter(1000);
        // The place is taken for the second that the call can take and 5 more.
        $this->clock->sleep(6 * FakeClock::SECOND - 1);
        self::assertNull($breaker->enter(1000));
        $this->clock->sleep(1);
        $next = $breaker->enter(1000);
        self::assertNotNull($late?->trial);
        self::assertNotNull($next?->trial);
        $breaker->release($late);
        self::assertNull($breaker->enter(1000));
        $breaker->release($next);
        self::assertNotNull($breaker->enter(1000)?->trial);
    }

    /** @param \Closure(BreakerStore, int): void $end what the trial of another process does as it ends */
    #[DataProvider('otherTrials')]
    public function testATrialOfAnotherProcessEndsWhileACallAsksForItsPlace(\Closure $end, bool $goesThrough): void
    {
        $store = new RecordingStore($this->newStore());
        $store->set('opened', 0);
        $store->meanwhile = fn() => $end($store, $this->clock->now());
        $ticket = (new Breaker($store, $this->clock, 1, 1000))->enter(1000);
        self::assertSame($goesThrough, $ticket !== null);
        self::assertNull($ticket?->trial);
        self::assertNull($store->get('trial'));
    }

    /** @param \Closure(BreakerStore, int): void $end what the trial of another process does as it ends */
    #[DataProvider('otherTrials')]
    public function testATrialOfAnotherProcessEndsRightAfterItKeptACallOut(\Closure $end, bool $goesThrough): void
    {
        $store = new RecordingStore($this->newStore());
        $store->set('opened', 0);
        $store->set('trial', 'of another process');
        $store->afterwards = function () use ($end, $store): void {
            $end($store, $this->clock->now());
            $store->delete('trial');
        };
        $ticket = (new Breaker($store, $this->clock, 1, 1000))->enter(1000);
        self::assertSame($goesThrough, $ticket !== null);
        self::assertNull($ticket?->trial);
    }

    /** @return iterable<string, array{\Closure(BreakerStore, int): void, bool}> */
    public static function otherTrials(): iterable
    {
        yield 'it closed the breaker' => [static function (BreakerStore $store): void {
            $store->delete('opened');
        }, true];
        yield 'it opened the breaker again' => [static function (BreakerStore $store, int $now): void {
            $store->set('opened', $now);
        }, false];
    }

    public function testATrialThatSentNothingLeavesItsPlaceToACallThatItJustKeptOut(): void
    {
        $store = new RecordingStore($this->newStore());
        $store->set('opened', 0);
        $store->set('trial', 'of another process');
        $store->afterwards = static function () use ($store): void {
            $store->delete('trial');
        };
        $breaker = new Breaker($store, $this->clock, 1, 1000);
        self::assertNotNull($breaker->enter(1000)?->trial);
        $store->afterwards = null;
        self::assertNull($breaker->enter(1000));
    }

    /** @param \Closure(RecordingStore, \Closure(): void, \Closure(): void): void $order */
    #[DataProvider('orders')]
    public function testACallFailsWhileATrialSucceeds(\Closure $order): void
    {
        $store = new RecordingStore($this->newStore());
        $breaker = new Breaker($store, $this->clock, 1, 1000);
        $late = $breaker->enter(1000);
        $first = $breaker->enter(1000);
        self::assertNotNull($late);
        self::assertNotNull($first);
        $breaker->failed($first);
        $this->clock->sleep(FakeClock::SECOND);
        $trial = $breaker->enter(1000);
        self::assertNotNull($trial?->trial);
        $order($store, static fn() => $breaker->failed($late), static fn() => $breaker->answered($trial));
        self::assertNull($store->get('opened'));
    }

    /** @return iterable<string, array{\Closure(RecordingStore, \Closure(): void, \Closure(): void): void}> */
    public static function orders(): iterable
    {
        yield 'after it raised the count, before it opens the breaker' => [static function (RecordingStore $store, \Closure $fail, \Closure $succeed): void {
            $store->meanwhile = static function () use ($store, $succeed): void {
                $store->meanwhile = null;
                $succeed();
            };
            $fail();
        }];
        yield 'after the count went, before the breaker closes' => [static function (RecordingStore $store, \Closure $fail, \Closure $succeed): void {
            $store->deleted = static function () use ($store, $fail): void {
                $store->deleted = null;
                $fail();
            };
            $succeed();
        }];
    }

    public function testAFullStoreHoldsNoCallBack(): void
    {
        $store = new RecordingStore($this->newStore());
        $store->set('opened', 0);
        $store->isFull = true;
        $ticket = (new Breaker($store, $this->clock, 1, 1000))->enter(1000);
        self::assertNotNull($ticket);
        self::assertNull($ticket->trial);
    }

    public function testAClockThatWentBackDoesNotKeepItOpen(): void
    {
        $store = $this->newStore();
        $store->set('opened', $this->clock->now() + FakeClock::SECOND);
        self::assertNotNull((new Breaker($store, $this->clock, 1, 1000))->enter(1000)?->trial);
    }

    public function testAnExceptionAnywhereInATrialLeavesTheTrialToALaterCall(): void
    {
        $process = new Process(self::class . '::interruptTrials', settings: ['apc.enable_cli' => 0]);
        self::assertSame(['more than 50 places' => true, 'held back after' => []], $process->next());
    }

    public static function interruptTrials(): void
    {
        Statements::watch();
        $heldBack = [];
        // At 0 nothing interrupts the trial, which loads every class. Loading a class is a place too, so
        // the places stay the same only once every class is loaded.
        for ($place = 0; ; $place++) {
            $test = new self('interruptTrials');
            $test->setUp();
            $client = $test->connect([FakeLexQ::fails(503), FakeLexQ::decides()], ['retries' => false, 'breakerThreshold' => 1]);
            self::call($client);
            $test->clock->sleep(10 * FakeClock::SECOND);
            Statements::interruptAfter($place);
            try {
                self::call($client);
                if ($place > 0) {
                    break;
                }
            } catch (\DomainException) {
                $test->clock->sleep(20 * FakeClock::SECOND);
                if (self::ended(self::call($client)) !== 'decision') {
                    $heldBack[] = $place;
                }
            }
        }
        Statements::interruptAfter(0);
        Process::report(['more than 50 places' => $place > 50, 'held back after' => $heldBack]);
    }
}

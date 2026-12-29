<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

use LexQ\Internal\Clock;

/** A clock that stands still until something waits, so a test takes no time. */
final class FakeClock implements Clock
{
    public const int MILLISECOND = 1_000_000;
    public const int SECOND = 1_000_000_000;

    /** Any number does: only the time between two moments counts. */
    private const int START = 5_000 * self::SECOND;

    /** 2026-11-10 00:00:00 UTC, the date at the start. */
    private const int DATE = 1_794_268_800;

    /** How far each look at the clock moves it, in nanoseconds. */
    public int $tick = 0;

    private int $now = self::START;

    public function now(): int
    {
        return $this->now += $this->tick;
    }

    public function date(): float
    {
        return self::DATE + ($this->now - self::START) / self::SECOND;
    }

    public function sleep(int $nanoseconds): void
    {
        $this->now += $nanoseconds;
    }
}

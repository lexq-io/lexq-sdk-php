<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * The time, which the tests replace.
 *
 * @internal
 */
interface Clock
{
    /**
     * Returns the nanoseconds since a moment in the past that stays the same while the machine runs.
     * Every process on the machine reads the same value.
     */
    public function now(): int;

    /** Returns the date as the seconds since 1970-01-01 00:00 UTC. */
    public function date(): float;

    /** Waits at least this many nanoseconds. */
    public function sleep(int $nanoseconds): void;
}

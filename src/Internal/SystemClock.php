<?php

declare(strict_types=1);

namespace LexQ\Internal;

/** @internal */
final class SystemClock implements Clock
{
    public function now(): int
    {
        return hrtime(true);
    }

    public function date(): float
    {
        return microtime(true);
    }

    public function sleep(int $nanoseconds): void
    {
        $end = hrtime(true) + $nanoseconds;
        // A signal ends usleep() early.
        while (($left = $end - hrtime(true)) > 0) {
            usleep(intdiv($left, 1000) + 1);
        }
    }
}

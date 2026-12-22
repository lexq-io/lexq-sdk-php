<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Where a circuit breaker keeps its state. Each method is one step that no other user of the store
 * can come between.
 *
 * @internal
 */
interface BreakerStore
{
    /** Returns the value under the name, or null when there is none. */
    public function get(string $name): int|string|null;

    public function set(string $name, int|string $value): void;

    /**
     * Sets the value if there is none under the name. Returns whether it did. After $seconds, unless
     * they are 0, the store removes the value by itself.
     */
    public function add(string $name, int|string $value, int $seconds = 0): bool;

    /** Adds one to the number under the name, or sets it to 1 when there is none, and returns it. */
    public function increment(string $name): int;

    public function delete(string $name): void;
}

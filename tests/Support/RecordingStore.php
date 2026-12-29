<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

use LexQ\Internal\BreakerStore;

/** Notes for how many seconds each value was added to another store, and can stand for a store in trouble. */
final class RecordingStore implements BreakerStore
{
    /** @var list<int> */
    public array $seconds = [];

    /** Whether the store has no room for another value. */
    public bool $isFull = false;

    /**
     * Runs before a value is added, as another process can.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $meanwhile = null;

    /**
     * Runs after a value was not added.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $afterwards = null;

    /**
     * Runs after a value was deleted.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $deleted = null;

    public function __construct(private readonly BreakerStore $store) {}

    public function get(string $name): int|string|null
    {
        return $this->store->get($name);
    }

    public function set(string $name, int|string $value): void
    {
        $this->store->set($name, $value);
    }

    public function add(string $name, int|string $value, int $seconds = 0): bool
    {
        $this->seconds[] = $seconds;
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }
        $added = !$this->isFull && $this->store->add($name, $value, $seconds);
        if (!$added && $this->afterwards !== null) {
            ($this->afterwards)();
        }
        return $added;
    }

    public function increment(string $name): int
    {
        return $this->store->increment($name);
    }

    public function delete(string $name): void
    {
        $this->store->delete($name);
        if ($this->deleted !== null) {
            ($this->deleted)();
        }
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Keeps the state in this object, so it lives as long as the client.
 *
 * @internal
 */
final class MemoryStore implements BreakerStore
{
    /**
     * Each value with the time at which it goes, or with null when it stays.
     *
     * @var array<string, array{int|string, int|null}>
     */
    private array $values = [];

    public function __construct(private readonly Clock $clock) {}

    public function get(string $name): int|string|null
    {
        [$value, $end] = $this->values[$name] ?? [null, null];
        return $end === null || $this->clock->now() < $end ? $value : null;
    }

    public function set(string $name, int|string $value): void
    {
        $this->values[$name] = [$value, null];
    }

    public function add(string $name, int|string $value, int $seconds = 0): bool
    {
        if ($this->get($name) !== null) {
            return false;
        }
        $this->values[$name] = [$value, $seconds === 0 ? null : $this->clock->now() + $seconds * 1_000_000_000];
        return true;
    }

    public function increment(string $name): int
    {
        $count = (int) $this->get($name) + 1;
        $this->set($name, $count);
        return $count;
    }

    public function delete(string $name): void
    {
        unset($this->values[$name]);
    }
}

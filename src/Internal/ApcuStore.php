<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Keeps the state in APCu, the memory that the worker processes of one PHP server share. PHP-FPM
 * starts every request with new objects, so there a count in the client would cover the calls of only
 * one request.
 *
 * @internal
 */
final readonly class ApcuStore implements BreakerStore
{
    /** @param string $prefix what the keys of this breaker, and of no other, start with */
    public function __construct(private string $prefix) {}

    public function get(string $name): int|string|null
    {
        $value = apcu_fetch($this->prefix . $name);
        return is_int($value) || is_string($value) ? $value : null;
    }

    public function set(string $name, int|string $value): void
    {
        apcu_store($this->prefix . $name, $value);
    }

    public function add(string $name, int|string $value, int $seconds = 0): bool
    {
        return apcu_add($this->prefix . $name, $value, $seconds) === true;
    }

    public function increment(string $name): int
    {
        // APCu returns false when it has no memory left. The breaker then stays closed.
        return (int) apcu_inc($this->prefix . $name);
    }

    public function delete(string $name): void
    {
        apcu_delete($this->prefix . $name);
    }
}

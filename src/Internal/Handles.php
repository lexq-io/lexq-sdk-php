<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * The cURL handles that no attempt is using. Each keeps the connection of its last attempt open, so
 * that a later one saves the time a new connection takes.
 *
 * @internal
 */
final class Handles
{
    /** The most handles that wait at once, and how long one waits, in nanoseconds. */
    private const int MOST = 64;
    private const int LONGEST_WAIT = 30_000_000_000;

    /**
     * Handles that this process got from the one that forked it. To close one would tell LexQ, in the
     * other process's TLS session, that the connection ends. PHP closes them when this process ends.
     *
     * @var list<list<array{\CurlHandle, int}>>
     *
     * @phpstan-ignore property.onlyWritten (to hold them is all it is for)
     */
    private static array $foreign = [];

    /**
     * The handles with the time each has waited since, the one that waited longest first.
     *
     * @var list<array{\CurlHandle, int}>
     */
    private array $waiting = [];

    /** The process that opened the connections of these handles. */
    private int $process;

    public function __construct(private readonly Clock $clock)
    {
        $this->process = self::process();
    }

    public function __destruct()
    {
        $this->leaveForeign();
    }

    /** Returns a handle that no other attempt uses until it is given back. */
    public function take(): \CurlHandle
    {
        $this->leaveForeign();
        $now = $this->clock->now();
        while ($this->waiting !== [] && $now - $this->waiting[0][1] >= self::LONGEST_WAIT) {
            array_shift($this->waiting);
        }
        $last = array_pop($this->waiting);
        return $last === null ? curl_init() : $last[0];
    }

    /** Takes back a handle after an attempt that left its connection in order. */
    public function giveBack(\CurlHandle $handle): void
    {
        $this->leaveForeign();
        $this->waiting[] = [$handle, $this->clock->now()];
        if (count($this->waiting) > self::MOST) {
            array_shift($this->waiting);
        }
    }

    /** Closes the connections of all handles that wait. */
    public function clear(): void
    {
        $this->leaveForeign();
        $this->waiting = [];
    }

    /** Leaves the handles of another process alone, once this process is a fork of it. */
    private function leaveForeign(): void
    {
        $process = self::process();
        if ($process !== $this->process) {
            self::$foreign[] = $this->waiting;
            $this->waiting = [];
            $this->process = $process;
        }
    }

    /** Returns the number of this process, or 0 where disable_functions turns getmypid() off. */
    private static function process(): int
    {
        return function_exists('getmypid') ? (int) getmypid() : 0;
    }
}

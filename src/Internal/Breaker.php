<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Counts calls, opens when enough of them fail in a row, and after a cool-down lets one trial call
 * through. The calls of many processes can share one through its store.
 *
 * @internal
 */
final readonly class Breaker
{
    /** How many calls counted in a row. */
    private const string COUNT = 'count';

    /** When the breaker last opened. Without it, the breaker is closed. */
    private const string OPENED = 'opened';

    /** The name of the trial that is running. */
    private const string TRIAL = 'trial';

    /** How many seconds longer than its deadline a trial can hold its place. */
    private const int GRACE_SECONDS = 5;

    public function __construct(
        private BreakerStore $store,
        private Clock $clock,
        private int $threshold,
        private int $cooldownMs,
    ) {}

    /**
     * Returns a ticket for a call that may go through, or null while the breaker is open.
     *
     * @param int $deadlineMs how long the call can take
     *
     * @phpstan-impure
     */
    public function enter(int $deadlineMs): ?Ticket
    {
        // The second round is for a call that a trial kept out right before it ended.
        for ($round = 1; $round <= 2; $round++) {
            $opened = $this->store->get(self::OPENED);
            if ($opened === null) {
                return new Ticket();
            }
            if ($this->isCooling((int) $opened)) {
                return null;
            }
            $trial = bin2hex(random_bytes(8));
            // A process that dies in its trial cannot give the place back, and neither can a call
            // that the exception of a signal handler ends right here. So the store takes it back in
            // time.
            if ($this->store->add(self::TRIAL, $trial, intdiv($deadlineMs, 1000) + self::GRACE_SECONDS)) {
                // Another trial can have ended since the first look: then the breaker closed or
                // opened again.
                $opened = $this->store->get(self::OPENED);
                if ($opened !== null && !$this->isCooling((int) $opened)) {
                    return new Ticket($trial);
                }
                $this->store->delete(self::TRIAL);
                return $opened === null ? new Ticket() : null;
            }
            if ($this->store->get(self::TRIAL) !== null) {
                return null;
            }
        }
        // The store is full, and it must not hold every call back.
        return new Ticket();
    }

    /**
     * Notes that a call ended in a way that counts: with a deadline, timeout, or connection failure,
     * or with a 5xx answer without P-003.
     */
    public function failed(Ticket $ticket): void
    {
        if ($ticket->trial !== null) {
            $this->store->set(self::OPENED, $this->clock->now());
            $this->endTrial($ticket);
        } elseif ($this->store->increment(self::COUNT) >= $this->threshold) {
            // An open breaker keeps the time at which it opened.
            $opened = $this->store->add(self::OPENED, $this->clock->now());
            // Another call can have got an answer since the count went up, and closed the breaker.
            if ($opened && (int) $this->store->get(self::COUNT) < $this->threshold) {
                $this->store->delete(self::OPENED);
            }
        }
    }

    /**
     * Notes that a call got an answer that does not count. The count goes back to zero, and a trial
     * closes the breaker.
     */
    public function answered(Ticket $ticket): void
    {
        // Most calls find no count, and a look, unlike a change, holds no other process up.
        if ($this->store->get(self::COUNT) !== null) {
            $this->store->delete(self::COUNT);
        }
        if ($ticket->trial !== null) {
            // The count went first, so a call that fails right now does not open the breaker again.
            $this->store->delete(self::OPENED);
            $this->endTrial($ticket);
        }
    }

    /**
     * Notes that a call sent nothing or did not end. The count stays, and a trial is free again for
     * a later call.
     */
    public function release(Ticket $ticket): void
    {
        $this->endTrial($ticket);
    }

    private function isCooling(int $opened): bool
    {
        $elapsed = $this->clock->now() - $opened;
        return $elapsed >= 0 && $elapsed < $this->cooldownMs * 1_000_000;
    }

    /** Gives the place of the trial back, unless the store gave it to another call in the meantime. */
    private function endTrial(Ticket $ticket): void
    {
        if ($ticket->trial !== null && $this->store->get(self::TRIAL) === $ticket->trial) {
            $this->store->delete(self::TRIAL);
        }
    }
}

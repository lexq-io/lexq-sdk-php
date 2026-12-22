<?php

declare(strict_types=1);

namespace LexQ;

/**
 * One failed attempt to reach LexQ. An attempt that gets a decision ends the call, so a
 * {@see LexqException} never lists one.
 */
final readonly class Attempt
{
    /**
     * @param int|null $status the HTTP status of the answer when the outcome is
     *     {@see Outcome::Response}, and null otherwise
     * @param string|null $errorCode LexQ's errorCode in the answer, or null when the answer has none
     *     of the form the client keeps
     * @param int $durationMs how long the attempt took, in milliseconds
     */
    public function __construct(
        public Outcome $outcome,
        public ?int $status,
        public ?string $errorCode,
        public int $durationMs,
    ) {}
}

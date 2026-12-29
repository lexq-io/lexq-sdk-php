<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Attempt;
use LexQ\LexqException;
use LexQ\Reason;

/**
 * Why an attempt, or the call that ends with it, got no decision.
 *
 * @internal
 */
final readonly class Failure
{
    public function __construct(
        public Reason $reason,
        public string $message,
        public ?int $status = null,
        public ?string $errorCode = null,
        public ?string $traceId = null,
    ) {}

    /**
     * Returns the error of a call that ends with this failure.
     *
     * @param list<Attempt> $attempts
     */
    public function exception(array $attempts, string $idempotencyKey): LexqException
    {
        return new LexqException($this->message, $this->reason, $this->status, $this->errorCode, $this->traceId, $attempts, $idempotencyKey);
    }
}

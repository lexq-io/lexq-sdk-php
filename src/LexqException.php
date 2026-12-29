<?php

declare(strict_types=1);

namespace LexQ;

/**
 * Why a call ended with its fallback. The fallback receives it, and {@see Client::execute} never
 * throws it by itself.
 *
 * The message is one line and can include the message that LexQ sent. The client itself puts neither
 * the API key, nor a value from the facts or contexts, nor a raw response body in it. When the client
 * refused to send the request, {@see getPrevious} returns the exception that stopped it.
 */
final class LexqException extends \RuntimeException
{
    /**
     * @param int|null $status the HTTP status of the answer the call ended on when the reason is
     *     {@see Reason::Response}, and null otherwise
     * @param string|null $errorCode LexQ's errorCode in the answer the call ended on, or null
     * @param string|null $traceId the trace ID of the record that LexQ keeps of a failed execution in
     *     its execution history, or null when the answer the call ended on carries none. Store it as
     *     you would the trace ID of a {@see Decision}
     * @param list<Attempt> $attempts every attempt in order, or an empty list when the call made
     *     none
     * @param string|null $idempotencyKey the key the call used, or null when the client refused the
     *     key itself. When LexQ finished the call's decision and it succeeded, repeating the call with
     *     this key within 24 hours returns the decision, unless a fault on LexQ's side keeps LexQ from
     *     finding it
     */
    public function __construct(
        string $message,
        public readonly Reason $reason,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $traceId = null,
        public readonly array $attempts = [],
        public readonly ?string $idempotencyKey = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

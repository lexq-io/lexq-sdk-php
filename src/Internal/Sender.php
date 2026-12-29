<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Makes the HTTP attempts of a client.
 *
 * @internal
 */
interface Sender
{
    /**
     * Makes one attempt, and reads the whole answer.
     *
     * @param int $timeout how long the attempt can take, in nanoseconds
     */
    public function send(string $url, string $idempotencyKey, string $body, int $timeout): Answer|NoAnswer;
}

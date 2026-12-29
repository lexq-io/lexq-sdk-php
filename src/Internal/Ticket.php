<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * A call's permission to go through the breaker.
 *
 * @internal
 */
final readonly class Ticket
{
    /** @param string|null $trial the name of the trial that the call is, or null for any other call */
    public function __construct(public ?string $trial = null) {}
}

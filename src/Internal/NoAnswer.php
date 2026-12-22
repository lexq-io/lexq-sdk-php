<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * What comes of an attempt that gets no whole answer.
 *
 * @internal
 */
final readonly class NoAnswer
{
    /** @param string|null $cause what kept the answer from arriving, or null when the time ran out */
    public function __construct(public ?string $cause = null) {}
}

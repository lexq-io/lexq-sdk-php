<?php

declare(strict_types=1);

namespace LexQ;

/** How a failed attempt ended. */
enum Outcome: string
{
    /** The whole answer did not arrive within the attempt's timeout. */
    case Timeout = 'timeout';

    /**
     * The attempt could not connect, its connection broke, or what came back was not an HTTP answer
     * the client can read.
     */
    case Connection = 'connection';

    /** An answer came back that is not a decision. */
    case Response = 'response';
}

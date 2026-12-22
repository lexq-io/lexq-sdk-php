<?php

declare(strict_types=1);

namespace LexQ;

/** Why a call ended with its fallback. */
enum Reason: string
{
    /** The circuit breaker is open, so nothing was sent. */
    case BreakerOpen = 'breaker_open';

    /**
     * The client refused to send the request, because of a value in the facts or contexts or
     * because of the idempotency key.
     */
    case InvalidInput = 'invalid_input';

    /** The call's deadline ran out before LexQ's whole answer arrived. */
    case Deadline = 'deadline';

    /**
     * The last attempt did not get its whole answer within its own timeout, which ended before the
     * call's deadline, and no retry followed.
     */
    case Timeout = 'timeout';

    /**
     * The last attempt could not connect, its connection broke, or what came back was not an HTTP
     * answer the client can read.
     */
    case Connection = 'connection';

    /** An answer came back that is not a decision. */
    case Response = 'response';
}

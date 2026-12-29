<?php

declare(strict_types=1);

namespace LexQ;

/** Whether a result holds LexQ's decision or the fallback's value. */
enum Source: string
{
    case LexQ = 'lexq';
    case Fallback = 'fallback';
}

<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/** A request that {@see FakeLexQ} got. */
final readonly class Request
{
    public function __construct(public string $url, public string $idempotencyKey, public string $body, public int $at) {}
}

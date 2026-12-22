<?php

// PHPStan reads this file, and fails when it finds other types or accepts the last call. Nothing
// runs it.

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Decimal;
use LexQ\LexqException;

use function PHPStan\Testing\assertType;

function types(Client $client, Decimal $amount): void
{
    $result = $client->execute('g', ['amount' => $amount], static fn(LexqException $error): Decimal => $amount);
    assertType('LexQ\ExecuteResult<LexQ\Decimal>', $result);
    assertType('LexQ\Decimal|null', $result->value);
    assertType('LexQ\Decision|null', $result->decision);
    assertType('list<LexQ\Attempt>|null', $result->error?->attempts);

    try {
        $client->execute('g', [], static fn(LexqException $error): never => throw new \DomainException('no value', previous: $error));
    } catch (\DomainException) {
        // PHPStan would call this catch dead if it did not know that execute() runs the fallback.
    }

    // A call without its fallback.
    $client->execute('g', []); // @phpstan-ignore arguments.count, argument.templateType
}

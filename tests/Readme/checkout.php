<?php

declare(strict_types=1);

use LexQ\Client;
use LexQ\Decimal;
use LexQ\LexqException;

// Create one client and share it: its calls share its connections and its circuit breaker.
$client = new Client((string) getenv('LEXQ_API_KEY'));

/** Returns what to charge for an order, or null when a rule blocked it. */
function charge(Client $client, string $groupId, string $orderId, string $customerKey, Decimal $amount): ?Decimal
{
    $result = $client->execute(
        $groupId,
        ['paymentAmount' => $amount, 'customerTier' => 'VIP'],
        // What your service does when the call fails: here, charge the full amount.
        fallback: static fn(LexqException $error): Decimal => $amount,
        // A/B routing reads trafficKey from the contexts. In the facts it is ignored.
        // Make it a surrogate key or a keyed hash, never an email address or a phone number.
        // Send it as a string: as JSON numbers, 109 and 109.0 can get different versions.
        contexts: ['trafficKey' => $customerKey],
        idempotencyKey: "checkout-$orderId",
    );
    $decision = $result->decision;
    if ($decision === null) {
        // $result->error says why the call failed.
        return $result->value;
    }

    // Store $decision->traceId with the order.
    // A BLOCK action does not fail the call. It sets isBlocked: true in one of the layers.
    foreach ([$decision->generatedVariables, $decision->mutatedFacts, $decision->inputFacts] as $layer) {
        if (($layer['isBlocked'] ?? null) === true) {
            // $decision->decisionTraces says why each rule LexQ evaluated fired or did not.
            return null;
        }
    }
    // A rule that changed paymentAmount put the new value in mutatedFacts.
    $changed = $decision->mutatedFacts['paymentAmount'] ?? null;
    return $changed instanceof Decimal ? $changed : $amount;
}

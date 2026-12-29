<?php

declare(strict_types=1);

namespace LexQ;

use LexQ\Internal\Contract;
use LexQ\Internal\Text;

/**
 * LexQ's decision.
 *
 * A JSON object or list in it is an array, and a number a {@see Decimal} with the digits LexQ wrote.
 * The properties hold what the Execution API reference shows, and $data holds every field LexQ
 * sent, including any that LexQ added later. The property for a layer, the contexts, or a trace
 * list is an empty array when LexQ left it out or sent null. An answer without a traceId, an
 * executedAt, or a totalProcessingTimeMs is not a decision, and its call ends with the fallback.
 *
 * As a string, and in var_dump() and print_r(), a decision shows its trace ID alone, because the
 * rest holds the facts, which a log should not. json_encode(), var_export(), serialize(), and a cast
 * to an array give everything.
 */
final readonly class Decision implements \Stringable
{
    /**
     * @param string $traceId the execution's audit handle. Store it with the record the decision
     *     applies to
     * @param string $executedAt when LexQ made the decision, as LexQ wrote it
     * @param int $totalProcessingTimeMs how long LexQ took, in milliseconds
     * @param array<array-key, mixed> $inputFacts the facts as LexQ received them
     * @param array<array-key, mixed> $inputContexts the contexts as LexQ received them
     * @param array<array-key, mixed> $mutatedFacts the new value of each fact the request sent that a
     *     rule changed
     * @param array<array-key, mixed> $generatedVariables the keys the request did not send, such as a
     *     SET_FACT target, and keys that only describe the decision, such as paymentAmount__delta.
     *     When a BLOCK action ran and the request did not send isBlocked, it holds isBlocked: true
     * @param list<array<array-key, mixed>> $executionTraces the rules LexQ evaluated. Each entry
     *     says whether the rule matched, and holds the rule's actions, whether or not they ran
     * @param list<array<array-key, mixed>> $decisionTraces why each rule LexQ evaluated fired or did
     *     not
     * @param array<array-key, mixed> $data every field of LexQ's data under the name LexQ gives it.
     *     totalProcessingTimeMs in it is an int, and every other number a {@see Decimal}
     */
    public function __construct(
        public string $traceId,
        public string $executedAt,
        public int $totalProcessingTimeMs,
        #[\SensitiveParameter] public array $inputFacts,
        #[\SensitiveParameter] public array $inputContexts,
        #[\SensitiveParameter] public array $mutatedFacts,
        #[\SensitiveParameter] public array $generatedVariables,
        #[\SensitiveParameter] public array $executionTraces,
        #[\SensitiveParameter] public array $decisionTraces,
        #[\SensitiveParameter] public array $data,
    ) {}

    /** Returns the trace ID in the form LexQ\Decision(traceId: "..."). */
    public function __toString(): string
    {
        return 'LexQ\Decision(traceId: "' . Text::escaped($this->traceId, Contract::MAX_TRACE_ID_LENGTH) . '")';
    }

    /** @return array{traceId: string} */
    public function __debugInfo(): array
    {
        return ['traceId' => $this->traceId];
    }
}

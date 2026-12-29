<?php

declare(strict_types=1);

namespace LexQ;

/**
 * What {@see Client::execute} returns: LexQ's decision, or the value the fallback returned with the
 * error that sent the call to it.
 *
 * As a string, and in var_dump() and print_r(), a result shows its source with the trace ID or the
 * reason alone, because the rest holds the facts, which a log should not. json_encode(),
 * var_export(), serialize(), and a cast to an array give everything, except that json_encode()
 * leaves out the message of an error. PHP refuses to serialize() a result of the fallback while
 * its error keeps the arguments of the call, as it does unless the ini setting
 * zend.exception_ignore_args is on.
 *
 * @template-covariant T
 */
final readonly class ExecuteResult implements \Stringable
{
    /**
     * @param Decision|null $decision LexQ's decision when the source is {@see Source::LexQ}, and
     *     null otherwise
     * @param T|null $value what the fallback returned when the source is {@see Source::Fallback}, and
     *     null otherwise
     * @param LexqException|null $error why the fallback ran when the source is
     *     {@see Source::Fallback}, and null otherwise
     */
    public function __construct(
        public Source $source,
        #[\SensitiveParameter] public ?Decision $decision = null,
        #[\SensitiveParameter] public mixed $value = null,
        public ?LexqException $error = null,
    ) {}

    /** Returns the source with the decision's trace ID or the error's reason. */
    public function __toString(): string
    {
        $about = match (true) {
            $this->decision !== null => ", decision: $this->decision",
            $this->error !== null => ", reason: {$this->error->reason->value}",
            default => '',
        };
        return "LexQ\ExecuteResult(source: {$this->source->value}$about)";
    }

    /** @return array{source: string, traceId?: string, reason?: string} */
    public function __debugInfo(): array
    {
        return ['source' => $this->source->value]
            + ($this->decision === null ? [] : ['traceId' => $this->decision->traceId])
            + ($this->error === null ? [] : ['reason' => $this->error->reason->value]);
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Decimal;
use LexQ\Decision;
use LexQ\Reason;

/**
 * LexQ's answer to one attempt.
 *
 * @internal
 */
final readonly class Answer
{
    private const array LAYERS = ['inputFacts', 'inputContexts', 'mutatedFacts', 'generatedVariables'];
    private const array TRACE_LISTS = ['executionTraces', 'decisionTraces'];

    /**
     * @param string $retryAfter the value of the Retry-After header, or an empty string without one
     * @param string $unread why the client did not read the whole body, in words that follow the
     *     status, or an empty string when it did
     */
    public function __construct(
        public int $status,
        public string $retryAfter,
        #[\SensitiveParameter] private string $body,
        private string $unread = '',
    ) {}

    /** Returns the decision that the answer carries, or why it carries none. */
    public function read(): Decision|Failure
    {
        if ($this->unread !== '') {
            return $this->failure([], $this->unread);
        }
        try {
            $json = new JsonReader($this->body);
        } catch (Unreadable $unreadable) {
            return $this->failure([], $unreadable->getMessage());
        }
        $body = $json->value;
        if (!is_array($body) || !$json->isObject()) {
            return $this->failure([], ' with JSON that is not an object');
        }
        $succeeded = $this->status >= 200 && $this->status < 300;
        if (($body['result'] ?? null) !== 'SUCCESS') {
            return $this->failure($body, $succeeded ? ' without result SUCCESS' : '');
        }
        if (!$succeeded) {
            return $this->failure($body, ' with result SUCCESS, which only a 2xx status can carry');
        }
        $data = $body['data'] ?? null;
        if (!is_array($data) || !$json->isObject('data')) {
            return $this->failure($body, ' with result SUCCESS but no data');
        }
        $decision = self::readDecision($data, $json);
        return is_string($decision) ? $this->failure($body, $decision) : $decision;
    }

    /**
     * @param array<array-key, mixed> $body what the client could read of the body
     * @param string $problem what is wrong with the answer, in words that follow its status, or an
     *     empty string when the status alone says that the call failed
     */
    private function failure(#[\SensitiveParameter] array $body, string $problem): Failure
    {
        if ($this->status >= 300 && $this->status < 400) {
            $problem = ', a redirect, which the client does not follow';
        }
        $code = self::token($body['errorCode'] ?? null, Contract::MAX_ERROR_CODE_LENGTH);
        $message = $body['message'] ?? null;
        // To make a message one line can take five times its length.
        $message = is_string($message) && Memory::hasRoom(5 * strlen($message)) ? Text::oneLine($message, Contract::MAX_MESSAGE_LENGTH) : '';
        // Only an answer that reports a failure carries the trace ID of a failed execution.
        $data = ($body['result'] ?? null) === 'ERROR' ? $body['data'] ?? null : null;
        return new Failure(
            Reason::Response,
            "LexQ answered $this->status" . ($code === null ? '' : " $code") . $problem . ($message === '' ? '' : ": $message"),
            $this->status,
            $code,
            is_array($data) ? self::token($data['traceId'] ?? null, Contract::MAX_TRACE_ID_LENGTH) : null,
        );
    }

    /**
     * Returns the value if it is a text of 1 to $longest ASCII letters, digits, hyphens, or
     * underscores, the form of the error codes and the trace IDs that an error keeps, or else null.
     */
    private static function token(#[\SensitiveParameter] mixed $value, int $longest): ?string
    {
        return is_string($value) && strlen($value) <= $longest && preg_match('/^[A-Za-z0-9_-]+$/D', $value) === 1 ? $value : null;
    }

    /**
     * Returns the decision that the data holds, or what is wrong with the answer, in words that
     * follow its status and never quote it.
     *
     * @param array<array-key, mixed> $data
     */
    private static function readDecision(#[\SensitiveParameter] array $data, #[\SensitiveParameter] JsonReader $json): Decision|string
    {
        $incomplete = ' with result SUCCESS but a decision ';
        $traceId = $data['traceId'] ?? null;
        if (!is_string($traceId) || $traceId === '') {
            return $incomplete . 'without a traceId';
        }
        $executedAt = $data['executedAt'] ?? null;
        if (!is_string($executedAt) || $executedAt === '') {
            return $incomplete . 'without executedAt';
        }
        $milliseconds = $data['totalProcessingTimeMs'] ?? null;
        if (!$milliseconds instanceof Decimal) {
            return $incomplete . 'whose totalProcessingTimeMs is not a number';
        }
        $milliseconds = self::wholeNumber((string) $milliseconds);
        if ($milliseconds === null) {
            return $incomplete . 'whose totalProcessingTimeMs is not a whole number that fits in 64 bits';
        }
        foreach (self::LAYERS as $name) {
            if (isset($data[$name]) && !(is_array($data[$name]) && $json->isObject('data', $name))) {
                return $incomplete . "whose $name is not an object";
            }
        }
        foreach (self::TRACE_LISTS as $name) {
            if (isset($data[$name]) && !(is_array($data[$name]) && $json->isListOfObjects('data', $name))) {
                return $incomplete . "whose $name is not a list of objects";
            }
        }
        // The change makes a copy of the array, though not of what is in it.
        if (!$json->hasRoom(2 * count($data) * JsonReader::KEYED_ENTRY)) {
            return Memory::SHORT;
        }
        $data['totalProcessingTimeMs'] = $milliseconds;
        /**
         * @var array{
         *     inputFacts?: array<array-key, mixed>|null,
         *     inputContexts?: array<array-key, mixed>|null,
         *     mutatedFacts?: array<array-key, mixed>|null,
         *     generatedVariables?: array<array-key, mixed>|null,
         *     executionTraces?: list<array<array-key, mixed>>|null,
         *     decisionTraces?: list<array<array-key, mixed>>|null,
         * } $data
         */
        return new Decision(
            $traceId,
            $executedAt,
            $milliseconds,
            $data['inputFacts'] ?? [],
            $data['inputContexts'] ?? [],
            $data['mutatedFacts'] ?? [],
            $data['generatedVariables'] ?? [],
            $data['executionTraces'] ?? [],
            $data['decisionTraces'] ?? [],
            $data,
        );
    }

    /**
     * Returns the value of a JSON number that is whole and fits in 64 bits, such as 3, 3.0, or 3e2,
     * or else null. It writes no zero for an exponent before it knows that the number fits, so
     * 1e999999999 takes no longer than 3.
     */
    private static function wholeNumber(string $number): ?int
    {
        preg_match('/^(-?)([0-9]++)(?:\.([0-9]++))?(?:[eE]\+?(-?)0*+([0-9]*+))?$/D', $number, $found);
        [, $minus, $whole, $fraction, $exponentMinus, $exponent] = $found + ['', '', '', '', '', ''];
        $digits = ltrim($whole . $fraction, '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($exponent) > 9) {
            // No number of at most MAX_RESPONSE_NUMBER_LENGTH characters with such an exponent fits.
            return null;
        }
        $significant = rtrim($digits, '0');
        $zeros = (int) ($exponentMinus . $exponent) - strlen($fraction) + strlen($digits) - strlen($significant);
        if ($zeros < 0 || strlen($significant) + $zeros > 19) {
            return null;
        }
        $written = $minus . $significant . str_repeat('0', $zeros);
        // PHP gives the nearest int for a number that no int holds.
        return (string) (int) $written === $written ? (int) $written : null;
    }
}

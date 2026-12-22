<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Attempt;
use LexQ\Decision;
use LexQ\LexqException;
use LexQ\Outcome;
use LexQ\Reason;

/**
 * Makes the calls of one client, and holds what they share.
 *
 * @internal
 */
final readonly class Caller
{
    /** A millisecond in nanoseconds. */
    private const int MILLISECOND = 1_000_000;

    /** @param Breaker|null $breaker null when the breaker is off */
    public function __construct(
        private string $baseUrl,
        private Sender $sender,
        private ?Breaker $breaker,
        private Clock $clock,
        private int $deadlineMs,
        private int $attemptTimeoutMs,
        private bool $retries,
    ) {}

    /**
     * Returns LexQ's decision, or the error for the fallback.
     *
     * @param array<array-key, mixed>|\stdClass $facts
     * @param array<array-key, mixed>|\stdClass|null $contexts
     *
     * @throws \InvalidArgumentException when an argument is out of range
     */
    public function execute(
        string $groupId,
        #[\SensitiveParameter] array|\stdClass $facts,
        #[\SensitiveParameter] array|\stdClass|null $contexts,
        #[\SensitiveParameter] ?string $idempotencyKey,
        ?int $deadlineMs,
        ?bool $retries,
    ): Decision|LexqException {
        $began = $this->clock->now();
        $url = Url::group($this->baseUrl, $groupId);
        foreach (['facts' => $facts, 'contexts' => $contexts] as $name => $object) {
            if (is_array($object) && $object !== [] && array_is_list($object)) {
                throw new \InvalidArgumentException("$name must be an array with string keys or a stdClass, not a list");
            }
        }
        $deadlineMs = $deadlineMs === null ? $this->deadlineMs : self::milliseconds('deadlineMs', $deadlineMs);
        $retries ??= $this->retries;

        // The error leaves out a key that the client refuses, because such a key can hold a line break.
        $key = null;
        try {
            $key = $idempotencyKey === null ? self::newKey() : self::checkedKey($idempotencyKey);
            $body = JsonWriter::write($facts, $contexts);
        } catch (Refusal $refusal) {
            return new LexqException($refusal->getMessage(), Reason::InvalidInput, idempotencyKey: $key, previous: $refusal);
        }

        if ($this->breaker === null) {
            return $this->attempts($url, $key, $body, $began, $deadlineMs, $retries);
        }
        $ticket = $this->breaker->enter($deadlineMs);
        if ($ticket === null) {
            return new LexqException('The circuit breaker is open, so the call did not reach LexQ', Reason::BreakerOpen, idempotencyKey: $key);
        }
        $ended = null;
        try {
            return $ended = $this->attempts($url, $key, $body, $began, $deadlineMs, $retries);
        } finally {
            if ($ended === null || $ended instanceof LexqException && $ended->attempts === []) {
                // An exception from a signal handler ended the call, or it sent nothing.
                $this->breaker->release($ticket);
            } elseif ($ended instanceof LexqException && self::counts($ended)) {
                $this->breaker->failed($ticket);
            } else {
                $this->breaker->answered($ticket);
            }
        }
    }

    /**
     * Returns the milliseconds if a call can take that long: at least 1, and at most a day.
     *
     * @throws \InvalidArgumentException
     */
    public static function milliseconds(string $name, int $milliseconds): int
    {
        if ($milliseconds < 1 || $milliseconds > 86_400_000) {
            throw new \InvalidArgumentException("$name must be from 1 to 86400000 milliseconds");
        }
        return $milliseconds;
    }

    /**
     * Sends the request until it gets a decision, gets an answer that is not worth another attempt, or
     * runs out of time or attempts.
     */
    private function attempts(string $url, string $key, #[\SensitiveParameter] string $body, int $began, int $deadlineMs, bool $retries): Decision|LexqException
    {
        $end = $began + $deadlineMs * self::MILLISECOND;
        $outOfTime = new Failure(Reason::Deadline, "LexQ did not answer within the $deadlineMs ms deadline");
        $made = [];
        $resent = false;
        while (true) {
            $started = $this->clock->now();
            $left = $end - $started;
            if ($left <= 0) {
                return $outOfTime->exception($made, $key);
            }
            $timeout = $retries ? min($left, $this->attemptTimeoutMs * self::MILLISECOND) : $left;
            $answer = $this->sender->send($url, $key, $body, $timeout);
            $failed = match (true) {
                $answer instanceof Answer => $answer->read(),
                $answer->cause === null => new Failure(Reason::Timeout, 'LexQ did not answer within the ' . round($timeout / self::MILLISECOND) . ' ms attempt timeout'),
                default => new Failure(Reason::Connection, "Could not reach LexQ: $answer->cause"),
            };
            if ($failed instanceof Decision) {
                return $failed;
            }
            $attempt = new Attempt(
                Outcome::from($failed->reason->value),
                $failed->status,
                $failed->errorCode,
                (int) round(($this->clock->now() - $started) / self::MILLISECOND),
            );
            $made[] = $attempt;
            if ($attempt->outcome === Outcome::Timeout && $timeout === $left) {
                return $outOfTime->exception($made, $key);
            }
            if (!$retries || count($made) === Contract::MAX_ATTEMPTS) {
                return $failed->exception($made, $key);
            }
            $wait = Retry::wait($attempt, count($made), $resent, $answer instanceof Answer ? $answer->retryAfter : '', $this->clock->date());
            if ($wait === null || $wait >= $end - $this->clock->now()) {
                return $failed->exception($made, $key);
            }
            $resent = $resent || Retry::mayHaveRun($attempt);
            $this->clock->sleep($wait);
        }
    }

    /**
     * Whether a call that ended with this error adds one to the breaker's count. A P-003 does not:
     * LexQ answered, and an action of one rule failed.
     */
    private static function counts(LexqException $error): bool
    {
        return $error->reason !== Reason::Response
            || $error->status >= 500 && $error->status < 600 && $error->errorCode !== Retry::ACTION_FAILED;
    }

    /**
     * Returns the idempotency key if a header carries it unchanged.
     *
     * @throws Refusal
     */
    private static function checkedKey(#[\SensitiveParameter] string $key): string
    {
        if ($key === '') {
            throw new Refusal('idempotencyKey is empty');
        }
        if (preg_match('/^[!-~](?:[ -~]*[!-~])?$/D', $key) !== 1) {
            throw new Refusal('idempotencyKey must be printable ASCII with no space at either end, so a header carries it unchanged. Hash an ID that is not ASCII first');
        }
        return $key;
    }

    /** Returns a random UUID (version 4). */
    private static function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

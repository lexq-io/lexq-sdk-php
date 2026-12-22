<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

use LexQ\Client;
use LexQ\ExecuteResult;
use LexQ\Internal\Breaker;
use LexQ\Internal\BreakerStore;
use LexQ\Internal\Caller;
use LexQ\Internal\Clock;
use LexQ\Internal\MemoryStore;
use LexQ\Internal\Sender;
use LexQ\LexqException;
use PHPUnit\Framework\TestCase;

/**
 * A test that makes calls.
 *
 * @phpstan-import-type Respond from FakeLexQ
 *
 * @phpstan-type Options array{
 *     baseUrl?: string,
 *     deadlineMs?: int,
 *     attemptTimeoutMs?: int,
 *     retries?: bool,
 *     breaker?: bool,
 *     breakerThreshold?: int,
 *     breakerCooldownMs?: int,
 * }
 */
abstract class CallTestCase extends TestCase
{
    protected const string API_KEY = 'lexq-test-key';

    protected FakeClock $clock;
    protected FakeLexQ $lexq;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
    }

    /**
     * Returns a client whose requests go to $this->lexq, in the time of $this->clock.
     *
     * @param list<Respond> $answers
     * @param Options $options
     */
    protected function connect(array $answers, array $options = [], ?BreakerStore $store = null): Client
    {
        $this->lexq = new FakeLexQ($this->clock, ...$answers);
        return self::replaceNetwork(new Client(self::API_KEY, ...$options), $this->lexq, $this->clock, $store ?? new MemoryStore($this->clock));
    }

    /** Has a client send its requests elsewhere. What its options said stays. */
    protected static function replaceNetwork(Client $client, Sender $sender, Clock $clock, BreakerStore $store): Client
    {
        $property = new \ReflectionProperty(Client::class, 'caller');
        $caller = $property->getValue($client);
        assert($caller instanceof Caller);
        $breaker = self::property($caller, 'breaker');
        $breaker = $breaker instanceof Breaker ? self::copy($breaker, ['store' => $store, 'clock' => $clock]) : null;
        $property->setValue($client, self::copy($caller, ['sender' => $sender, 'clock' => $clock, 'breaker' => $breaker]));
        return $client;
    }

    /** Returns what an object keeps private. */
    protected static function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    /**
     * Returns a new object with other values for some of its properties.
     *
     * @template T of object
     *
     * @param T $original an object whose constructor has a parameter for each of its properties
     * @param array<string, mixed> $changes
     *
     * @return T
     */
    private static function copy(object $original, array $changes): object
    {
        $class = new \ReflectionClass($original);
        $values = [];
        foreach ($class->getProperties() as $property) {
            $values[$property->getName()] = $property->getValue($original);
        }
        return $class->newInstance(...$changes + $values);
    }

    /**
     * Makes a call without facts, unless others are given, whose fallback returns 'fallback'.
     *
     * @param array<array-key, mixed>|\stdClass $facts
     * @param array<array-key, mixed>|\stdClass|null $contexts
     *
     * @return ExecuteResult<string>
     */
    protected static function call(
        Client $client,
        array|\stdClass $facts = [],
        array|\stdClass|null $contexts = null,
        ?string $idempotencyKey = null,
        ?int $deadlineMs = null,
        ?bool $retries = null,
    ): ExecuteResult {
        return $client->execute('g', $facts, static fn(LexqException $error): string => 'fallback', $contexts, $idempotencyKey, $deadlineMs, $retries);
    }

    /**
     * Describes how a call ended: the reason, status, and code of its error, and its attempts.
     *
     * @param ExecuteResult<mixed> $result
     */
    protected static function ended(ExecuteResult $result): string
    {
        $error = $result->error;
        if ($error === null) {
            return 'decision';
        }
        $parts = array_filter([$error->reason->value, $error->status, $error->errorCode], static fn(string|int|null $part): bool => $part !== null);
        return implode(' ', $parts) . ' after ' . count($error->attempts) . ' attempts';
    }

    /**
     * Waits until libcurl checks a kept connection before it uses it again. Versions 8.22.0 and 8.23.0
     * do that only when its last answer is at least a second old.
     */
    protected static function waitForTheCheck(): void
    {
        if (in_array(curl_version()['version'] ?? '', ['8.22.0', '8.23.0'], true)) {
            usleep(1_050_000);
        }
    }

    /**
     * Returns the error of a call that ended with the fallback.
     *
     * @param ExecuteResult<mixed> $result
     */
    protected static function error(ExecuteResult $result): LexqException
    {
        self::assertNotNull($result->error, 'the call got a decision');
        return $result->error;
    }
}

<?php

declare(strict_types=1);

namespace LexQ;

use LexQ\Internal\ApcuStore;
use LexQ\Internal\Breaker;
use LexQ\Internal\Caller;
use LexQ\Internal\Contract;
use LexQ\Internal\CurlSender;
use LexQ\Internal\MemoryStore;
use LexQ\Internal\SystemClock;
use LexQ\Internal\Url;

/**
 * Calls the execution API of LexQ (https://lexq.io).
 *
 * A backend service sends facts, such as an order's amount and the customer's tier, and LexQ
 * evaluates the deployed rules and returns the decision. {@see execute} makes that call with a
 * deadline, retries, a circuit breaker, and a fallback, which returns the value the service uses when
 * the call fails.
 *
 * Create one client and share it: its calls share the connections it keeps open and its circuit
 * breaker. Where APCu is on, every client with the same API key, base URL, and breaker settings
 * shares the breaker, in every process that shares the APCu memory, such as the workers of PHP-FPM.
 */
final class Client
{
    /** The version of this package. The client sends it in its User-Agent. */
    public const string VERSION = '0.1.0';

    /** What the calls of this client share. The tests replace it. */
    private Caller $caller;

    /**
     * @param string $apiKey a LexQ API key. Keep it on the server
     * @param string $baseUrl where calls go. A path in it stays in front of the path of the API. Plain
     *     http is accepted only for localhost, 127.0.0.1, and [::1]
     * @param int $deadlineMs how long a call can take, in milliseconds, at most a day. The deadline
     *     covers every attempt and every wait between attempts, but not the fallback
     * @param int $attemptTimeoutMs how long one attempt can take while retries are on, in
     *     milliseconds. It is cut to the time left before the deadline
     * @param bool $retries whether a call sends a failed attempt again. With retries off, a call makes
     *     one attempt, which has the whole deadline
     * @param bool $breaker whether the circuit breaker is on
     * @param int $breakerThreshold how many counted calls in a row open the circuit breaker
     * @param int $breakerCooldownMs how long the circuit breaker stays open before it lets a trial call
     *     through, in milliseconds
     *
     * @throws \InvalidArgumentException when an argument is out of range
     * @throws \RuntimeException in a web page that runs PHP compiled with Emscripten and in a
     *     mobile app built with NativePHP, where the key would reach every user. Keep the client
     *     out of every other page and app on its users' devices for the same reason. It starts
     *     there, because it cannot always tell them from a server
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] string $baseUrl = Contract::DEFAULT_BASE_URL,
        int $deadlineMs = Contract::DEFAULT_DEADLINE_MS,
        int $attemptTimeoutMs = Contract::DEFAULT_ATTEMPT_TIMEOUT_MS,
        bool $retries = true,
        bool $breaker = true,
        int $breakerThreshold = Contract::DEFAULT_BREAKER_THRESHOLD,
        int $breakerCooldownMs = Contract::DEFAULT_BREAKER_COOLDOWN_MS,
    ) {
        self::requireServer();
        if (preg_match('/^[!-~]+$/D', $apiKey) !== 1) {
            throw new \InvalidArgumentException('apiKey must be a LexQ API key: printable ASCII with no spaces');
        }
        $baseUrl = Url::base($baseUrl);
        Caller::milliseconds('deadlineMs', $deadlineMs);
        Caller::milliseconds('attemptTimeoutMs', $attemptTimeoutMs);
        Caller::milliseconds('breakerCooldownMs', $breakerCooldownMs);
        if ($breakerThreshold < 1) {
            throw new \InvalidArgumentException('breakerThreshold must be at least 1');
        }

        $clock = new SystemClock();
        $shared = null;
        if ($breaker) {
            // The hash keeps the API key out of the names that APCu lists.
            $name = hash('sha256', serialize([$baseUrl, $apiKey, $breakerThreshold, $breakerCooldownMs]));
            $store = function_exists('apcu_enabled') && apcu_enabled() ? new ApcuStore("lexq-sdk-php:$name:") : new MemoryStore($clock);
            $shared = new Breaker($store, $clock, $breakerThreshold, $breakerCooldownMs);
        }
        $this->caller = new Caller($baseUrl, new CurlSender($apiKey, $clock), $shared, $clock, $deadlineMs, $attemptTimeoutMs, $retries);
    }

    /**
     * Sends the facts to a policy group and returns LexQ's decision, or the value that the fallback
     * returns when the call fails.
     *
     * The fallback receives the {@see LexqException} that ended the call and returns the caller's own
     * value. It runs for every failure, outside the deadline. An exception that it throws comes out of
     * this method.
     *
     * Every attempt of a call sends the same Idempotency-Key and the same bytes. LexQ may still finish
     * and bill a decision whose request went out before the call ran out of time.
     *
     * The facts and the contexts can hold strings, ints, floats, bools, nulls, {@see Decimal} and
     * BcMath\Number numbers, arrays, and stdClass objects. To send an exact amount, use a Decimal. An
     * array whose keys are 0, 1, 2, and so on is a list, and so is an empty one: send an empty object
     * as a stdClass. Any other object, such as a DateTime or an enum, ends the call with the fallback.
     *
     * @template T
     *
     * @param string $groupId the ID of the policy group
     * @param array<array-key, mixed>|\stdClass $facts the facts by name
     * @param callable(LexqException): T $fallback returns the value to use when the call fails
     * @param-immediately-invoked-callable $fallback
     * @param array<array-key, mixed>|\stdClass|null $contexts more about the call, by name. LexQ stores
     *     all of it with the execution, so keep personal data out of it. A/B routing reads trafficKey
     *     from here: make it a surrogate key or a keyed hash, never an email address or a phone number.
     *     Send it as a string: LexQ routes a JSON number by the way it is written, so 109 and 109.0 can
     *     get different versions. In the facts, trafficKey is ignored
     * @param string|null $idempotencyKey the key that every attempt sends, or null to have the client
     *     make one for this call. A key is one or more printable ASCII characters with no space at
     *     either end, and LexQ takes up to 255 of them. LexQ stores it with the execution, so keep
     *     personal data out of it, and hash an ID that is longer or not ASCII
     * @param int|null $deadlineMs the deadline of this call, in milliseconds, or null for the client's
     * @param bool|null $retries whether this call sends a failed attempt again, or null for what the
     *     client does
     *
     * @return ExecuteResult<T>
     *
     * @throws \InvalidArgumentException when an argument is out of range. The call sends nothing, and
     *     the fallback does not run
     */
    public function execute(
        string $groupId,
        #[\SensitiveParameter] array|\stdClass $facts,
        #[\SensitiveParameter] callable $fallback,
        #[\SensitiveParameter] array|\stdClass|null $contexts = null,
        #[\SensitiveParameter] ?string $idempotencyKey = null,
        ?int $deadlineMs = null,
        ?bool $retries = null,
    ): ExecuteResult {
        $ended = $this->caller->execute($groupId, $facts, $contexts, $idempotencyKey, $deadlineMs, $retries);
        return $ended instanceof Decision
            ? new ExecuteResult(Source::LexQ, decision: $ended)
            : new ExecuteResult(Source::Fallback, value: $fallback($ended), error: $ended);
    }

    /**
     * Shows nothing in var_dump() and print_r().
     *
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('LexQ\Client cannot be serialized, because it holds the API key');
    }

    /** @param array<mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('LexQ\Client cannot be unserialized');
    }

    /** @throws \RuntimeException where the API key would reach the users of the program */
    private static function requireServer(): void
    {
        // A server can turn these functions off with disable_functions.
        if (function_exists('php_uname') && php_uname('s') === 'Emscripten') {
            // PHP compiled to WebAssembly, as it runs in a web page.
            throw new \RuntimeException('LexQ\Client runs on a server only: in a web page, the API key would reach every user of the page');
        }
        if (function_exists('getenv') && in_array(getenv('NATIVEPHP_PLATFORM'), ['ios', 'android'], true)) {
            // The app shells of NativePHP set this variable before PHP starts.
            throw new \RuntimeException('LexQ\Client runs on a server only: in a mobile app, the API key would reach every user of the app');
        }
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

use LexQ\Internal\Answer;
use LexQ\Internal\NoAnswer;
use LexQ\Internal\Sender;

/**
 * A LexQ that is not on a network. It answers each request with the next of its answers, and with
 * the last one from then on.
 *
 * @phpstan-type Respond \Closure(FakeClock, int): (Answer|NoAnswer)
 */
final class FakeLexQ implements Sender
{
    /** The body of a decision. */
    public const string DECISION = '{"result":"SUCCESS","data":{"traceId":"trace-1","executedAt":"2026-11-10T00:00:00Z","totalProcessingTimeMs":3}}';

    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Respond> */
    private array $answers;

    /** @param Respond ...$answers */
    public function __construct(private readonly FakeClock $clock, \Closure ...$answers)
    {
        $this->answers = array_values($answers);
    }

    /** @param Respond ...$answers */
    public function answer(\Closure ...$answers): void
    {
        $this->answers = array_values($answers);
    }

    public function send(string $url, string $idempotencyKey, string $body, int $timeout): Answer|NoAnswer
    {
        $this->requests[] = new Request($url, $idempotencyKey, $body, $this->clock->now());
        $respond = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        return $respond($this->clock, $timeout);
    }

    /** @return Respond */
    public static function raw(int $status, string $body, string $retryAfter = ''): \Closure
    {
        return static fn(): Answer => new Answer($status, $retryAfter, $body);
    }

    /** @return Respond */
    public static function decides(): \Closure
    {
        return self::raw(200, self::DECISION);
    }

    /** @return Respond */
    public static function fails(int $status, string $code = '', string $retryAfter = ''): \Closure
    {
        return self::raw($status, json_encode(['result' => 'ERROR', 'message' => 'It failed.'] + ($code === '' ? [] : ['errorCode' => $code]), JSON_THROW_ON_ERROR), $retryAfter);
    }

    /**
     * No answer until the attempt runs out of time.
     *
     * @return Respond
     */
    public static function hangs(): \Closure
    {
        return static function (FakeClock $clock, int $timeout): NoAnswer {
            $clock->sleep($timeout);
            return new NoAnswer();
        };
    }

    /**
     * A connection that breaks.
     *
     * @return Respond
     */
    public static function drops(): \Closure
    {
        return static fn(): NoAnswer => new NoAnswer('the connection closed before the whole answer arrived');
    }

    /**
     * Another answer, after some milliseconds.
     *
     * @param Respond $respond
     *
     * @return Respond
     */
    public static function after(int $milliseconds, \Closure $respond): \Closure
    {
        return static function (FakeClock $clock, int $timeout) use ($milliseconds, $respond): Answer|NoAnswer {
            $wait = $milliseconds * FakeClock::MILLISECOND;
            if ($wait >= $timeout) {
                return self::hangs()($clock, $timeout);
            }
            $clock->sleep($wait);
            return $respond($clock, $timeout - $wait);
        };
    }
}

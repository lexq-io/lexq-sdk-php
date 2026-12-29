<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/**
 * A server on 127.0.0.1, in a process of its own, that answers by a plan.
 *
 * The plan has the answers for each connection in turn, and the last connection of the plan stands
 * for all that follow. The answers of a connection go to its requests in turn, and the last one goes
 * to all that follow. An answer is the bytes to send, or a list of steps: bytes, {@see repeat},
 * {@see trickle}, {@see pause}, {@see tunnel}, {@see signal}, self::ECHO, self::CLOSE, and self::HANG.
 *
 * @phpstan-type Order array{string, string|int|float, 2?: int}
 * @phpstan-type Plan non-empty-list<non-empty-list<string|list<string|Order>>>
 */
final class Server
{
    /** Closes the connection. */
    public const array CLOSE = ['close', 0];

    /** Says nothing more, and waits until the client closes the connection. */
    public const array HANG = ['hang', 0];

    /** Sends a decision whose inputFacts are the facts of the request. */
    public const array ECHO = ['echo', 0];

    /** What the data of the answers that {@see decision} makes begins with. */
    private const string DATA = '"traceId":"trace-1","executedAt":"2026-11-10T00:00:00Z","totalProcessingTimeMs":3';

    /** Where the server listens, such as 127.0.0.1:49152. */
    public readonly string $address;

    private readonly Process $process;

    /** @var list<Event> */
    private array $events = [];

    /**
     * @param Plan $plan
     * @param string|null $certificate the file with the certificate and the key, for a server that
     *     speaks TLS
     * @param bool $hasty whether the server answers a request once it has the head, and never reads
     *     the body
     * @param int|null $version the one version of TLS that the server speaks, such as
     *     STREAM_CRYPTO_PROTO_TLSv1_2, or null for all that OpenSSL has
     */
    public function __construct(array $plan, ?string $certificate = null, string $host = '127.0.0.1', bool $hasty = false, ?int $version = null)
    {
        $this->process = new Process(self::class . '::run', [$plan, $certificate, $host, $hasty, $version]);
        $address = $this->process->next();
        assert(is_string($address));
        $this->address = $address;
    }

    /** Returns an answer with a JSON body. */
    public static function json(int $status, string $body, string $headers = ''): string
    {
        return "HTTP/1.1 $status Status\r\nContent-Type: application/json\r\n{$headers}Content-Length: " . strlen($body) . "\r\n\r\n$body";
    }

    /** Returns an answer with a decision, whose data has these further fields. */
    public static function decision(string $data = ''): string
    {
        return self::json(200, '{"result":"SUCCESS","data":{' . self::DATA . ($data === '' ? '' : ",$data") . '}}');
    }

    /** @return Order */
    public static function repeat(string $bytes, int $times): array
    {
        return ['repeat', $bytes, $times];
    }

    /**
     * Sends the bytes again and again with a pause between, until the connection takes no more, and
     * reports how many it took.
     *
     * @return Order
     */
    public static function trickle(string $bytes, int $times): array
    {
        return ['trickle', $bytes, $times];
    }

    /** @return Order */
    public static function pause(float $seconds): array
    {
        return ['pause', $seconds];
    }

    /**
     * Passes the rest of the connection on to another server.
     *
     * @return Order
     */
    public static function tunnel(string $address): array
    {
        return ['tunnel', $address];
    }

    /**
     * Sends a signal to a process.
     *
     * @return Order
     */
    public static function signal(int $process, int $signal): array
    {
        return ['signal', $process, $signal];
    }

    /**
     * Returns the requests that arrived so far. A body of more than 16 KiB is left out.
     *
     * @return list<Event>
     */
    public function requests(): array
    {
        return $this->events('request');
    }

    /**
     * Returns what happened so far under this name.
     *
     * @return list<Event>
     */
    public function events(string $name): array
    {
        $this->process->ask();
        do {
            $event = $this->next();
        } while ($event->name !== 'sync');
        return array_values(array_filter($this->events, static fn(Event $event): bool => $event->name === $name));
    }

    /** Returns the next event with this name on the connection, or the one that was reported before. */
    public function await(string $name, int $connection): Event
    {
        foreach ($this->events as $event) {
            if ($event->name === $name && $event->connection === $connection) {
                return $event;
            }
        }
        do {
            $event = $this->next();
        } while ($event->name !== $name || $event->connection !== $connection);
        return $event;
    }

    private function next(): Event
    {
        $fields = $this->process->next();
        assert(is_array($fields));
        /** @var array{int, string, string, string, float} $fields */
        $event = new Event($fields[0], $fields[1], (string) base64_decode($fields[2], true), (string) base64_decode($fields[3], true), $fields[4]);
        if ($event->name !== 'sync') {
            $this->events[] = $event;
        }
        return $event;
    }

    // What follows runs in the process of the server.

    /**
     * The fibers that wait, each for a stream to have something to read, or room for something to
     * send, or for a moment.
     *
     * @var array<int, array{\Fiber<mixed, mixed, mixed, mixed>, resource|null, bool, float}>
     */
    private static array $waiting = [];

    /**
     * Accepts connections and answers each in a fiber.
     *
     * @param Plan $plan
     */
    public static function run(array $plan, ?string $certificate, string $host, bool $hasty, ?int $version): never
    {
        // Without this, a piece that follows another waits until the client has confirmed the first one.
        $context = stream_context_create(['socket' => ['tcp_nodelay' => true]]);
        $listener = stream_socket_server("tcp://$host:0", context: $context);
        assert(is_resource($listener));
        Process::report(stream_socket_get_name($listener, false));
        $count = 0;
        while (true) {
            $read = ['listener' => $listener, 'input' => STDIN];
            $write = [];
            $until = INF;
            foreach (self::$waiting as $id => [, $stream, $toSend, $end]) {
                $until = min($until, $end);
                if (is_resource($stream)) {
                    $toSend ? $write[$id] = $stream : $read[$id] = $stream;
                }
            }
            $none = null;
            $left = $until === INF ? null : max(0, (int) ceil(($until - microtime(true)) * 1e6));
            stream_select($read, $write, $none, $left === null ? null : intdiv($left, 1_000_000), $left === null ? null : $left % 1_000_000);
            foreach (self::$waiting as $id => [$fiber, , , $end]) {
                if (isset($read[$id]) || isset($write[$id]) || microtime(true) >= $end) {
                    unset(self::$waiting[$id]);
                    self::park($fiber, $fiber->resume());
                }
            }
            if (isset($read['listener']) && ($stream = @stream_socket_accept($listener, 0)) !== false) {
                $connection = new Connection($stream, ++$count);
                self::spawn(static function () use ($connection, $plan, $certificate, $hasty, $version): void {
                    self::serve($connection, $plan[min($connection->number, count($plan)) - 1], $certificate, $hasty, $version);
                    $connection->close();
                });
            }
            if (isset($read['input'])) {
                if (fgets(STDIN) === false) {
                    // The test is over.
                    exit(0);
                }
                self::spawn(static function (): void {
                    // What is on its way is reported first.
                    self::wait(null, false, 0.02);
                    self::report(0, 'sync');
                });
            }
        }
    }

    /** Runs the function in a fiber of its own. */
    public static function spawn(\Closure $run): void
    {
        $fiber = new \Fiber($run);
        self::park($fiber, $fiber->start());
    }

    /**
     * Lets other fibers run until the stream has something to read, or room for something to send, or
     * the time is over.
     *
     * @param resource|null $stream
     */
    public static function wait($stream, bool $toSend, float $seconds): void
    {
        \Fiber::suspend([$stream, $toSend, microtime(true) + $seconds]);
    }

    /** @param \Fiber<mixed, mixed, mixed, mixed> $fiber */
    private static function park(\Fiber $fiber, mixed $wish): void
    {
        if (!$fiber->isTerminated()) {
            /** @var array{resource|null, bool, float} $wish */
            self::$waiting[] = [$fiber, ...$wish];
        }
    }

    private static function report(int $connection, string $event, string $detail = '', string $body = ''): void
    {
        Process::report([$connection, $event, base64_encode($detail), base64_encode($body), microtime(true)]);
    }

    /** @param non-empty-list<string|list<string|Order>> $answers */
    private static function serve(Connection $connection, array $answers, ?string $certificate, bool $hasty, ?int $version): void
    {
        $number = $connection->number;
        if ($certificate !== null) {
            $protocols = $connection->secure($certificate, $version);
            self::report($number, $protocols === null ? 'refused' : 'secured', (string) $protocols);
            if ($protocols === null) {
                return;
            }
        }
        for ($count = 0; ($request = $connection->request(!$hasty)) !== null; $count++) {
            // The test reads the reports after its call, so a large body would fill the pipe and block.
            self::report($number, 'request', $request[0], strlen($request[1]) <= 1 << 14 ? $request[1] : '');
            $answer = $answers[min($count, count($answers) - 1)];
            foreach (is_string($answer) ? [$answer] : $answer as $step) {
                if (!self::take($connection, is_string($step) ? ['send', $step] : $step, $request[1])) {
                    return;
                }
            }
        }
        self::report($number, 'closed');
    }

    /**
     * Takes one step of an answer. Returns false when the connection is over.
     *
     * @param array{string, string|int|float, 2?: int} $step
     */
    private static function take(Connection $connection, array $step, string $body): bool
    {
        [$name, $value] = $step;
        switch ($name) {
            case 'send':
                $connection->send((string) $value);
                return true;
            case 'repeat':
            case 'trickle':
                $length = strlen((string) $value);
                for ($sent = $time = 0; $sent === $time * $length && $time < ($step[2] ?? 1); $time++) {
                    $sent += $connection->send((string) $value);
                    if ($name === 'trickle') {
                        self::wait(null, false, 0.01);
                    }
                }
                if ($name === 'trickle') {
                    self::report($connection->number, 'sent', (string) $sent);
                }
                return true;
            case 'pause':
                self::wait(null, false, (float) $value);
                return true;
            case 'echo':
                $connection->send(self::decision('"inputFacts":' . substr($body, strlen('{"facts":'), -1)));
                return true;
            case 'signal':
                posix_kill((int) $value, $step[2] ?? 0);
                return true;
            case 'tunnel':
                $connection->tunnel((string) $value);
                return false;
            case 'hang':
                $connection->drain();
                self::report($connection->number, 'closed');
                return false;
            default:
                return false;
        }
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\Server;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** The worker processes of a web server, which start every request with new objects. */
#[RequiresPhpExtension('apcu')]
#[RequiresPhpExtension('pcntl')]
final class WorkersTest extends TestCase
{
    public function testTheWorkersShareACircuitBreakerThroughAPCu(): void
    {
        $fails = [Server::json(503, '')];
        $lexq = new Server([$fails, $fails, $fails, $fails, $fails, [[Server::pause(0.5), Server::decision()]], [Server::decision()]]);
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $address = (string) stream_socket_get_name($listener, false);
        fclose($listener);
        $workers = new Process(self::class . '::serve', [$address], environment: ['PHP_CLI_SERVER_WORKERS' => '4', 'LEXQ_BASE_URL' => "http://$lexq->address"], quiet: true);
        for ($wait = 0; $wait < 500 && @fsockopen("tcp://$address") === false; $wait++) {
            usleep(10_000);
        }

        for ($call = 0; $call < 5; $call++) {
            self::assertSame('response', self::answer(self::ask($address))[0]);
        }
        self::assertSame('breaker_open', self::answer(self::ask($address))[0]);
        self::assertCount(5, $lexq->requests());

        // After the cool-down, one call tries LexQ, and the calls of other workers do not wait for it.
        usleep(350_000);
        $trial = self::ask($address);
        $lexq->await('request', 6);
        $others = [self::answer(self::ask($address)), self::answer(self::ask($address))];
        $trial = self::answer($trial);
        self::assertSame(['decision', 'breaker_open', 'breaker_open'], [$trial[0], $others[0][0], $others[1][0]]);
        self::assertNotSame($trial[1], $others[0][1]);
        self::assertCount(6, $lexq->requests());

        self::assertSame('decision', self::answer(self::ask($address))[0]);
        $workers->stop();
    }

    public static function serve(string $address): void
    {
        pcntl_exec(PHP_BINARY, ['-S', $address, __DIR__ . '/Support/worker.php']);
    }

    /**
     * Sends a request to the workers.
     *
     * @return resource
     */
    private static function ask(string $address)
    {
        $stream = stream_socket_client("tcp://$address");
        self::assertIsResource($stream);
        fwrite($stream, "GET / HTTP/1.0\r\n\r\n");
        return $stream;
    }

    /**
     * Returns how the call of a request ended, and the process that made it.
     *
     * @param resource $stream
     *
     * @return array{string, int}
     */
    private static function answer($stream): array
    {
        [, $body] = explode("\r\n\r\n", (string) stream_get_contents($stream), 2);
        /** @var array{string, int} $answer */
        $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        return $answer;
    }
}

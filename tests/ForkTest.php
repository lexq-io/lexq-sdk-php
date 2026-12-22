<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\Certificates;
use LexQ\Tests\Support\Event;
use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** A process that forks after its client made a call shares the connection with its child. */
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('openssl')]
final class ForkTest extends CallTestCase
{
    /** @param array<string, int> $connections the connection that each call takes */
    #[DataProvider('servers')]
    public function testAChildTakesAConnectionOfItsOwn(bool $isSecure, bool $dropsClient, array $connections): void
    {
        $server = new Server([[[Server::ECHO]]], $isSecure ? Certificates::server() : null);
        [, $port] = explode(':', $server->address);
        $process = new Process(
            self::class . '::fork',
            [($isSecure ? 'https' : 'http') . "://localhost:$port", isset($connections['child 1']), $dropsClient],
            ['curl.cainfo' => Certificates::authority()],
        );
        foreach (array_keys($connections) as $name) {
            self::assertSame($name, $process->next());
        }
        self::assertSame(array_values($connections), array_map(static fn(Event $request): int => $request->connection, $server->requests()));
    }

    /** @return iterable<string, array{bool, bool, array<string, int>}> */
    public static function servers(): iterable
    {
        $kept = ['parent 1' => 1, 'child 1' => 2, 'child 2' => 2, 'parent 2' => 1, 'parent 3' => 1];
        yield 'plain HTTP' => [false, false, $kept];
        yield 'plain HTTP, and the child drops its client' => [false, true, $kept];
        // A child that ends tells LexQ that the TLS session it shares ends, so the parent opens another.
        $ended = array_replace($kept, ['parent 3' => 3]);
        yield 'TLS' => [true, false, $ended];
        yield 'TLS, and the child drops its client' => [true, true, $ended];
        yield 'TLS, and the child drops its client before it makes a call' => [true, true, ['parent 1' => 1, 'parent 2' => 1, 'parent 3' => 2]];
    }

    /** Makes a call, two more in a child process if it is to, one while the child lives, and one after it ended. */
    public static function fork(string $baseUrl, bool $childCalls, bool $dropsClient): void
    {
        $client = new Client(self::API_KEY, $baseUrl, retries: false);
        $call = static function (Client $client, string $name): void {
            $result = self::call($client, ['name' => $name]);
            Process::report($result->decision->inputFacts['name'] ?? self::ended($result));
        };
        $call($client, 'parent 1');
        [$mine, $its] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: [null, null];
        assert(is_resource($mine) && is_resource($its));
        if (pcntl_fork() === 0) {
            if ($childCalls) {
                $call($client, 'child 1');
                $call($client, 'child 2');
            }
            if ($dropsClient) {
                unset($client);
            }
            fwrite($its, "done\n");
            fgets($its);
            exit(0);
        }
        fgets($mine);
        $call($client, 'parent 2');
        fwrite($mine, "end\n");
        pcntl_wait($status);
        // What the child sent as it ended has arrived by then.
        usleep(50_000);
        self::waitForTheCheck();
        $call($client, 'parent 3');
    }
}

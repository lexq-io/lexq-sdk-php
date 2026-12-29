<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Internal\Caller;
use LexQ\Internal\Contract;
use LexQ\Internal\CurlSender;
use LexQ\Internal\Handles;
use LexQ\Internal\MemoryStore;
use LexQ\Internal\NoAnswer;
use LexQ\Internal\Receiver;
use LexQ\LexqException;
use LexQ\Reason;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\Event;
use LexQ\Tests\Support\FakeClock;
use LexQ\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Calls over real connections.
 *
 * @phpstan-import-type Options from CallTestCase
 * @phpstan-import-type Order from Server
 */
final class ConnectionTest extends CallTestCase
{
    private const string CLOSED = 'Could not reach LexQ: the connection closed before the whole answer arrived';

    /** @param Options $options */
    private static function clientOf(Server $server, array $options = []): Client
    {
        return new Client(self::API_KEY, ...$options + ['baseUrl' => "http://$server->address"]);
    }

    /**
     * Returns which connection each request took.
     *
     * @return list<int>
     */
    private static function connectionsOf(Server $server): array
    {
        return array_map(static fn(Event $request): int => $request->connection, $server->requests());
    }

    /** Returns the handles that the client keeps. */
    private static function handlesOf(Client $client): Handles
    {
        $caller = self::property($client, 'caller');
        assert($caller instanceof Caller);
        $sender = self::property($caller, 'sender');
        assert($sender instanceof CurlSender);
        $handles = self::property($sender, 'handles');
        assert($handles instanceof Handles);
        return $handles;
    }

    public function testTheRequest(): void
    {
        $server = new Server([[Server::json(200, '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":1}}', "Set-Cookie: a=b\r\n")]]);
        $client = self::clientOf($server);
        for ($call = 0; $call < 2; $call++) {
            $client->execute('group-1', ['amount' => 1], static fn(LexqException $error) => throw $error, idempotencyKey: 'key-1');
        }
        foreach ($server->requests() as $request) {
            self::assertSame([
                'POST /api/v1/execution/groups/group-1 HTTP/1.1',
                "Host: $server->address",
                'User-Agent: lexq-sdk-php/' . Client::VERSION,
                'x-api-key: ' . self::API_KEY,
                'Content-Type: application/json',
                'Accept: application/json',
                'Idempotency-Key: key-1',
                'Content-Length: 22',
            ], explode("\r\n", $request->detail));
            self::assertSame('{"facts":{"amount":1}}', $request->body);
        }
        self::assertCount(2, $server->requests());
    }

    public function testThePathOfTheBaseURLGoesOutAsItIs(): void
    {
        $server = new Server([[Server::decision()]]);
        self::call(self::clientOf($server, ['baseUrl' => "http://$server->address/a/../b//c"]));
        self::assertStringStartsWith("POST /a/../b//c/api/v1/execution/groups/g HTTP/1.1\r\n", $server->requests()[0]->detail);
    }

    public function testALargeBodyDoesNotWaitForA100(): void
    {
        $server = new Server([[Server::decision()]]);
        self::assertSame('decision', self::ended(self::call(self::clientOf($server), ['pad' => str_repeat('x', 2 << 20)])));
        self::assertStringNotContainsStringIgnoringCase('expect:', $server->requests()[0]->detail);
    }

    public function testAConnectionThatWaitsHoldsNothingOfTheCallBefore(): void
    {
        $server = new Server([[["HTTP/1.1 400 Bad Request\r\nContent-Length: " . (4 << 20) . "\r\n\r\n", Server::repeat(str_repeat(' ', 1 << 16), 64)], Server::decision()]]);
        $client = self::clientOf($server);
        $before = memory_get_usage();
        self::call($client, ['pad' => str_repeat('x', 4 << 20)]);
        self::assertLessThan(1 << 20, memory_get_usage() - $before);
        self::call($client);
        self::assertSame([1, 1], self::connectionsOf($server));
    }

    public function testAnAttemptWithLessThanAMillisecondLeftEnds(): void
    {
        // libcurl takes a timeout of 0 for none. The server ends the attempt then, after a second.
        $server = new Server([[[Server::pause(1), Server::CLOSE]]]);
        $answer = (new CurlSender(self::API_KEY, new FakeClock()))->send("http://$server->address/", 'key-1', '{"facts":{}}', 500_000);
        self::assertEquals(new NoAnswer(), $answer);
    }

    public function testCallsOneAfterAnotherShareAConnection(): void
    {
        $server = new Server([[Server::decision(), Server::json(400, '{"result":"ERROR"}'), Server::json(302, '', "Location: /elsewhere\r\n"), Server::json(503, ''), Server::decision()]]);
        $client = self::clientOf($server);
        for ($call = 0; $call < 4; $call++) {
            self::call($client);
        }
        self::assertSame([1, 1, 1, 1, 1], self::connectionsOf($server));
    }

    #[DataProvider('redirects')]
    public function testARedirectIsNotFollowed(int $status): void
    {
        $server = new Server([[Server::json($status, '', "Location: /elsewhere\r\n"), Server::decision()]]);
        self::assertSame("response $status after 1 attempts", self::ended(self::call(self::clientOf($server))));
        self::assertCount(1, $server->requests());
    }

    /** @return iterable<string, array{int}> */
    public static function redirects(): iterable
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            yield (string) $status => [$status];
        }
    }

    public function testAConnectionLeftUnusedIsClosed(): void
    {
        $server = new Server([[Server::decision()]]);
        $clock = new FakeClock();
        $client = self::replaceNetwork(self::clientOf($server), new CurlSender(self::API_KEY, $clock), $clock, new MemoryStore($clock));
        self::call($client);
        $clock->sleep(30 * FakeClock::SECOND - 1);
        self::call($client);
        self::assertSame([1, 1], self::connectionsOf($server));
        $clock->sleep(30 * FakeClock::SECOND);
        self::call($client);
        self::assertSame([1, 1, 2], self::connectionsOf($server));
        $server->await('closed', 1);
    }

    public function testAConnectionOutlivesTheAttemptThatOpenedIt(): void
    {
        $server = new Server([[Server::decision()]]);
        $client = self::clientOf($server, ['attemptTimeoutMs' => 200]);
        self::call($client);
        usleep(400_000);
        self::assertSame('decision', self::ended(self::call($client)));
        self::assertSame([1, 1], self::connectionsOf($server));
    }

    public function testAFailedAttemptClosesItsConnection(): void
    {
        $server = new Server([[[Server::HANG]], [Server::decision(), [Server::HANG]], [Server::decision()]]);
        $client = self::clientOf($server, ['attemptTimeoutMs' => 200]);
        self::assertSame(['decision', 'decision'], [self::ended(self::call($client)), self::ended(self::call($client))]);
        // The first connection hung as a new one, and the second after an answer.
        self::assertSame([1, 2, 2, 3], self::connectionsOf($server));
        $server->await('closed', 1);
        $server->await('closed', 2);
    }

    public function testLibcurlSendsNoAttemptOfItsOwn(): void
    {
        // It would send a request again when a kept connection closes without an answer.
        $server = new Server([[Server::decision(), [Server::CLOSE]], [Server::decision()]]);
        $client = self::clientOf($server, ['retries' => false]);
        self::call($client);
        $result = self::call($client);
        self::assertSame('connection after 1 attempts', self::ended($result));
        self::assertSame(self::CLOSED, self::error($result)->getMessage());
        self::assertSame([1, 1], self::connectionsOf($server));
    }

    public function testALibcurlThatReadsTheBodyAgainEndsAlike(): void
    {
        // When a kept connection closes without an answer, versions such as 8.7.1 end with this error.
        $answer = (new Receiver())->result(CURLE_READ_ERROR, 0);
        self::assertEquals(new NoAnswer('the connection closed before the whole answer arrived'), $answer);
    }

    /** @param list<string|Order> $lastWords */
    #[DataProvider('brokenConnections')]
    public function testAfterAKeptConnectionFailsTheRetryTakesANewOne(array $lastWords): void
    {
        // As when a network device drops the connections it tracks: every kept one is broken.
        $broken = [Server::decision(), $lastWords];
        $server = new Server([$broken, $broken, [Server::decision()]]);
        $client = self::clientOf($server, ['attemptTimeoutMs' => 300]);
        self::call($client);
        $first = self::handlesOf($client)->take();
        self::call($client);
        self::handlesOf($client)->giveBack($first);
        self::assertSame([1, 2], self::connectionsOf($server));
        self::assertSame('decision', self::ended(self::call($client)));
        $connections = self::connectionsOf($server);
        $last = array_pop($connections);
        self::assertSame([1, 2, 1], $connections);
        // When a kept connection closes before an answer, some versions of libcurl, such as 8.5.0, open one
        // more and send nothing on it. The retry then takes the fourth.
        self::assertContains($last, [3, 4]);
    }

    /** @return iterable<string, array{list<string|Order>}> */
    public static function brokenConnections(): iterable
    {
        yield 'closed before an answer' => [[Server::CLOSE]];
        yield 'closed inside the headers' => [["HTTP/1.1 200 OK\r\nContent-Le", Server::CLOSE]];
        yield 'closed inside the body' => [["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n{", Server::CLOSE]];
        yield 'silent before an answer' => [[Server::HANG]];
        yield 'silent inside the body' => [["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n{", Server::HANG]];
    }

    public function testAfterANewConnectionFailsTheRetryTakesAnotherNewOne(): void
    {
        // The server closes the first connection behind its answer, so the third call opens another.
        // The second one waits meanwhile, and may be as broken.
        $server = new Server([[[Server::decision(), Server::CLOSE]], [Server::decision()], [[Server::HANG]], [Server::decision()]]);
        $client = self::clientOf($server, ['attemptTimeoutMs' => 300]);
        self::call($client);
        $first = self::handlesOf($client)->take();
        self::call($client);
        self::handlesOf($client)->giveBack($first);
        self::waitForTheCheck();
        self::assertSame('decision', self::ended(self::call($client)));
        self::assertSame([1, 2, 3, 4], self::connectionsOf($server));
    }

    /** @param list<string> $answer */
    #[DataProvider('answersWithMoreBehind')]
    public function testAnAnswerThatNobodyAskedForReachesNoCall(array $answer): void
    {
        $server = new Server([[$answer]]);
        $client = self::clientOf($server, ['retries' => false]);
        foreach ([1, 2, 3] as $count) {
            self::assertSame('trace-1', self::call($client)->decision?->traceId);
            // The server tells of its requests only once it has sent the whole answer.
            self::assertCount($count, $server->requests());
            self::waitForTheCheck();
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function answersWithMoreBehind(): iterable
    {
        $unasked = str_replace('trace-1', 'unasked', Server::decision());
        yield 'another answer in the same piece' => [[Server::decision() . $unasked]];
        yield 'another answer' => [[Server::decision(), $unasked]];
        yield 'a part of another answer' => [[Server::decision(), substr($unasked, 0, 9)]];
    }

    public function testAnAnswerBeforeTheWholeRequestCounts(): void
    {
        // The request is larger than the buffers between the client and a server that reads no body.
        $server = new Server([[[Server::json(413, '{"result":"ERROR","errorCode":"C-011","message":"Request body too large."}'), Server::pause(5)]]], hasty: true);
        $result = self::call(self::clientOf($server), ['pad' => str_repeat('x', 1 << 24)], deadlineMs: 3000);
        self::assertSame('response 413 C-011 after 1 attempts', self::ended($result));
    }

    public function testConnectionsThatWaitedTooLongCloseAtTheNextCall(): void
    {
        $clock = new FakeClock();
        $handles = new Handles($clock);
        [$first, $second, $last] = [$handles->take(), $handles->take(), $handles->take()];
        $old = [\WeakReference::create($first), \WeakReference::create($second)];
        $handles->giveBack($first);
        $handles->giveBack($second);
        unset($first, $second);
        $clock->sleep(20 * FakeClock::SECOND);
        $handles->giveBack($last);
        $clock->sleep(10 * FakeClock::SECOND - 1);
        self::assertSame($last, $handles->take());
        self::assertNotNull($old[0]->get());
        $handles->giveBack($last);
        $clock->sleep(1);
        self::assertSame($last, $handles->take());
        self::assertSame([null, null], [$old[0]->get(), $old[1]->get()]);
    }

    public function testTheClientKeepsAtMost64UnusedConnections(): void
    {
        $handles = new Handles(new FakeClock());
        $taken = [];
        for ($number = 0; $number < 70; $number++) {
            $taken[] = $handles->take();
        }
        foreach ($taken as $handle) {
            $handles->giveBack($handle);
        }
        $again = [];
        for ($number = 0; $number < 70; $number++) {
            $again[] = $handles->take();
        }
        // The ones that waited longest went first, and the one that came last is taken first.
        self::assertSame(array_reverse(array_slice($taken, 6)), array_slice($again, 0, 64));
        foreach (array_slice($again, 64) as $handle) {
            self::assertNotContains($handle, $taken);
        }
    }

    public function testInterimAnswersAreSkipped(): void
    {
        $server = new Server([[[
            Server::repeat("HTTP/1.1 100 Continue\r\n\r\n", 5000),
            "HTTP/1.1 102 Processing\r\nRetry-After: 9\r\n\r\nHTTP/1.1 199 Later\r\nContent-Length: 5\r\n\r\n",
            Server::repeat("HTTP/1.1 103 Early Hints\r\nLink: </" . str_repeat('a', 80_000) . ">\r\n\r\n", 2),
            Server::decision(),
        ]]]);
        $client = self::clientOf($server);
        self::assertSame(['decision', 'decision'], [self::ended(self::call($client)), self::ended(self::call($client))]);
        self::assertSame([1, 1], self::connectionsOf($server));
    }

    public function testARetryAfterOfAnInterimAnswerDoesNotCount(): void
    {
        $server = new Server([[["HTTP/1.1 103 Early Hints\r\nRetry-After: 0\r\n\r\n", Server::json(429, '')]]]);
        // Without a Retry-After of its own, the 429 asks for a wait past this deadline.
        self::assertSame('response 429 after 1 attempts', self::ended(self::call(self::clientOf($server), deadlineMs: 900)));
    }

    /** @param list<string|Order> $answer */
    #[DataProvider('answersInOtherForms')]
    public function testAnswersInOtherForms(array $answer): void
    {
        $server = new Server([[$answer]]);
        self::assertSame('decision', self::ended(self::call(self::clientOf($server), retries: false)));
    }

    /** @return iterable<string, array{list<string|Order>}> */
    public static function answersInOtherForms(): iterable
    {
        $body = '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":1}}';
        $length = strlen($body);
        $chunks = sprintf("%x;a=b\r\n%s\r\n%x\r\n%s\r\n0\r\nretry-after: 5\r\n\r\n", 10, substr($body, 0, 10), $length - 10, substr($body, 10));
        yield 'in chunks' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n$chunks"]];
        yield 'in chunks, with a length that says something else' => [["HTTP/1.1 200 OK\r\nContent-Length: 99999999\r\nTransfer-Encoding: chunked\r\n\r\n$chunks"]];
        yield 'until the connection closes' => [["HTTP/1.1 200 OK\r\n\r\n$body", Server::CLOSE]];
        yield 'of HTTP/1.0' => [["HTTP/1.0 200 OK\r\n\r\n$body", Server::CLOSE]];
        yield 'with line feeds alone' => [["HTTP/1.1 200 OK\nContent-Length: $length\n\n$body"]];
        yield 'without a reason phrase' => [["HTTP/1.1 200\r\nContent-Length: $length\r\n\r\n$body"]];
        yield 'with the same length twice' => [["HTTP/1.1 200 OK\r\nContent-Length: $length\r\nContent-Length: $length\r\n\r\n$body"]];
        yield 'five bytes at a time' => [array_merge(...array_map(static fn(string $part): array => [$part, Server::pause(0.001)], str_split("HTTP/1.1 200 OK\r\nContent-Length: $length\r\n\r\n$body", 5)))];
        yield 'that say they are gzip, which the client did not ask for' => [["HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: $length\r\n\r\n$body"]];
    }

    /** @param list<string|Order> $answer */
    #[DataProvider('answersThatAreNotWhole')]
    public function testAnswersThatAreNotWhole(array $answer, string $message): void
    {
        $server = new Server([[$answer]]);
        $began = hrtime(true);
        $error = self::error(self::call(self::clientOf($server), retries: false));
        self::assertSame([Reason::Connection, null, "Could not reach LexQ: $message"], [$error->reason, $error->status, $error->getMessage()]);
        self::assertLessThan(5 * FakeClock::SECOND, hrtime(true) - $began);
    }

    /** @return iterable<string, array{list<string|Order>, string}> */
    public static function answersThatAreNotWhole(): iterable
    {
        $closed = 'the connection closed before the whole answer arrived';
        // From 8.17.0 on, libcurl refuses such an answer itself.
        $lengths = (curl_version()['version_number'] ?? 0) < 0x081100 ? 'the answer has two different lengths' : 'Weird server reply';
        foreach ([
            'a protocol that the client did not ask for' => ["HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n", '101 Switching Protocols'],
            'no answer' => ['', $closed],
            'half a status line' => ['HTTP/1.1 2', $closed],
            'half the headers' => ["HTTP/1.1 200 OK\r\nContent-Length: 1", $closed],
            'no blank line after the headers' => ["HTTP/1.1 200 OK\r\nContent-Length: 1\r\n", $closed],
            'nothing after an interim answer' => ["HTTP/1.1 100 Continue\r\n\r\n", $closed],
            'half the body' => ["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n{", $closed],
            'half a chunk' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\n{", $closed],
            'no last chunk' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n2\r\n{}\r\n", $closed],
            'two lengths' => ["HTTP/1.1 200 OK\r\nContent-Length: 2\r\nContent-Length: 3\r\n\r\n{} ", $lengths],
        ] as $name => [$bytes, $message]) {
            yield $name => [[$bytes, Server::CLOSE], $message];
        }
        yield 'a protocol that the client did not ask for, on a connection that stays open' => [["HTTP/1.1 101 Switching Protocols\r\n\r\n", Server::HANG], '101 Switching Protocols'];
        yield 'something other than HTTP, on a connection that stays open' => [["SSH-2.0-OpenSSH_10.2\r\n", Server::HANG], 'Unsupported protocol'];
        yield 'two lengths, on a connection that stays open' => [["HTTP/1.1 200 OK\r\nContent-Length: 2\r\nContent-Length: 300\r\n\r\n{}", Server::HANG], $lengths];
    }

    #[DataProvider('answersThatAreNotHttp')]
    public function testAnErrorDoesNotQuoteAnAnswerThatIsNotHttp(string $bytes): void
    {
        $server = new Server([[[$bytes, Server::CLOSE]]]);
        $error = self::error(self::call(self::clientOf($server), retries: false));
        // An old libcurl takes some of these for an answer with an empty body.
        self::assertMatchesRegularExpression('/^(?:Could not reach LexQ: [ -~]+|LexQ answered 200 with a body that is not JSON)$/D', $error->getMessage());
        self::assertStringNotContainsStringIgnoringCase('secret', $error->getMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function answersThatAreNotHttp(): iterable
    {
        yield 'something other than HTTP' => ["secret\r\n\r\n"];
        yield 'another version of HTTP' => ["HTTP/9.9 200 SECRET\r\n\r\n"];
        yield 'a chunk size that is no number' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nsecret\r\n"];
        yield 'a length that is no number' => ["HTTP/1.1 200 OK\r\nContent-Length: secret\r\n\r\n"];
        yield 'a header without a colon' => ["HTTP/1.1 200 OK\r\nsecret\r\n\r\n"];
    }

    #[DataProvider('sizes')]
    public function testTheSizeLimit(int $size, bool $hasLength, string $ended): void
    {
        // A decision, and white space after it up to the size.
        $decision = '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":1}}';
        $left = $size - strlen($decision);
        $head = "HTTP/1.1 200 OK\r\n" . ($hasLength ? "Content-Length: $size\r\n" : '') . "\r\n";
        $server = new Server([[[$head . $decision, Server::repeat(str_repeat(' ', 1 << 15), $left >> 15), str_repeat(' ', $left % (1 << 15)), Server::CLOSE]]]);
        self::assertSame($ended, self::ended(self::call(self::clientOf($server))));
    }

    /** @return iterable<string, array{int, bool, string}> */
    public static function sizes(): iterable
    {
        yield '16 MiB' => [16_777_216, true, 'decision'];
        yield '16 MiB, without a length' => [16_777_216, false, 'decision'];
        yield 'one byte more' => [16_777_217, true, 'response 200 after 1 attempts'];
        yield 'one byte more, without a length' => [16_777_217, false, 'response 200 after 1 attempts'];
    }

    public function testABodyPastTheSizeLimitWithoutALengthIsReadNoFurther(): void
    {
        // The client reads everything up to the limit in the pause. From then on, what the connection
        // takes is what the client reads, and one part that arrives after it closed the connection.
        $server = new Server([[["HTTP/1.1 200 OK\r\n\r\n", Server::repeat(str_repeat(' ', 1 << 16), Contract::MAX_RESPONSE_BYTES >> 16), Server::pause(0.5), Server::trickle(str_repeat(' ', 4096), 200)]]]);
        $error = self::error(self::call(self::clientOf($server)));
        self::assertSame('LexQ answered 200 with a body larger than 16777216 bytes', $error->getMessage());
        self::assertLessThanOrEqual(32 << 10, (int) $server->await('sent', 1)->detail);
        self::assertCount(1, $server->requests());
    }

    public function testABodyDeclaredPastTheSizeLimitIsNotRead(): void
    {
        // The body never comes, so a client that waited for it would run out of time.
        $server = new Server([[["HTTP/1.1 200 OK\r\nContent-Length: 16777217\r\n\r\n", Server::HANG]]]);
        $client = self::clientOf($server);
        $error = self::error(self::call($client));
        self::assertSame('LexQ answered 200 with a body larger than 16777216 bytes', $error->getMessage());
        $server->await('closed', 1);
        self::call($client);
        self::assertSame([1, 2], self::connectionsOf($server));
    }

    public function testAnAttemptEndsOnTimeWhenItsAnswerKeepsComing(): void
    {
        $server = new Server([[["HTTP/1.1 200 OK\r\nContent-Length: 1000\r\n\r\n", ...array_merge(...array_fill(0, 100, [' ', Server::pause(0.02)]))]]]);
        $began = hrtime(true);
        $result = self::call(self::clientOf($server), deadlineMs: 300);
        self::assertSame('deadline after 1 attempts', self::ended($result));
        self::assertEqualsWithDelta(300, (hrtime(true) - $began) / FakeClock::MILLISECOND, 100);
        $server->await('closed', 1);
    }

    /** @param Options $options */
    #[DataProvider('silentHosts')]
    public function testAConnectionThatDoesNotOpenInTime(array $options, string $ended, string $message): void
    {
        // Linux drops the packets of further connections once this many wait to be accepted.
        $listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['socket' => ['backlog' => 0]]));
        self::assertIsResource($listener);
        $address = stream_socket_get_name($listener, false);
        $waiting = [];
        for ($number = 0; $number < 3; $number++) {
            $waiting[] = stream_socket_client("tcp://$address", flags: STREAM_CLIENT_ASYNC_CONNECT);
        }
        $began = hrtime(true);
        $result = self::call(new Client(self::API_KEY, ...$options + ['baseUrl' => "http://$address"]));
        self::assertSame($ended, self::ended($result));
        self::assertSame($message, self::error($result)->getMessage());
        self::assertEqualsWithDelta(300, (hrtime(true) - $began) / FakeClock::MILLISECOND, 100);
        self::assertCount(3, $waiting);
    }

    /** @return iterable<string, array{Options, string, string}> */
    public static function silentHosts(): iterable
    {
        yield 'with the whole deadline for the attempt' => [['deadlineMs' => 300, 'retries' => false], 'deadline after 1 attempts', 'LexQ did not answer within the 300 ms deadline'];
        yield 'with a shorter timeout for the attempt' => [['attemptTimeoutMs' => 110], 'timeout after 2 attempts', 'LexQ did not answer within the 110 ms attempt timeout'];
    }

    public function testAConnectionThatCannotOpen(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $baseUrl = 'http://' . stream_socket_get_name($listener, false);
        fclose($listener);
        $result = self::call(new Client(self::API_KEY, $baseUrl));
        self::assertSame('connection after 2 attempts', self::ended($result));
        self::assertSame('Could not reach LexQ: ' . curl_strerror(CURLE_COULDNT_CONNECT), self::error($result)->getMessage());
        // RFC 6761 keeps the .invalid domain from ever naming a host.
        $error = self::error(self::call(new Client(self::API_KEY, 'https://lexq.invalid', retries: false, breaker: false)));
        self::assertSame('Could not reach LexQ: ' . curl_strerror(CURLE_COULDNT_RESOLVE_HOST), $error->getMessage());
    }

    public function testIPv6(): void
    {
        $listener = @stream_socket_server('tcp://[::1]:0');
        if ($listener === false) {
            self::markTestSkipped('This machine has no IPv6');
        }
        fclose($listener);
        $server = new Server([[Server::decision()]], host: '[::1]');
        self::assertSame('decision', self::ended(self::call(self::clientOf($server))));
    }

    public function testAProxyOfTheEnvironmentGetsNoCallToThisMachine(): void
    {
        $server = new Server([[Server::decision()]]);
        foreach (['http_proxy', 'all_proxy', 'ALL_PROXY'] as $name) {
            putenv("$name=http://127.0.0.1:1");
        }
        try {
            self::assertSame('decision', self::ended(self::call(self::clientOf($server))));
        } finally {
            foreach (['http_proxy', 'all_proxy', 'ALL_PROXY'] as $name) {
                putenv($name);
            }
        }
    }

    public function testACallInTheFallbackOfAnother(): void
    {
        $server = new Server([[Server::json(400, ''), Server::decision()]]);
        $client = self::clientOf($server);
        $result = $client->execute('g', [], static fn(LexqException $error) => self::call($client));
        self::assertSame('decision', $result->value?->decision === null ? 'none' : 'decision');
        self::assertSame([1, 1], self::connectionsOf($server));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testACallInsideAnotherTakesAConnectionOfItsOwn(): void
    {
        // The signal handler runs while libcurl reads the headers of the outer call's answer.
        $server = new Server([[Server::decision(), [Server::signal((int) getmypid(), SIGUSR1), Server::pause(0.05), Server::ECHO]], [[Server::ECHO]]]);
        $client = self::clientOf($server);
        self::call($client);
        $inner = null;
        $wasAsync = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use ($client, &$inner): void {
            $inner = self::call($client, ['call' => 'inner']);
        });
        try {
            $outer = self::call($client, ['call' => 'outer']);
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($wasAsync);
        }
        self::assertSame(['call' => 'outer'], $outer->decision?->inputFacts);
        self::assertSame(['call' => 'inner'], $inner?->decision?->inputFacts);
        self::assertSame([1, 1, 2], self::connectionsOf($server));
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Internal\Caller;
use LexQ\Reason;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\FakeLexQ;
use LexQ\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;

/** @phpstan-import-type Options from CallTestCase */
final class ClientTest extends CallTestCase
{
    /** @param array<array-key, mixed>|\stdClass|null $contexts */
    #[DataProvider('contexts')]
    public function testTheContextsGoOutWhenTheCallHasThem(array|\stdClass|null $contexts, string $body): void
    {
        self::call($this->connect([FakeLexQ::decides()]), ['trafficKey' => 'in the facts'], $contexts);
        self::assertSame('{"facts":{"trafficKey":"in the facts"}' . $body . '}', $this->lexq->requests[0]->body);
    }

    /** @return iterable<string, array{array<array-key, mixed>|\stdClass|null, string}> */
    public static function contexts(): iterable
    {
        yield 'none' => [null, ''];
        yield 'an empty array' => [[], ',"contexts":{}'];
        yield 'an empty object' => [new \stdClass(), ',"contexts":{}'];
        yield 'an array' => [['trafficKey' => 'k', 'later' => null], ',"contexts":{"trafficKey":"k","later":null}'];
        yield 'an object' => [(object) ['trafficKey' => 'k'], ',"contexts":{"trafficKey":"k"}'];
    }

    #[DataProvider('paths')]
    public function testThePath(string $baseUrl, string $groupId, string $url): void
    {
        $client = $this->connect([FakeLexQ::decides()], ['baseUrl' => $baseUrl]);
        $client->execute($groupId, [], static fn(): null => null);
        self::assertSame($url, $this->lexq->requests[0]->url);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function paths(): iterable
    {
        foreach ([
            ['http://localhost', 'a b/c?d#e%f+g~€;h,i', 'http://localhost/api/v1/execution/groups/a%20b%2Fc%3Fd%23e%25f%2Bg~%E2%82%AC%3Bh%2Ci'],
            ['http://localhost', '...', 'http://localhost/api/v1/execution/groups/...'],
            ['http://localhost', '%2F', 'http://localhost/api/v1/execution/groups/%252F'],
            ['http://localhost/', 'g', 'http://localhost/api/v1/execution/groups/g'],
            ['http://localhost/a%2Fb/c//', 'g', 'http://localhost/a%2Fb/c/api/v1/execution/groups/g'],
            ['http://localhost:', 'g', 'http://localhost/api/v1/execution/groups/g'],
            ['HTTPS://API.Example.com:08443/Prefix', 'G', 'https://api.example.com:8443/Prefix/api/v1/execution/groups/G'],
        ] as $row) {
            yield "$row[1] under $row[0]" => $row;
        }
    }

    #[DataProvider('idempotencyKeys')]
    public function testIdempotencyKeys(string $key, string $refusal): void
    {
        $client = $this->connect([FakeLexQ::decides()]);
        $result = self::call($client, idempotencyKey: $key);
        if ($refusal === '') {
            self::assertSame('decision', self::ended($result));
            self::assertSame($key, $this->lexq->requests[0]->idempotencyKey);
            return;
        }
        $error = self::error($result);
        self::assertSame(Reason::InvalidInput, $error->reason);
        self::assertSame($refusal, $error->getMessage());
        self::assertSame($refusal, $error->getPrevious()?->getMessage());
        self::assertNull($error->idempotencyKey);
        self::assertSame([], $error->attempts);
        self::assertSame([], $this->lexq->requests);
    }

    /** @return iterable<string, array{string, string}> */
    public static function idempotencyKeys(): iterable
    {
        $printable = 'idempotencyKey must be printable ASCII with no space at either end, so a header carries it unchanged. Hash an ID that is not ASCII first';
        yield 'printable ASCII' => ['a b~!', ''];
        yield 'one character' => ['k', ''];
        yield 'more characters than LexQ takes' => [str_repeat('k', 300), ''];
        yield 'empty' => ['', 'idempotencyKey is empty'];
        yield 'a space at the start' => [' a', $printable];
        yield 'a space at the end' => ['a ', $printable];
        yield 'a line break inside' => ["a\nb", $printable];
        yield 'a line break at the end' => ["a\n", $printable];
        yield 'not ASCII' => ["\u{e9}", $printable];
        yield 'a control character' => ["a\x7f", $printable];
    }

    public function testARefusedValueNamesItsKeyPathAndNotItself(): void
    {
        $client = $this->connect([FakeLexQ::decides()]);
        $error = self::error(self::call($client, ['items' => ['secret', new \ArrayObject(['secret'])]], idempotencyKey: 'key-1'));
        self::assertSame(Reason::InvalidInput, $error->reason);
        self::assertSame('facts.items[1] has type ArrayObject, which the client does not send', $error->getMessage());
        self::assertSame($error->getMessage(), $error->getPrevious()?->getMessage());
        self::assertSame('key-1', $error->idempotencyKey);
        self::assertSame([], $this->lexq->requests);
    }

    #[DataProvider('baseUrls')]
    public function testBaseUrls(string $baseUrl, string $problem): void
    {
        if ($problem !== '') {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/^' . preg_quote("baseUrl $problem", '/') . '$/D');
        }
        new Client(self::API_KEY, $baseUrl);
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string}> */
    public static function baseUrls(): iterable
    {
        $absolute = 'must be an absolute URL, such as https://api.lexq.io';
        $https = 'must use https. Plain http is accepted only for localhost, 127.0.0.1, and [::1]';
        $query = 'must not have a query or a fragment';
        $port = 'must have a port from 1 to 65535';
        foreach ([
            'https://api.lexq.io' => '',
            'HTTPS://API.LEXQ.IO:8443/prefix' => '',
            'http://localhost' => '',
            'http://LOCALHOST:8080' => '',
            'http://127.0.0.1:1' => '',
            'http://[::1]:8080/' => '',
            'https://api.lexq.io:65535' => '',
            'http://api.lexq.io' => $https,
            'http://127.0.0.2' => $https,
            'http://localhost.example.com' => $https,
            'http://localhost.' => $https,
            'http://[::ffff:127.0.0.1]' => $https,
            'ftp://api.lexq.io' => $https,
            'api.lexq.io' => $absolute,
            '//api.lexq.io' => $absolute,
            'https:api.lexq.io' => $absolute,
            'https://' => $absolute,
            'https:///a' => $absolute,
            'https://:443' => $absolute,
            '' => $absolute,
            ' https://api.lexq.io' => $absolute,
            "https://api.lexq.io\n" => $absolute,
            'https://api.lexq.io/a b' => $absolute,
            "https://api.lexq.io/\u{20ac}" => $absolute,
            'https://[::1' => $absolute,
            'https://api.lexq.io:port' => $absolute,
            'https://api.lexq.io\@example.com' => 'must not carry credentials. Pass the API key to LexQ\Client',
            'https://api.lexq.io\.example.com' => $absolute,
            'https://api.lexq.io:0' => $port,
            'https://api.lexq.io:65536' => $port,
            'https://api.lexq.io:99999999999999999999' => $port,
            'https://api.lexq.io/?q=1' => $query,
            'https://api.lexq.io?' => $query,
            'https://api.lexq.io/#top' => $query,
            'https://user:secret@api.lexq.io' => 'must not carry credentials. Pass the API key to LexQ\Client',
        ] as $baseUrl => $problem) {
            yield "\"$baseUrl\"" => [$baseUrl, $problem];
        }
    }

    /** @param Options $options */
    #[DataProvider('optionsOutOfRange')]
    public function testOptionsOutOfRange(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/D');
        new Client(self::API_KEY, ...$options);
    }

    /** @return iterable<string, array{Options, string}> */
    public static function optionsOutOfRange(): iterable
    {
        foreach ([0, -1, 86_400_001] as $value) {
            yield "deadlineMs $value" => [['deadlineMs' => $value], 'deadlineMs must be from 1 to 86400000 milliseconds'];
            yield "attemptTimeoutMs $value" => [['attemptTimeoutMs' => $value], 'attemptTimeoutMs must be from 1 to 86400000 milliseconds'];
            yield "breakerCooldownMs $value" => [['breakerCooldownMs' => $value], 'breakerCooldownMs must be from 1 to 86400000 milliseconds'];
        }
        yield 'breakerThreshold 0' => [['breakerThreshold' => 0], 'breakerThreshold must be at least 1'];
    }

    public function testTheLongestTimes(): void
    {
        new Client(self::API_KEY, deadlineMs: 86_400_000, attemptTimeoutMs: 86_400_000, breakerThreshold: 1, breakerCooldownMs: 86_400_000);
        new Client(self::API_KEY, deadlineMs: 1, attemptTimeoutMs: 1, breakerCooldownMs: 1);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('badApiKeys')]
    public function testBadApiKeys(#[\SensitiveParameter] string $apiKey): void
    {
        try {
            new Client($apiKey);
            self::fail('the client started');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('apiKey must be a LexQ API key: printable ASCII with no spaces', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badApiKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'a space inside' => ['a secret'];
        yield 'a space at the start' => [' key'];
        yield 'a line break at the end' => ["key\n"];
        yield 'not ASCII' => ["k\u{20ac}y"];
        yield 'a null byte' => ["key\0"];
        yield 'a control character' => ["key\x7f"];
    }

    public function testWithoutABaseUrlCallsGoToLexQ(): void
    {
        $caller = self::property(new Client(self::API_KEY), 'caller');
        self::assertInstanceOf(Caller::class, $caller);
        self::assertSame('https://api.lexq.io', self::property($caller, 'baseUrl'));
    }

    #[DataProvider('platforms')]
    public function testTheClientDoesNotStartInAMobileApp(string $platform, bool $starts): void
    {
        putenv("NATIVEPHP_PLATFORM=$platform");
        try {
            new Client(self::API_KEY);
            self::assertTrue($starts, 'the client started');
        } catch (\RuntimeException $exception) {
            self::assertFalse($starts, 'the client did not start');
            self::assertSame('LexQ\Client runs on a server only: in a mobile app, the API key would reach every user of the app', $exception->getMessage());
        } finally {
            putenv('NATIVEPHP_PLATFORM');
        }
    }

    public function testAServerCanTurnOffTheFunctionsThatTellWhereTheClientRuns(): void
    {
        $process = new Process(self::class . '::callWhereTheyAreOff', settings: ['disable_functions' => 'php_uname,getenv,getmypid']);
        self::assertSame('connection after 1 attempts', $process->next());
    }

    public static function callWhereTheyAreOff(): void
    {
        assert(!function_exists('php_uname') && !function_exists('getenv') && !function_exists('getmypid'));
        Process::report(self::ended(self::call(new Client(self::API_KEY, 'http://127.0.0.1:1', retries: false))));
    }

    public function testTheClientDoesNotStartInAWebPage(): void
    {
        self::assertSame('LexQ\Client runs on a server only: in a web page, the API key would reach every user of the page', (new Process(self::class . '::startInAWebPage', []))->next());
    }

    /** Starts a client where php_uname() says what it says in PHP compiled with Emscripten. */
    public static function startInAWebPage(): void
    {
        require __DIR__ . '/Support/web-page.php';
        try {
            new Client(self::API_KEY);
            Process::report('the client started');
        } catch (\RuntimeException $exception) {
            Process::report($exception->getMessage());
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function platforms(): iterable
    {
        yield 'iOS' => ['ios', false];
        yield 'Android' => ['android', false];
        yield 'another value' => ['', true];
    }

    public function testACallWritesNothing(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'lexq');
        self::assertIsString($log);
        $before = ['error_log' => ini_set('error_log', $log), 'log_errors' => ini_set('log_errors', '1')];
        $raised = [];
        set_error_handler(static function (int $level, string $message) use (&$raised): bool {
            $raised[] = $message;
            return true;
        });
        ob_start();
        try {
            foreach ([
                [[FakeLexQ::decides()], []],
                [[FakeLexQ::fails(400, 'P-015')], []],
                [[FakeLexQ::fails(503)], []],
                [[FakeLexQ::raw(302, '')], []],
                [[FakeLexQ::raw(200, "\xff")], []],
                [[FakeLexQ::hangs()], []],
                [[FakeLexQ::hangs()], ['attemptTimeoutMs' => 100]],
                [[FakeLexQ::drops()], []],
            ] as [$answers, $options]) {
                $client = $this->connect($answers, $options + ['breakerThreshold' => 1]);
                foreach ([['a' => 1], ['a' => NAN], ['a' => "\xff"], ['a' => 1]] as $facts) {
                    self::call($client, $facts);
                }
            }
        } finally {
            $written = ob_get_clean();
            restore_error_handler();
            foreach ($before as $name => $value) {
                ini_set($name, (string) $value);
            }
        }
        self::assertSame(['', [], ''], [$written, $raised, file_get_contents($log)]);
        unlink($log);
    }
}

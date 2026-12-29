<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Reason;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\Certificates;
use LexQ\Tests\Support\Event;
use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Calls over TLS and through proxies.
 *
 * @phpstan-import-type Options from CallTestCase
 * @phpstan-import-type Order from Server
 */
#[RequiresPhpExtension('openssl')]
final class HttpsTest extends CallTestCase
{
    /**
     * Makes calls in a process whose libcurl trusts the authority of the tests, which only a setting
     * from before the start of PHP can say. Returns how each call ended.
     *
     * @param Options $options
     * @param array<string, string> $environment
     *
     * @return list<string>
     */
    private static function callsTrusting(array $options, int $count = 1, float $pause = 0, array $environment = []): array
    {
        $process = new Process(self::class . '::makeCalls', [$options, $count, $pause], ['curl.cainfo' => Certificates::authority()], $environment);
        $ended = $process->next();
        assert(is_array($ended));
        /** @var list<string> $ended */
        return $ended;
    }

    /** @param Options $options */
    public static function makeCalls(array $options, int $count, float $pause): void
    {
        $client = new Client(self::API_KEY, ...$options);
        $ended = [];
        for ($call = 0; $call < $count; $call++) {
            usleep((int) ($call === 0 ? 0 : $pause * 1e6));
            $result = self::call($client);
            $ended[] = $result->error === null ? 'decision' : self::ended($result) . ': ' . $result->error->getMessage();
        }
        Process::report($ended);
    }

    public function testATrustedCertificateForTheHost(): void
    {
        $server = new Server([[Server::decision()]], Certificates::server());
        [, $port] = explode(':', $server->address);
        // The connection outlives the timeout of the attempt that opened it.
        $options = ['baseUrl' => "https://localhost:$port", 'attemptTimeoutMs' => 500];
        self::assertSame(['decision', 'decision'], self::callsTrusting($options, 2, 0.7));
        self::assertCount(2, $server->requests());
        self::assertSame(['TLSv1.3 http/1.1'], array_map(static fn(Event $event): string => $event->detail, $server->events('secured')));
    }

    /** @param list<string> $ended */
    #[DataProvider('versionsOfTLS')]
    public function testTheOldestVersionOfTLS(int $version, array $ended): void
    {
        $server = new Server([[Server::decision()]], Certificates::server(), version: $version);
        [, $port] = explode(':', $server->address);
        // With its usual settings, OpenSSL would refuse TLS 1.1 by itself.
        $environment = ['OPENSSL_CONF' => Certificates::lenientSettings()];
        self::assertSame($ended, self::callsTrusting(['baseUrl' => "https://localhost:$port", 'retries' => false], environment: $environment));
        self::assertCount(count($ended), [...$server->events('secured'), ...$server->events('refused')]);
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function versionsOfTLS(): iterable
    {
        yield 'TLS 1.2' => [STREAM_CRYPTO_PROTO_TLSv1_2, ['decision']];
        yield 'TLS 1.1' => [STREAM_CRYPTO_PROTO_TLSv1_1, ['connection after 1 attempts: Could not reach LexQ: SSL connect error']];
    }

    public function testACertificateForAnotherHost(): void
    {
        $server = new Server([[Server::decision()]], Certificates::server());
        $ended = self::callsTrusting(['baseUrl' => "https://$server->address", 'retries' => false]);
        self::assertSame(['connection after 1 attempts: Could not reach LexQ: SSL peer certificate or SSH remote key was not OK'], $ended);
        self::assertSame([], $server->requests());
    }

    public function testACertificateThatNobodyVouchesFor(): void
    {
        $server = new Server([[Server::decision()]], Certificates::server());
        [, $port] = explode(':', $server->address);
        $result = self::call(new Client(self::API_KEY, "https://localhost:$port", retries: false));
        self::assertSame('Could not reach LexQ: ' . curl_strerror(CURLE_SSL_CACERT), self::error($result)->getMessage());
        self::assertSame([], $server->requests());
    }

    /** @param list<string|Order> $answer */
    #[DataProvider('silentHandshakes')]
    public function testAConnectionThatIsNotReadyInTimeIsClosed(bool $isProxy, array $answer): void
    {
        $server = new Server([[$answer]]);
        if ($isProxy) {
            putenv("https_proxy=http://$server->address");
        }
        try {
            $began = hrtime(true);
            $result = self::call(new Client(self::API_KEY, $isProxy ? 'https://lexq.invalid' : "https://$server->address", breaker: false), deadlineMs: 300);
            $took = (hrtime(true) - $began) / 1e6;
        } finally {
            putenv('https_proxy');
        }
        self::assertSame('deadline after 1 attempts', self::ended($result));
        self::assertEqualsWithDelta(300, $took, 100);
        $server->await('closed', 1);
    }

    /** @return iterable<string, array{bool, list<string|Order>}> */
    public static function silentHandshakes(): iterable
    {
        yield 'a TLS handshake that gets no answer' => [false, [Server::HANG]];
        yield 'a proxy that does not answer' => [true, [Server::HANG]];
        yield 'a TLS handshake through a proxy that gets no answer' => [true, ["HTTP/1.1 200 OK\r\n\r\n", Server::HANG]];
    }

    #[DataProvider('proxyVariables')]
    public function testAProxyOfTheEnvironmentSeesNoAPIKey(string $variable): void
    {
        $lexq = new Server([[Server::json(400, ''), Server::decision()]], Certificates::server());
        [, $port] = explode(':', $lexq->address);
        $proxy = new Server([[["HTTP/1.1 200 OK\r\nRetry-After: 9\r\n\r\n", Server::tunnel($lexq->address)]]]);
        $options = ['baseUrl' => "https://localhost:$port", 'attemptTimeoutMs' => 500];
        // The status is the one of LexQ, not the one of the proxy.
        $ended = ['response 400 after 1 attempts: LexQ answered 400 with a body that is not JSON', 'decision'];
        self::assertSame($ended, self::callsTrusting($options, 2, 0.7, [$variable => "http://$proxy->address"]));
        self::assertCount(2, $lexq->requests());
        self::assertCount(1, $lexq->events('secured'));
        $asked = $proxy->requests();
        self::assertCount(1, $asked);
        self::assertSame([
            "CONNECT localhost:$port HTTP/1.1",
            "Host: localhost:$port",
            'User-Agent: lexq-sdk-php/' . Client::VERSION,
            'Proxy-Connection: Keep-Alive',
        ], explode("\r\n", $asked[0]->detail));
    }

    /** @return iterable<string, array{string}> */
    public static function proxyVariables(): iterable
    {
        yield 'https_proxy' => ['https_proxy'];
        yield 'HTTPS_PROXY' => ['HTTPS_PROXY'];
        yield 'all_proxy' => ['all_proxy'];
        yield 'ALL_PROXY' => ['ALL_PROXY'];
    }

    public function testAHostThatNeedsNoProxy(): void
    {
        $lexq = new Server([[Server::decision()]], Certificates::server());
        [, $port] = explode(':', $lexq->address);
        $environment = ['https_proxy' => 'http://127.0.0.1:1', 'no_proxy' => 'localhost'];
        self::assertSame(['decision'], self::callsTrusting(['baseUrl' => "https://localhost:$port"], environment: $environment));
    }

    /** @param list<string|Order> $answer */
    #[DataProvider('refusals')]
    public function testAProxyThatRefusesIsNamedByItsStatusAlone(array $answer, string $message): void
    {
        $proxy = new Server([[$answer]]);
        putenv("https_proxy=http://user:secret@$proxy->address");
        try {
            $error = self::error(self::call(new Client(self::API_KEY, 'https://lexq.invalid', retries: false, breaker: false)));
        } finally {
            putenv('https_proxy');
        }
        // The status of the error is LexQ's, and LexQ gave none.
        self::assertSame([Reason::Connection, null, "Could not reach LexQ: $message"], [$error->reason, $error->status, $error->getMessage()]);
    }

    /** @return iterable<string, array{list<string|Order>, string}> */
    public static function refusals(): iterable
    {
        yield '407' => [[Server::json(407, 'secret', "Proxy-Authenticate: Basic realm=\"secret\"\r\n"), Server::CLOSE], 'the proxy answered 407'];
        yield '502' => [[Server::json(502, 'secret', "Retry-After: 0\r\n"), Server::CLOSE], 'the proxy answered 502'];
        yield 'after it agreed' => [["HTTP/1.1 200 OK\r\n\r\n", Server::CLOSE], (string) curl_strerror(CURLE_SSL_CONNECT_ERROR)];
    }
}

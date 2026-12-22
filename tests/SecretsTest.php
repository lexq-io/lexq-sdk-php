<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Decimal;
use LexQ\ExecuteResult;
use LexQ\LexqException;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\Server;
use LexQ\Tests\Support\Statements;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PHP prints private properties and the arguments of every call in the trace of an exception. None of
 * that may show the API key, a fact, a context, or a part of an answer.
 */
final class SecretsTest extends CallTestCase
{
    // Each is short enough for (string) $exception to print it whole.
    private const string KEY = 'secret-key';
    private const string FACT = 'secret-fact';
    private const string CONTEXT = 'secret-ctx';
    private const string ANSWER = 'secret-text';
    private const string DIGITS = '987654321';

    #[DataProvider('cases')]
    public function testNothingThatPHPPrintsHoldsASecret(string $case, string $shown): void
    {
        if (str_starts_with($case, 'signal') && !(extension_loaded('pcntl') && extension_loaded('posix'))) {
            self::markTestSkipped('This case needs the extensions pcntl and posix');
        }
        // Without a php.ini, exceptions keep arguments. The php.ini for production turns that off.
        $process = new Process(self::class . '::dump', [$case], ['zend.exception_ignore_args' => 0]);
        $dumps = $process->next();
        self::assertIsString($dumps);
        self::assertStringContainsString($shown, $dumps);
        self::assertStringNotContainsString('secret', $dumps);
    }

    /** @return iterable<string, array{string, string}> the name of a case, and what its dumps show */
    public static function cases(): iterable
    {
        yield 'the client' => ['client', Client::class];
        foreach ([
            'answer' => 'LexQ answered 400 C-001: m',
            'broken answer' => 'LexQ answered 200 with a body that is not JSON',
            'timeout' => 'LexQ did not answer within the 50 ms deadline',
            'lost connection' => 'the connection closed before the whole answer arrived',
            'open breaker' => 'The circuit breaker is open',
            'refused value' => 'facts.items[1].amount is NaN',
            'refused text' => 'facts.text holds bytes that are not UTF-8',
            'refused idempotency key' => 'idempotencyKey must be printable ASCII',
            'fallback that throws' => 'thrown by the fallback',
            'signal' => 'thrown by the handler of a signal',
            'signal in the headers' => 'thrown by the handler of a signal',
            'text that is no number' => 'A Decimal must be a number',
            'stored text that is no number' => 'A Decimal must be a number',
            'refused API key' => 'apiKey must be a LexQ API key',
            'refused base URL' => 'baseUrl must not carry credentials',
            'group ID' => 'groupId',
            'list' => 'facts must be an array with string keys',
            'deadline' => 'deadlineMs must be from 1',
            'wrong type' => 'must be of type',
            'missing fallback' => 'Too few arguments',
        ] as $case => $message) {
            yield "the exception of a $case" => [$case, $message];
            // The proof that the trace holds the arguments of the call.
            yield "the trace of a $case" => [$case, 'SensitiveParameterValue'];
        }
    }

    /** Reports everything that PHP can print of the client, or of the exception a case ends with. */
    public static function dump(string $case): void
    {
        $answer = match ($case) {
            'answer' => Server::json(400, '{"result":"ERROR","errorCode":"C-001","message":"m","later":"' . self::ANSWER . '"}'),
            'broken answer' => Server::json(200, '{"result":"SUCCESS","data":{"traceId":"' . self::ANSWER),
            'timeout' => [Server::HANG],
            'lost connection', 'open breaker', 'fallback that throws' => ["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n\"" . self::ANSWER, Server::CLOSE],
            // The handler runs when libcurl next hands over a part of the answer.
            'signal' => ["HTTP/1.1 200 OK\r\nContent-Length: 13\r\n\r\n", Server::pause(0.05), Server::signal((int) getmypid(), SIGUSR1), Server::pause(0.05), '"' . self::ANSWER . '"'],
            'signal in the headers' => ["HTTP/1.1 200 OK\r\n", Server::pause(0.05), Server::signal((int) getmypid(), SIGUSR1), Server::pause(0.05), 'Set-Cookie: ' . self::ANSWER . "\r\nContent-Length: 0\r\n\r\n"],
            default => Server::decision('"inputFacts":{"name":"' . self::ANSWER . '"}'),
        };
        $server = new Server([[$answer]]);
        $client = new Client(self::KEY, "http://$server->address", retries: false, breakerThreshold: 1);
        if (str_starts_with($case, 'signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGUSR1, static fn() => throw new \RuntimeException('thrown by the handler of a signal'));
        }

        $facts = ['name' => self::FACT, 'items' => [self::FACT]];
        // A fallback can hold the facts, as one that returns an amount of them does.
        $keep = static fn(LexqException $error): LexqException => [$error, $facts][0];
        try {
            $value = match ($case) {
                'client' => $client->execute('g', $facts, $keep, ['trafficKey' => self::CONTEXT])->decision === null ? null : $client,
                'open breaker' => [
                    $client->execute('g', $facts, $keep, ['trafficKey' => self::CONTEXT]),
                    $client->execute('g', $facts, $keep, ['trafficKey' => self::CONTEXT]),
                ][1]->error,
                'refused value' => $client->execute('g', ['items' => [self::FACT, ['name' => self::FACT, 'amount' => NAN]]] + $facts, $keep, ['trafficKey' => self::CONTEXT])->error,
                'refused text' => $client->execute('g', ['text' => self::FACT . "\xff"], $keep)->error,
                'refused idempotency key' => $client->execute('g', $facts, $keep, idempotencyKey: self::FACT . "\n")->error,
                'fallback that throws' => $client->execute('g', $facts, static fn() => throw new \RuntimeException('thrown by the fallback')),
                'group ID' => $client->execute('..', $facts, $keep),
                'refused API key' => new Client(self::KEY . ' '),
                'refused base URL' => new Client(self::KEY, 'https://user:' . self::KEY . '@api.lexq.io'),
                'list' => $client->execute('g', [self::FACT], $keep),
                'text that is no number' => new Decimal(self::FACT),
                'stored text that is no number' => (static function (): never {
                    // As session_start() and apcu_fetch() make one.
                    (new \ReflectionClass(Decimal::class))->newInstanceWithoutConstructor()->__unserialize(['text' => self::FACT]);
                    throw new \LogicException('it worked');
                })(),
                'deadline' => $client->execute('g', $facts, $keep, deadlineMs: 0),
                'wrong type' => $client->execute('g', self::FACT, $keep), // @phpstan-ignore argument.type
                'missing fallback' => $client->execute('g', $facts), // @phpstan-ignore arguments.count, argument.templateType
                default => $client->execute('g', $facts, $keep, ['trafficKey' => self::CONTEXT], deadlineMs: $case === 'timeout' ? 50 : null)->error,
            };
        } catch (\Throwable $exception) {
            $value = $exception;
        }
        // A dump that shows a refused text holds bytes that are not UTF-8.
        Process::report(preg_replace('/[^\n -~]/', '?', self::everyDump($value)));
    }

    #[DataProvider('interruptedCalls')]
    public function testAnExceptionThatStartsAnywhereInACallHoldsNoSecret(string $case, string $ended): void
    {
        $process = new Process(self::class . '::interruptCalls', [$case], ['zend.exception_ignore_args' => 0]);
        $report = $process->next();
        self::assertIsArray($report);
        self::assertGreaterThan(10, $report['places']);
        self::assertSame(['shown in' => [], 'ended' => $ended], ['shown in' => $report['shown in'], 'ended' => $report['ended']]);
    }

    /** @return iterable<string, array{string, string}> what the call gets, and how it ends when nothing interrupts it */
    public static function interruptedCalls(): iterable
    {
        yield 'a decision' => ['decision', 'decision'];
        // The client leaves out an error code and a trace ID that do not have their form.
        yield 'an error' => ['error', 'response 400 after 1 attempts'];
        yield 'a refused text' => ['text', 'invalid_input after 0 attempts'];
        yield 'a refused object' => ['object', 'invalid_input after 0 attempts'];
        yield 'two amounts' => ['amounts', 'equal'];
    }

    /**
     * Interrupts a call, from the making of its client on, at each place in turn, and reports the
     * functions whose arguments show a secret.
     */
    public static function interruptCalls(string $case): void
    {
        Statements::watch();
        $secret = '"name":"' . self::ANSWER . '","list":["' . self::ANSWER . '\n",{"amount":' . self::DIGITS . '}]';
        $answer = $case === 'error'
            ? Server::json(400, '{"result":"ERROR","errorCode":"' . self::ANSWER . '.","message":"m","data":{"traceId":"' . self::ANSWER . '.",' . $secret . '}}')
            : Server::decision(sprintf('"inputFacts":{%1$s},"inputContexts":{%1$s},"mutatedFacts":{%1$s},"generatedVariables":{%1$s},"executionTraces":[{%1$s}],"decisionTraces":[{%1$s}]', $secret));
        $server = new Server([[strtr($answer, [' Status' => ' ' . self::ANSWER, "\r\n\r\n" => "\r\nSet-Cookie: " . self::ANSWER . "\r\n\r\n"])]]);
        $facts = ['name' => self::FACT, 'list' => [self::FACT . "\xed\xa0\x80", (object) ['name' => self::FACT]], 'rate' => (float) ('0.' . self::DIGITS)];
        if ($case === 'text') {
            $facts['text'] = self::FACT . "\xff";
        } elseif ($case === 'object') {
            $facts['object'] = new \ArrayObject([self::FACT]);
        }
        $call = $case === 'amounts'
            ? static fn(): string => (new Decimal(self::DIGITS))->equals(new Decimal(self::DIGITS . '.0')) ? 'equal' : 'not equal'
            // An old libcurl waits for the timeout after an exception in the function that gives it the body.
            : static fn(): string => self::ended((new Client(self::KEY, "http://$server->address", retries: false, deadlineMs: 1000))
                ->execute('g', $facts, static fn(): array => $facts, ['trafficKey' => self::CONTEXT]));
        // The first call loads every class. Loading a class is a place too, so the places stay the same only
        // once every class is loaded.
        $ended = $call();
        $shownIn = [];
        for ($place = 1; ; $place++) {
            if ($place % 50 === 0) {
                // The server would wait once its reports, which nobody reads, fill the pipe.
                $server->requests();
            }
            Statements::interruptAfter($place);
            try {
                $call();
                break;
            } catch (\DomainException $exception) {
                foreach ($exception->getTrace() as $frame) {
                    if (preg_match('/secret|' . self::DIGITS . '/', self::everyDump($frame['args'] ?? [])) === 1) {
                        $shownIn[($frame['class'] ?? '') . '::' . $frame['function']] = true;
                    }
                }
            }
        }
        Statements::interruptAfter(0);
        Process::report(['places' => $place, 'shown in' => array_keys($shownIn), 'ended' => $ended]);
    }

    private static function everyDump(mixed $value): string
    {
        ob_start();
        var_dump($value);
        print_r($value);
        debug_zval_dump($value);
        var_export($value);
        $dumps = [(string) ob_get_clean(), (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR)];
        if (is_object($value)) {
            array_push($dumps, var_export((array) $value, true), var_export(get_mangled_object_vars($value), true));
        }
        for ($exception = $value; $exception instanceof \Throwable; $exception = $exception->getPrevious()) {
            array_push($dumps, (string) $exception, var_export($exception->getTrace(), true));
        }
        return implode("\n", $dumps);
    }

    public function testAnErrorWithoutTheArgumentsCanBeSerialized(): void
    {
        $process = new Process(self::class . '::serializeError', [], ['zend.exception_ignore_args' => 1]);
        $serialized = $process->next();
        self::assertIsString($serialized);
        $error = unserialize($serialized);
        self::assertInstanceOf(LexqException::class, $error);
        self::assertSame(['connection', 'key-1', 1], [$error->reason->value, $error->idempotencyKey, count($error->attempts)]);
        self::assertStringNotContainsString('secret', $serialized);
    }

    public static function serializeError(): void
    {
        $client = new Client(self::KEY, 'http://127.0.0.1:1', retries: false);
        Process::report(serialize($client->execute('g', ['name' => self::FACT], static fn(): null => null, idempotencyKey: 'key-1')->error));
    }

    public function testAClientCannotBeSerialized(): void
    {
        $serialized = 'O:' . strlen(Client::class) . ':"' . Client::class . '":0:{}';
        foreach ([static fn() => serialize(new Client(self::KEY)), static fn() => unserialize($serialized)] as $attempt) {
            try {
                $attempt();
                self::fail('it worked');
            } catch (\LogicException $exception) {
                self::assertStringStartsWith('LexQ\Client cannot be ', $exception->getMessage());
            }
        }
    }
}

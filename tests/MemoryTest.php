<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Internal\Contract;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\FakeLexQ;
use LexQ\Tests\Support\Process;
use LexQ\Tests\Support\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Going past memory_limit ends a PHP script, so an answer for which there is no room must end in the
 * fallback first.
 */
final class MemoryTest extends CallTestCase
{
    private const string TOO_LARGE = 'LexQ answered 200 with a body too large for the memory_limit of PHP';

    #[DataProvider('answers')]
    public function testNoAnswerEndsTheProcess(string $limit, string $kind, string $ended): void
    {
        self::assertSame($ended, (new Process(self::class . '::read', [$kind, $limit]))->next());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function answers(): iterable
    {
        yield 'one text, with the default memory_limit' => ['128M', 'text', 'decision'];
        yield 'numbers, with the default memory_limit' => ['128M', 'numbers', self::TOO_LARGE];
        yield 'numbers, without a limit' => ['-1', 'numbers', 'decision'];
        yield 'objects' => ['128M', 'objects', self::TOO_LARGE];
        yield 'lists' => ['128M', 'lists', self::TOO_LARGE];
        yield 'traces' => ['100M', 'traces', self::TOO_LARGE];
        yield 'an answer of 57 KB with lists in lists' => ['6M', 'nested lists', self::TOO_LARGE];
        yield 'an answer of 62 KB with lists of 1,000 numbers' => ['5M', 'lists of numbers', self::TOO_LARGE];
        yield 'one text, with less memory' => ['32M', 'text', self::TOO_LARGE];
        yield 'a text in long parts' => ['64M', 'long parts', 'decision'];
        yield 'a text in long parts, with less memory' => ['45M', 'long parts', self::TOO_LARGE];
        yield 'an escape after a longer part of a text' => ['57M', 'longer part', 'decision'];
        yield 'an escape after a longer part, with less memory' => ['43M', 'longer part', self::TOO_LARGE];
        yield 'escapes' => ['64M', 'escapes', 'decision'];
        yield 'escapes, with a little less memory than the client asks for' => ['41M', 'escapes', self::TOO_LARGE];
        yield 'escapes, with less memory' => ['26M', 'escapes', self::TOO_LARGE];
        yield 'a long key' => ['62M', 'a long key', 'decision'];
        yield 'a number of millions of digits' => ['30M', 'digits', 'LexQ answered 200 with a number longer than 10000 characters'];
        yield 'a message' => ['64M', 'message', 'LexQ answered 400'];
        yield 'texts, and then lists that start the cycle collector' => ['125M', 'texts and lists', self::TOO_LARGE];
        // Under each of these limits, another array of PHP is the one that grows past it.
        yield 'keys, which fill an array' => ['116M', 'keys', self::TOO_LARGE];
        yield 'fields that are objects, which fill the notes of the reader' => ['134M', 'fields', self::TOO_LARGE];
        yield 'a text key after many integer keys' => ['135M', 'integer keys', self::TOO_LARGE];
        yield 'an entry for a full object, after a large value' => ['69M', 'full object', self::TOO_LARGE];
        yield 'an entry for a full list, after a large value' => ['53M', 'full list', self::TOO_LARGE];
        yield 'another note when they are full, after a large value' => ['99M', 'full notes', self::TOO_LARGE];
        yield 'data with many fields, of which the decision has a copy' => ['56M', 'many fields', self::TOO_LARGE];
    }

    #[DataProvider('holdings')]
    public function testNothingThatTheAppHoldsEndsTheProcess(string $limit, string $held, int $count, string $kind, string $ended, string $collector = 'on'): void
    {
        $settings = ['memory_limit' => -1, 'zend.enable_gc' => $collector === 'off' ? 0 : 1];
        $process = new Process(self::class . '::readBeside', [$held, $count, $kind, $limit, $collector], $settings);
        self::assertSame($ended, $process->next());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int, 3: string, 4: string, 5?: string}> */
    public static function holdings(): iterable
    {
        yield 'references, which the cycle collector goes through' => ['+28M', 'references', 4_000_000, 'short lists', self::TOO_LARGE];
        yield 'references, while the script has turned the collector off' => ['+28M', 'references', 4_000_000, 'short lists', self::TOO_LARGE, 'off for the call'];
        yield 'references, where php.ini turned the collector off' => ['+28M', 'references', 4_000_000, 'short lists', 'decision', 'off'];
        yield 'texts, which it goes through before PHP 8.5' => ['+15M', 'texts', 2_000_000, 'short lists', self::TOO_LARGE];
        yield 'texts, beside an answer that does not start the collector' => ['+14M', 'texts', 2_000_000, 'a few lists', 'decision'];
        yield 'objects that nearly fill the table of all objects' => ['+60M', 'objects', (1 << 22) - 3_500, 'short lists', self::TOO_LARGE];
    }

    /** Reads an answer in a script that holds many values. */
    public static function readBeside(string $held, int $count, string $kind, string $limit, string $collector): void
    {
        $values = [];
        for ($number = 0; $number < $count; $number++) {
            $values[] = match ($held) {
                'objects' => new \stdClass(),
                'texts' => "text $number",
                default => 0,
            };
        }
        if ($held === 'references') {
            // The loop leaves a reference in each place of the array.
            foreach ($values as &$value) {
                $value = 1;
            }
            unset($value);
        }
        // The collector starts from an array that a function was given.
        self::assertCount($count, $values);
        if ($collector === 'off for the call') {
            gc_disable();
        }
        self::read($kind, $limit);
    }

    public function testThereIsRoomInTheMemoryThatTheAppGaveBack(): void
    {
        self::assertSame('decision', (new Process(self::class . '::readAfterMuch', [], ['memory_limit' => -1]))->next());
    }

    /** Reads an answer in a script that gave back a lot of memory, most of which PHP still holds. */
    public static function readAfterMuch(): void
    {
        $values = [];
        for ($number = 0; $number < 2_000_000; $number++) {
            $values[] = "text $number";
        }
        unset($values);
        self::assertNotFalse(ini_set('memory_limit', (string) (memory_get_usage(true) + (5 << 20))));
        self::read('short lists');
    }

    public function testAMemoryLimitThatPHPWarnsAboutEndsNoCall(): void
    {
        self::assertSame('decision', (new Process(self::class . '::readUnderAnOddLimit'))->next());
    }

    /** Reads an answer in a service that makes exceptions of warnings, as many frameworks do. */
    public static function readUnderAnOddLimit(): void
    {
        // PHP takes this as 1G, and warns.
        @ini_set('memory_limit', '1.5G');
        set_error_handler(static fn(int $level, string $message): bool => (error_reporting() & $level) === 0 ?: throw new \ErrorException($message));
        self::read('text');
    }

    public function testABodyWithoutRoomIsNotRead(): void
    {
        $server = new Server([[["HTTP/1.1 200 OK\r\n\r\n", Server::repeat(str_repeat(' ', 1 << 16), 240), Server::CLOSE]]]);
        $process = new Process(self::class . '::receive', [$server->address], ['memory_limit' => '20M']);
        self::assertSame(self::TOO_LARGE, $process->next());
    }

    /** Makes a call over a connection. */
    public static function receive(string $address): void
    {
        Process::report(self::error(self::call(new Client(self::API_KEY, "http://$address")))->getMessage());
    }

    /**
     * Reads an answer of up to 16 MiB.
     *
     * @param string|null $limit the memory_limit from right before the call, or, with a plus sign, how
     *     much more than the script has taken by then
     */
    public static function read(string $kind, ?string $limit = null): void
    {
        $trace = '{"ruleId":"3b16ced1-0000-4000-8000-000000000000","ruleName":"VIP 10% Discount","matched":true,"matchExpression":"(customerTier == \'VIP\') && (paymentAmount >= 100000)","generatedActions":[{"type":"MUTATE_FACT","parameters":{"operand":10}}]}';
        $fill = static fn(string $start, string $part, string $end): string => $start . str_repeat($part, intdiv(Contract::MAX_RESPONSE_BYTES - 1000, strlen($part))) . $end;
        $fields = static function (string $value): string {
            $text = '';
            for ($number = 1_000_000; strlen($text) < Contract::MAX_RESPONSE_BYTES - 1000; $number++) {
                $text .= "\"$number\":$value,";
            }
            return "$text\"last\":$value";
        };
        $large = static fn(): string => '[' . str_repeat('"' . str_repeat('a', 1_000_000) . '",', 12) . '""]';
        $keys = static function (string $start, int $count, string $value): string {
            $text = '';
            for ($number = 1; $number <= $count; $number++) {
                $text .= "\"$start$number\":$value,";
            }
            return $text;
        };
        $data = match ($kind) {
            'traces' => $fill('"executionTraces":[', "$trace,", "$trace]"),
            'text' => $fill('"later":"', 'a', '"'),
            'numbers' => $fill('"later":[', '1,', '1]'),
            'objects' => $fill('"later":[', '{"a":1},', '{}]'),
            'lists' => $fill('"later":[', '[],', '[]]'),
            'keys' => '"later":{' . $fields('0') . '}',
            'fields' => $fields('{}'),
            'a long key' => $fill('"', 'k', '":{}'),
            'long parts' => $fill('"later":"', str_repeat('a', 1 << 20) . '\n', '"'),
            // With the first line feed, the text fills its last page to the end, however large that is.
            'longer part' => '"later":"\n' . str_repeat('a', (14 << 20) - 26) . '\n"',
            'escapes' => $fill('"later":"', '\u20ac', '"'),
            'digits' => $fill('"later":', '7', ''),
            'nested lists' => '"later":[' . str_repeat(str_repeat('[', 28) . str_repeat(']', 28) . ',', 999) . '[]]',
            'lists of numbers' => '"later":[' . str_repeat('[' . str_repeat('1,', 999) . '1],', 31) . '[]]',
            'short lists' => '"later":[' . str_repeat('[0],', 30_000) . '0]',
            'a few lists' => '"later":[' . str_repeat('[0],', 1_500) . '0]',
            'texts and lists' => '"later":[[' . str_repeat('"ab",', 1_800_000) . '"ab"],' . str_repeat('[0],', 12_000) . '0]',
            // To make this message one line takes more memory than to read it.
            'message' => $fill('{"result":"ERROR","message":"', "a\u{ad}", '"}'),
            'integer keys' => '"later":{' . $keys('', 340_000, '[0]') . '"last":0}',
            'full object' => '"later":{' . $keys('k', 1 << 18, 'null') . '"large":' . $large() . ',"last":null}',
            'full list' => '"later":[' . str_repeat('null,', 1 << 19) . $large() . ',null]',
            'full notes' => $keys('k', 1 << 18, '{}') . '"large":' . $large() . ',"last":{}',
            'many fields' => $keys('k', 1 << 18, 'null') . '"last":null',
            default => throw new \LogicException($kind),
        };
        $test = new self('read');
        $test->setUp();
        $client = $test->connect([
            $kind === 'message' ? FakeLexQ::raw(400, $data) : FakeLexQ::raw(200, '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":1,' . $data . '}}'),
        ]);
        unset($data);
        if ($limit !== null) {
            gc_mem_caches();
            $taken = $limit[0] === '+' ? memory_get_usage(true) : 0;
            self::assertNotFalse(ini_set('memory_limit', (string) ($taken + ini_parse_quantity($limit))));
        }
        $result = self::call($client);
        Process::report($result->error?->getMessage() ?? 'decision');
    }
}

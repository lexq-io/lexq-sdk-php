<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Decimal;
use LexQ\Internal\JsonReader;
use LexQ\Internal\JsonWriter;
use LexQ\Internal\Refusal;
use LexQ\Source;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class JsonWriterTest extends TestCase
{
    /** Returns lists, or objects, that nest so many levels around null. */
    private static function nested(int $levels, bool $objects): mixed
    {
        $value = null;
        for ($level = 0; $level < $levels; $level++) {
            $value = $objects ? ['a' => $value] : [$value];
        }
        return $value;
    }

    #[DataProvider('values')]
    public function testWhatGoesOut(mixed $value, string $json): void
    {
        self::assertSame('{"facts":{"v":' . $json . '}}', JsonWriter::write(['v' => $value], null));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function values(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'bools' => [[true, false], '[true,false]'];
        yield 'ints' => [[0, -7, PHP_INT_MAX, PHP_INT_MIN], '[0,-7,9223372036854775807,-9223372036854775808]'];
        yield 'floats' => [
            [0.1, 100.0, 150000.0, 1.5, 0.0001, 0.00001, 0.0000001, 1e16, 1e17, 2e23, 5e-324, PHP_FLOAT_MAX, -0.0, 0.1 + 0.2, 1 / 3],
            '[0.1,100,150000,1.5,0.0001,1.0e-5,1.0e-7,10000000000000000,1.0e+17,2.0e+23,5.0e-324,1.7976931348623157e+308,-0,0.30000000000000004,0.3333333333333333]',
        ];
        yield 'Decimals' => [
            [new Decimal('1.50'), new Decimal('1E+400'), new Decimal('-0.00'), new Decimal('1234567890123456789012345678901234.567890')],
            '[1.50,1E+400,-0.00,1234567890123456789012345678901234.567890]',
        ];
        yield 'texts of digits, which stay texts' => [['150000', '1.50'], '["150000","1.50"]'];
        yield 'arrays' => [[['a'], ['b' => 2, 'a' => 1], [[]]], '[["a"],{"b":2,"a":1},[[]]]'];
        yield 'objects' => [(object) ['b' => new \stdClass(), 'a' => (object) ['0' => 'x', '1' => 'y']], '{"b":{},"a":{"0":"x","1":"y"}}'];
        yield 'keys that PHP keeps as ints' => [['5' => 'a', 'b' => 'c'], '{"5":"a","b":"c"}'];
        yield 'keys from 1 on' => [[1 => 'a', 2 => 'b'], '{"1":"a","2":"b"}'];
        yield 'an int 0 among text keys' => [['a', 'b' => 'c'], '{"0":"a","b":"c"}'];
        yield 'a list longer than LexQ takes' => [array_fill(0, 1001, 0), '[' . str_repeat('0,', 1000) . '0]'];
        yield 'a text longer than LexQ takes' => [str_repeat('a', 4097), '"' . str_repeat('a', 4097) . '"'];
        yield 'a key longer than LexQ takes' => [[str_repeat('k', 257) => 1], '{"' . str_repeat('k', 257) . '":1}'];
        yield 'more digits than LexQ takes' => [new Decimal(str_repeat('9', 35) . '.' . str_repeat('9', 35)), str_repeat('9', 35) . '.' . str_repeat('9', 35)];
        yield 'what JSON escapes' => ["\"\\/\x08\f\n\r\t\0\x1f\x7f", '"\"\\\\/\b\f\n\r\t\u0000\u001f' . "\x7f\""];
        yield 'characters outside ASCII' => ["é€😀\u{2028}\u{2029}<>&'", "\"é€😀\u{2028}\u{2029}<>&'\""];
        yield 'unpaired surrogates' => ["a\xed\xa0\x80b\xed\xbf\xbf\"", '"a\ud800b\udfff\""'];
        yield 'a text that is an unpaired surrogate' => ["\xed\xa0\x80", '"\ud800"'];
        yield 'a low surrogate before a high one' => ["\xed\xb0\x80\xed\xa0\x80", '"\udc00\ud800"'];
        yield 'an unpaired surrogate in a key' => [["k\xed\xa0\x80" => 1], '{"k\ud800":1}'];
        yield 'U+D7FF, the last character before the surrogates' => ["\xed\x9f\xbf", "\"\xed\x9f\xbf\""];
        yield 'U+FFFD, which stands for no lost byte' => ["\u{fffd}", "\"\u{fffd}\""];
        yield 'lists at the nesting limit' => [self::nested(30, false), str_repeat('[', 30) . 'null' . str_repeat(']', 30)];
        yield 'objects at the nesting limit' => [self::nested(30, true), str_repeat('{"a":', 30) . 'null' . str_repeat('}', 30)];
    }

    public function testTheFactsAndTheContextsAreObjectsEvenWhenTheyAreEmpty(): void
    {
        self::assertSame('{"facts":{},"contexts":{}}', JsonWriter::write([], []));
        self::assertSame('{"facts":{},"contexts":{}}', JsonWriter::write(new \stdClass(), new \stdClass()));
    }

    #[RequiresPhpExtension('bcmath')]
    public function testNumbersOfBCMathGoOutWithTheirDigitsAndScale(): void
    {
        $class = 'BcMath\Number';
        if (!class_exists($class)) {
            self::assertLessThan(80400, PHP_VERSION_ID, 'PHP has this class from 8.4 on');
            return;
        }
        $numbers = array_map(static fn(string $text): mixed => new $class($text), ['1.50', '-0.10', '1234567890123456789012345678901234567.0123456789']);
        self::assertSame('{"facts":{"v":[1.50,-0.10,1234567890123456789012345678901234567.0123456789]}}', JsonWriter::write(['v' => $numbers], null));
    }

    public function testAFloatIsWrittenAlikeInEveryPrecision(): void
    {
        ini_set('precision', '3');
        ini_set('serialize_precision', '3');
        try {
            self::assertSame('{"facts":{"v":[0.1,1234.5678,1.0e-7]}}', JsonWriter::write(['v' => [0.1, 1234.5678, 0.0000001]], null));
        } finally {
            ini_restore('precision');
            ini_restore('serialize_precision');
        }
    }

    public function testAFloatIsWrittenAlikeInEveryLocale(): void
    {
        $locale = (string) setlocale(LC_ALL, '0');
        if (setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE.utf8') === false) {
            self::markTestSkipped('This machine has no German locale');
        }
        try {
            self::assertSame('0,1', sprintf('%.1f', 0.1));
            self::assertSame('{"facts":{"v":[0.1,1234.5678,1.0e-7]}}', JsonWriter::write(['v' => [0.1, 1234.5678, 0.0000001]], null));
        } finally {
            setlocale(LC_ALL, $locale);
        }
    }

    public function testAnExponentIsNotWrittenOut(): void
    {
        self::assertSame('{"facts":{"v":1E+10000000}}', JsonWriter::write(['v' => new Decimal('1E+10000000')], null));
    }

    /** @param array<array-key, mixed>|\stdClass $facts */
    #[DataProvider('refused')]
    public function testWhatIsRefused(string $message, array|\stdClass $facts): void
    {
        try {
            self::fail('the client wrote ' . JsonWriter::write($facts, null));
        } catch (Refusal $refusal) {
            self::assertSame($message, $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{string, array<array-key, mixed>|\stdClass}> */
    public static function refused(): iterable
    {
        $nested = self::nested(...);
        $deep = ' would nest the request body more than 32 levels deep';
        $bytes = ' holds bytes that are not UTF-8, which JSON cannot carry';
        $gap = ' has integer keys with a gap or out of order, so the client cannot tell a list from an object. Send array_values() of it, or cast it to an object';
        $itself = [1];
        $itself[1] = &$itself;
        $loop = new \stdClass();
        $loop->b = $loop;
        $stream = fopen('php://memory', 'r');
        $closed = fopen('php://memory', 'r');
        self::assertIsResource($closed);
        fclose($closed);
        foreach ([
            ['facts.v is NaN, which JSON cannot carry', ['v' => NAN]],
            ['facts.v is Infinity, which JSON cannot carry', ['v' => INF]],
            ['facts.v is -Infinity, which JSON cannot carry', ['v' => -INF]],
            ['facts.v has type DateTimeImmutable, which the client does not send', ['v' => new \DateTimeImmutable()]],
            ['facts.v has type ArrayObject, which the client does not send', ['v' => new \ArrayObject(['secret'])]],
            ['facts.v has type SplFixedArray, which the client does not send', ['v' => new \SplFixedArray(1)]],
            ['facts.v has type Generator, which the client does not send', ['v' => (static fn() => yield 'secret')()]],
            ['facts.v has type Closure, which the client does not send', ['v' => static fn(): string => 'secret']],
            ['facts.v has type LexQ\Source, which the client does not send', ['v' => Source::LexQ]],
            ['facts.v has type resource (stream), which the client does not send', ['v' => $stream]],
            ['facts.v has type resource (closed), which the client does not send', ['v' => $closed]],
            ['facts.v has type JsonSerializable@anonymous, which the client does not send', ['v' => new class implements \JsonSerializable {
                public function jsonSerialize(): string
                {
                    return 'secret';
                }
            }]],
            ['facts.v has type Stringable@anonymous, which the client does not send', ['v' => new class implements \Stringable {
                public function __toString(): string
                {
                    return 'secret';
                }
            }]],
            ['facts.v has type stdClass@anonymous, which the client does not send', ['v' => new class extends \stdClass {
                protected string $password = 'secret';
            }]],
            ['facts has type stdClass@anonymous, which the client does not send', new class extends \stdClass {
                protected string $password = 'secret';
            }],
            ['facts.v has a type the client does not send', ['v' => new Größe()]],
            ["facts.v$bytes", ['v' => "secret\xff"]],
            ["facts.v$bytes", ['v' => "\xc0\xaf"]],
            ["facts.v$bytes", ['v' => "\xed\xa0"]],
            ["facts.v$bytes", ['v' => "\xf4\x90\x80\x80"]],
            ["facts.k\u{fffd}$bytes", ["k\xff" => 1]],
            ['facts.v holds a high surrogate followed by a low one, which LexQ reads as one character', ['v' => "\xed\xa0\xbd\xed\xb8\x80"]],
            ["facts.v$gap", ['v' => [0 => 'a', 2 => 'c']]],
            ["facts.v$gap", ['v' => [1 => 'a', 0 => 'b']]],
            ["facts.v$gap", ['v' => [-1 => 'a', 0 => 'b']]],
            ["facts$gap", [0 => 'a', 2 => 'c']],
            // An array or an object that holds itself has no end.
            ['facts.v' . str_repeat('[1]', 30) . $deep, ['v' => $itself]],
            ['facts.v' . str_repeat('.b', 30) . $deep, ['v' => $loop]],
            ['facts.v' . str_repeat('[0]', 30) . $deep, ['v' => $nested(31, false)]],
            ['facts.v' . str_repeat('.a', 30) . $deep, ['v' => $nested(31, true)]],
            ['facts.a\u000ab\u202e\udb40\udc41.c[1] is NaN, which JSON cannot carry', ["a\nb\u{202e}\u{e0041}" => ['c' => [1, NAN]]]],
            ['facts.a\ud800 is NaN, which JSON cannot carry', ["a\xed\xa0\x80" => NAN]],
            ['facts.' . str_repeat('k', 294) . '... is NaN, which JSON cannot carry', [str_repeat('k', 295) => NAN]],
            ['facts.' . str_repeat('k', 294) . ' is NaN, which JSON cannot carry', [str_repeat('k', 294) => NAN]],
            ['facts.' . str_repeat('k', 293) . "...$bytes", [str_repeat('k', 293) . "😀\xff" => 1]],
            ['facts.' . str_repeat('k', 288) . "\\u000a...$bytes", [str_repeat('k', 288) . "\n\xff" => 1]],
            ['facts.5.7 is NaN, which JSON cannot carry', [5 => ['7' => NAN]]],
            // The path of a value does not hold the keys that came before it.
            ['facts.c.b is NaN, which JSON cannot carry', ['a' => ['x' => ['y' => 1]], 'b' => [1], 'c' => ['a' => 1, 'b' => NAN]]],
            ["facts.c$gap", (object) ['a' => ['x' => ['y' => 1]], 'c' => [0 => 'a', 2 => 'b']]],
        ] as $at => [$message, $facts]) {
            yield $at . ' ' . substr($message, 0, 60) => [$message, $facts];
        }
    }

    public function testTheContextsGoOutAsTheFactsDo(): void
    {
        $lists = str_repeat('[', 30) . 'null' . str_repeat(']', 30);
        self::assertSame('{"facts":{"a":1},"contexts":{"a":null,"b":' . $lists . '}}', JsonWriter::write(['a' => 1], ['a' => null, 'b' => self::nested(30, false)]));
        $this->expectExceptionObject(new Refusal('contexts.b' . str_repeat('[0]', 30) . ' would nest the request body more than 32 levels deep'));
        JsonWriter::write(['a' => 1], ['b' => self::nested(31, false)]);
    }

    public function testNoMethodOfTheCallersClassesRuns(): void
    {
        $value = new class implements \JsonSerializable, \Stringable {
            /** @var list<string> */
            public array $ran = [];

            public function jsonSerialize(): string
            {
                return $this->ran[] = __METHOD__;
            }

            public function __toString(): string
            {
                return $this->ran[] = __METHOD__;
            }

            public function __get(string $name): string
            {
                return $this->ran[] = __METHOD__;
            }
        };
        try {
            JsonWriter::write(['v' => $value], null);
            self::fail('the client wrote the value');
        } catch (Refusal) {
            self::assertSame([], $value->ran);
        }
    }

    public function testWhatWasReadGoesOutUnchanged(): void
    {
        $values = '{"a":[1.50,-0,1E+400,1e-7,1234567890123456789012345678901234.567890,true,null],"é😀":{"s":"\ud800\"\u0001","7":[[1]]},"-1":"","1.0":[{"a":[]}]}';
        $read = (new JsonReader($values))->value;
        self::assertIsArray($read);
        self::assertSame('{"facts":' . $values . '}', JsonWriter::write($read, null));
    }

    public function testAnObjectThatPHPTakesForAListGoesOutAsOneUntilItIsCast(): void
    {
        $values = '{"a":{},"b":{"0":"x","1":"y"}}';
        $read = (new JsonReader($values))->value;
        self::assertIsArray($read);
        self::assertSame('{"facts":{"a":[],"b":["x","y"]}}', JsonWriter::write($read, null));
        self::assertSame('{"facts":' . $values . '}', JsonWriter::write(self::cast($read), null));
    }

    public function testAnObjectWithTheKeysOfAListInAnotherOrderIsRefusedUntilItIsCast(): void
    {
        $values = '{"a":{"1":"y","0":"x"}}';
        $read = (new JsonReader($values))->value;
        self::assertIsArray($read);
        self::assertSame('{"facts":' . $values . '}', JsonWriter::write(self::cast($read), null));
        $this->expectException(Refusal::class);
        JsonWriter::write($read, null);
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<\stdClass>
     */
    private static function cast(array $values): array
    {
        return array_map(static fn(mixed $value): \stdClass => (object) $value, $values);
    }
}

/** A class whose name is not ASCII. */
final class Größe {}

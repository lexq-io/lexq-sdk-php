<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Decimal;
use LexQ\Internal\JsonReader;
use LexQ\Internal\Unreadable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonReaderTest extends TestCase
{
    #[DataProvider('documents')]
    public function testWhatIsRead(string $body, mixed $value): void
    {
        self::assertEquals($value, (new JsonReader($body))->value);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function documents(): iterable
    {
        yield 'white space' => [" {\"a\" : [ true , false , null , \"s\" , { } ] , \"b\" : [ ] } \t\r\n", ['a' => [true, false, null, 's', []], 'b' => []]];
        yield 'numbers' => [
            '[1.50,-0,-0.0,0.0000001,1e-07,1E+400,1234567890123456789012345678901234.567890]',
            array_map(static fn(string $text): Decimal => new Decimal($text), ['1.50', '-0', '-0.0', '0.0000001', '1e-07', '1E+400', '1234567890123456789012345678901234.567890']),
        ];
        yield 'escapes' => ['"q\"b\\\\s\/\b\f\n\r\t\u0041\u00e9\u20AC"', "q\"b\\s/\x08\f\n\r\tAé€"];
        yield 'a surrogate pair' => ["\"\\ud83d\\uDE00 😀\x7f\u{2028}\"", "😀 😀\x7f\u{2028}"];
        yield 'unpaired surrogates' => [
            '["\uD800","a\uDC00b","\ud800\ud83d\ude00","\udc00\ud800","\ud800\u0041","\ud800\n","\udbff\uffff"]',
            ["\xed\xa0\x80", "a\xed\xb0\x80b", "\xed\xa0\x80😀", "\xed\xb0\x80\xed\xa0\x80", "\xed\xa0\x80A", "\xed\xa0\x80\n", "\xed\xaf\xbf\u{ffff}"],
        ];
        yield 'the last value of a repeated key' => ['{"a":1,"b":2,"a":3}', ['a' => new Decimal('3'), 'b' => new Decimal('2')]];
        yield 'keys that are numbers' => ['{"7":"a","07":"b","-1":"c","9223372036854775808":"d"}', [7 => 'a', '07' => 'b', -1 => 'c', '9223372036854775808' => 'd']];
        yield 'keys that mean something elsewhere' => ['{"":1,"__proto__":{"a":1},"@class":"x"}', ['' => new Decimal('1'), '__proto__' => ['a' => new Decimal('1')], '@class' => 'x']];
        yield 'a null byte' => ['"\u0000"', "\0"];
        yield 'a text alone' => ['"a"', 'a'];
        yield 'a word alone' => ['null', null];
    }

    #[DataProvider('longObjects')]
    public function testALongObjectKeepsItsKeys(int $count, string $start): void
    {
        $expected = [];
        for ($number = 1; $number <= $count; $number++) {
            $expected["$start$number"] = $number % 2 === 0;
        }
        self::assertSame($expected, (new JsonReader((string) json_encode($expected, JSON_FORCE_OBJECT)))->value);
    }

    /** @return iterable<string, array{int, string}> */
    public static function longObjects(): iterable
    {
        foreach ([1023, 1024, 1025, 3000] as $count) {
            yield "$count integer keys" => [$count, ''];
            yield "$count text keys" => [$count, 'k'];
        }
    }

    public function testANumberKeepsItsText(): void
    {
        $value = (new JsonReader('[1.50,1E+400,-0.0]'))->value;
        self::assertSame('["1.50","1E+400","-0.0"]', json_encode($value));
    }

    #[DataProvider('notJson')]
    public function testWhatIsNotJson(string $body): void
    {
        $this->expectExceptionObject(new Unreadable(' with a body that is not JSON'));
        new JsonReader($body);
    }

    /** @return iterable<string, array{string}> */
    public static function notJson(): iterable
    {
        foreach ([
            '', ' ', '{', '[', '[1', '[1,]', '[,1]', '{"a":1,}', '{"a" 1}', '{"a":}', '{"a"}', '{a:1}', '{"a":1 "b":2}', '{1:2}', '[1 2]', '{} {}', '[1]]', '{"a":1}x', '{]', '[}',
            '01', '-01', '1.', '.5', '+1', '1e', '1e+', '-', '- 1', '0x1', '1_000', 'NaN', 'Infinity', '-Infinity', 'tru', 'nul', 'True', 'truefalse',
            '"unterminated', '"\\', '"\\x"', '"\\u12G4"', '"\\u123"', '"\\u+123"', '"\\u-123"', '"\\u0x12"', '"\\u 123"', "\"\\u\u{663}\u{663}\"", "\"a\x01\"", "\"\x08\"", "\"\x0b\"", "\"\x0c\"", "\"\x0e\"", "\"\x1f\"", "\"a\nb\"", "\"a\tb\"", "'a'",
            "\u{feff}{}", "\xc3\x28", "\"\xed\xa0\x80\"", "\"\xc0\xaf\"", "\"\xff\"", "\u{a0}{}", '/**/{}', "{}\0", "\x0b{}",
        ] as $at => $body) {
            yield $at . ' ' . json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) => [$body];
        }
    }

    public function testTheLimits(): void
    {
        foreach ([['[', ']'], ['{"a":', '}']] as [$open, $close]) {
            $value = (new JsonReader(str_repeat($open, 64) . '1' . str_repeat($close, 64)))->value;
            self::assertIsArray($value);
            self::assertSame(' with a body nested deeper than 64 levels', self::problem(str_repeat($open, 65) . '1' . str_repeat($close, 65)));
        }
        foreach ([str_repeat('9', 10_000), '-1.' . str_repeat('5', 9993) . 'e+10'] as $number) {
            self::assertEquals([new Decimal($number)], (new JsonReader("[$number]"))->value);
            self::assertSame(' with a number longer than 10000 characters', self::problem("[{$number}0]"));
        }
    }

    private static function problem(string $body): string
    {
        try {
            new JsonReader($body);
        } catch (Unreadable $unreadable) {
            return $unreadable->getMessage();
        }
        return 'none';
    }

    public function testWhetherAnArrayWasAnObject(): void
    {
        $json = new JsonReader('{"a":{},"b":[],"c":{"d":{},"e":[]},"f":[{},{}],"g":[{},[]],"h/i":{},"h":{"i":[]},"j":1,"k":[[{}]],"l":{},"l":[]}');
        self::assertTrue($json->isObject());
        self::assertTrue($json->isObject('a'));
        self::assertFalse($json->isObject('b'));
        self::assertTrue($json->isObject('c'));
        self::assertTrue($json->isObject('c', 'd'));
        self::assertFalse($json->isObject('c', 'e'));
        self::assertFalse($json->isObject('f'));
        // A key with a slash does not stand for a path.
        self::assertTrue($json->isObject('h/i'));
        self::assertFalse($json->isObject('h', 'i'));
        self::assertFalse($json->isObject('j'));
        self::assertFalse($json->isObject('missing'));
        // The last value of a repeated key counts here too.
        self::assertFalse($json->isObject('l'));
        self::assertTrue($json->isListOfObjects('b'));
        self::assertTrue($json->isListOfObjects('f'));
        self::assertFalse($json->isListOfObjects('g'));
        self::assertFalse($json->isListOfObjects('k'));
        self::assertFalse($json->isListOfObjects('a'));
        self::assertTrue($json->isListOfObjects('c', 'e'));
        self::assertFalse((new JsonReader('[]'))->isObject());
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Internal\Text;
use LexQ\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextTest extends TestCase
{
    #[DataProvider('escaped')]
    public function testEscaped(string $text, string $escaped): void
    {
        self::assertSame($escaped, Text::escaped($text, 100));
    }

    /** @return iterable<string, array{string, string}> */
    public static function escaped(): iterable
    {
        yield 'a key path' => ['facts.items[3]', 'facts.items[3]'];
        yield 'characters outside ASCII' => ['é€😀', 'é€😀'];
        yield 'a space of another width' => ["a\u{a0}b", "a\u{a0}b"];
        yield 'quotes and slashes' => ['"\\/', '"\\/'];
        yield 'a line feed' => ["a\nb", 'a\u000ab'];
        yield 'control characters' => ["\0\t\x7f\u{85}", '\u0000\u0009\u007f\u0085'];
        // A right-to-left override, a zero width space, a soft hyphen, and a byte order mark.
        yield 'format characters' => ["\u{202e}\u{200b}\u{ad}\u{feff}", '\u202e\u200b\u00ad\ufeff'];
        yield 'a tag letter, which takes two UTF-16 code units' => ["\u{e0041}", '\udb40\udc41'];
        yield 'a code point that Unicode never assigns' => ["\u{fdd0}", '\ufdd0'];
        yield 'line and paragraph separators' => ["\u{2028}\u{2029}", '\u2028\u2029'];
        yield 'unpaired surrogates' => ["\xed\xa0\x80\xed\xbf\xbf", '\ud800\udfff'];
        yield 'bytes that are not UTF-8' => ["a\xffb", "a\u{fffd}b"];
    }

    #[DataProvider('cut')]
    public function testACutNeverSplitsASurrogatePair(string $text, string $cut): void
    {
        self::assertSame($cut, Text::escaped($text, 3));
        self::assertSame($cut, Text::oneLine($text, 3));
    }

    /** @return iterable<string, array{string, string}> */
    public static function cut(): iterable
    {
        foreach (['abc' => 'abc', 'abcd' => 'abc...', 'a😀' => 'a😀', 'ab😀' => 'ab...', '😀😀' => '😀...', '' => '', 'é€a' => 'é€a', 'é€ab' => 'é€a...'] as $text => $cut) {
            yield "\"$text\"" => [$text, $cut];
        }
    }

    public function testATextMuchLongerThanItsCutIsCutTheSame(): void
    {
        self::assertSame(str_repeat('😀', 50) . '...', Text::escaped(str_repeat('😀', 1_000_000), 100));
        self::assertSame(str_repeat('\u000a', 16) . '\u00...', Text::escaped(str_repeat("\n", 1_000_000), 100));
        self::assertSame('a' . str_repeat(' ', 99) . '...', Text::oneLine('a' . str_repeat(' ', 1_000_000) . 'b', 100));
    }

    #[DataProvider('oneLine')]
    public function testOneLine(string $text, int $longest, string $line): void
    {
        self::assertSame($line, Text::oneLine($text, $longest));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function oneLine(): iterable
    {
        yield 'runs of unprintable characters' => [" a\r\n\u{2028}b\u{202e} c\0 ", 100, 'a b  c'];
        yield 'nothing but spaces' => ["\0\u{a0}\u{2003}", 100, ''];
        yield 'an unpaired surrogate' => ["a\xed\xa0\x80b", 100, 'a b'];
        yield 'spaces past the cut' => ['abc   ', 3, 'abc'];
        yield 'many spaces' => ['a' . str_repeat(' ', 1000) . 'b', 10, 'a' . str_repeat(' ', 9) . '...'];
        yield 'many runs' => ['a' . str_repeat("\0 ", 1000) . 'b', 10, 'a' . str_repeat(' ', 9) . '...'];
    }

    #[DataProvider('jit')]
    public function testManyRunsOfSpacesTakeNoLongTime(int $jit): void
    {
        self::assertLessThan(1000, (new Process(self::class . '::readManyRunsOfSpaces', settings: ['pcre.jit' => $jit]))->next());
    }

    /** @return iterable<string, array{int}> */
    public static function jit(): iterable
    {
        yield 'with the JIT of PCRE' => [1];
        yield 'without it' => [0];
    }

    /** Reports how many milliseconds it takes. */
    public static function readManyRunsOfSpaces(): void
    {
        $text = str_repeat(str_repeat(' ', 1000) . 'a', 1000) . str_repeat(' ', 100_000) . 'b';
        $began = hrtime(true);
        Text::oneLine($text, 1000);
        Process::report(intdiv(hrtime(true) - $began, 1_000_000));
    }
}

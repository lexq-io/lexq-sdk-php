<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalTest extends TestCase
{
    public function testItKeepsItsText(): void
    {
        foreach (['0', '-0', '1.50', '1E+400', '1e-07', '-0.00', str_repeat('9', 10_001)] as $text) {
            $decimal = new Decimal($text);
            self::assertSame($text, (string) $decimal);
            self::assertSame("\"$text\"", json_encode($decimal));
            $again = unserialize(serialize($decimal));
            self::assertInstanceOf(Decimal::class, $again);
            self::assertSame($text, (string) $again);
        }
    }

    #[DataProvider('otherTexts')]
    public function testOtherTextsAreNoDecimal(string $text): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('A Decimal must be a number as JSON writes it, such as 150000, 1.50, or 1E+400'));
        new Decimal($text);
    }

    /** @return iterable<string, array{string}> */
    public static function otherTexts(): iterable
    {
        foreach (['', ' 1', '1 ', "1\n", '+1', '01', '-01', '1.', '.5', '1e', '1e+', '1,5', '1_000', '0x1', 'NaN', 'INF', "1\0", "\u{661}", '1.5.5', '--1'] as $text) {
            yield "\"$text\"" => [$text];
        }
    }

    public function testAForgedTextIsRefused(): void
    {
        $forged = str_replace('s:3:"1.5"', 's:3:"1}{"', serialize(new Decimal('1.5')));
        $this->expectException(\InvalidArgumentException::class);
        unserialize($forged);
    }

    #[DataProvider('comparisons')]
    public function testComparison(string $a, string $b, int $order): void
    {
        self::assertSame($order, (new Decimal($a))->compare(new Decimal($b)));
        self::assertSame(-$order, (new Decimal($b))->compare(new Decimal($a)));
        self::assertSame($order === 0, (new Decimal($a))->equals(new Decimal($b)));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function comparisons(): iterable
    {
        $nines = str_repeat('9', 18);
        [$many, $round] = [str_repeat('9', 40), '1' . str_repeat('0', 40)];
        foreach ([
            ['20', '20.0', 0],
            ['1.50', '1.5', 0],
            ['1.5E+5', '150000', 0],
            ['1e2', '100', 0],
            ['0.001', '1E-3', 0],
            ['0', '-0', 0],
            ['0', '0.000e999', 0],
            ['0', '-0e-999999999999999999999', 0],
            ['1e0', '1e-0', 0],
            ['1e+00000000000000000000001', '10', 0],
            ['100e-2', '1', 0],
            ['0.0001e4', '1', 0],
            ['1', '2', -1],
            ['9', '10', -1],
            ['0.9', '0.10', 1],
            ['0.1', '0.11', -1],
            ['-1', '1', -1],
            ['-2', '-1', -1],
            ['-1', '0', -1],
            ['0', '1e-999999999', -1],
            ['0.1000000000000000000001', '0.1000000000000000000002', -1],
            ['1234567890123456789012345678901234567.1', '1234567890123456789012345678901234567.2', -1],
            ['1e400', '1e401', -1],
            ['9.99e400', '1e401', -1],
            ['1e-400', '1e-401', 1],
            ['-1e400', '-1e401', 1],
            // Exponents that no int holds. Both sides are equal once the point moves.
            ["1e$nines", "0.1e1$nines", -1],
            ["10e$nines", '1e1000000000000000000', 0],
            ["0.1e1000000000000000000", "1e$nines", 0],
            ["1e-$nines", '10e-1000000000000000000', 0],
            ['1e99999999999999999999999999', '10e99999999999999999999999998', 0],
            ['1e-99999999999999999999999999', '0.1e-99999999999999999999999998', 0],
            ['100e99999999999999999999999999', '1e100000000000000000000000001', 0],
            ['0.01e100000000000000000000000001', '1e99999999999999999999999999', 0],
            ['1e99999999999999999999999999', '1e99999999999999999999999998', 1],
            ['1e-99999999999999999999999999', '1e-99999999999999999999999998', -1],
            ['1e99999999999999999999', '1e-99999999999999999999', 1],
            ['1e10000000', '9e9999999', 1],
            ["10e$many", "1e$round", 0],
            ["0.1e$round", "1e$many", 0],
            ["0.1e-$many", "1e-$round", 0],
            ["10e-$round", "1e-$many", 0],
            ["10e7$many", "1e8" . str_repeat('0', 40), 0],
            ["0.1e8" . str_repeat('0', 40), "1e7$many", 0],
            ["10e$many", "1e$many", 1],
        ] as [$a, $b, $order]) {
            yield "$a and $b" => [$a, $b, $order];
        }
    }

    public function testToCompareLongExponentsTakesLittleMemory(): void
    {
        $digits = str_repeat('9', 10_000);
        [$a, $b] = [new Decimal("10e$digits"), new Decimal("0.1e$digits")];
        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertSame(1, $a->compare($b));
        self::assertLessThan(1 << 20, memory_get_peak_usage() - $before);
    }

    public function testTheOperatorsOfPHPGoThroughFloats(): void
    {
        // The documentation says to compare with equals() and compare(), and this is why.
        [$a, $b] = [new Decimal('0.1000000000000000000001'), new Decimal('0.1000000000000000000002')];
        self::assertTrue($a == $b);
        self::assertFalse($a->equals($b));
    }
}

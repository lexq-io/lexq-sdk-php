<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Attempt;
use LexQ\Internal\Retry;
use LexQ\Outcome;
use LexQ\Tests\Support\FakeClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryTest extends TestCase
{
    /** 2026-11-10 00:00:00 UTC. */
    private const int NOW = 1_794_268_800;

    public function testClientsThatFailTogetherDoNotTryAgainTogether(): void
    {
        $failed = new Attempt(Outcome::Response, 503, null, 1);
        $waits = array_map(static fn(): ?int => Retry::wait($failed, 1, false, '', self::NOW), range(1, 20));
        self::assertGreaterThan(1, count(array_unique($waits)));
        self::assertGreaterThanOrEqual(50 * FakeClock::MILLISECOND, min($waits));
        self::assertLessThanOrEqual(100 * FakeClock::MILLISECOND, max($waits));
    }

    #[DataProvider('waits')]
    public function testTheWaitThatARetryAfterAsksFor(string $value, int $wait): void
    {
        self::assertSame($wait, Retry::readRetryAfter($value, self::NOW));
    }

    /** @return iterable<string, array{string, int}> */
    public static function waits(): iterable
    {
        $year2076 = (int) gmmktime(0, 0, 0, 11, 10, 2076) - self::NOW;
        foreach ([
            '0' => 0,
            '5' => 5,
            "  7\t" => 7,
            '007' => 7,
            '999999999' => 999_999_999,
            'Tue, 10 Nov 2026 00:00:05 GMT' => 5,
            'Tuesday, 10-Nov-26 00:00:05 GMT' => 5,
            'Tue Nov 10 00:00:05 2026' => 5,
            'Tue Nov  1 00:00:05 2026' => 0,
            'Thu, 01 Jan 1970 00:00:00 GMT' => 0,
            // A leap second.
            'Tue, 10 Nov 2026 00:00:60 GMT' => 60,
        ] as $value => $seconds) {
            yield "$value" => [(string) $value, $seconds * FakeClock::SECOND];
        }
        // Longer than any deadline.
        yield '1000000000' => ['1000000000', PHP_INT_MAX];
        yield 'more digits than an int holds' => [str_repeat('9', 99), PHP_INT_MAX];
        // 50 years ahead, 76 is 2076. Later than that, it is 1976.
        self::assertGreaterThan(1_000_000_000, $year2076);
        yield '50 years ahead' => ['Tuesday, 10-Nov-76 00:00:00 GMT', PHP_INT_MAX];
        yield 'a second more than 50 years ahead' => ['Tuesday, 10-Nov-76 00:00:01 GMT', 0];
        yield 'a year more than 50 years ahead' => ['Friday, 01-Jan-77 00:00:00 GMT', 0];
    }

    #[DataProvider('otherValues')]
    public function testOtherValuesAreNoRetryAfter(string $value): void
    {
        self::assertNull(Retry::readRetryAfter($value, self::NOW));
    }

    /** @return iterable<string, array{string}> */
    public static function otherValues(): iterable
    {
        foreach ([
            '', '-1', '+1', '1.5', '5s', 'soon', "\u{665}", "5\n",
            'Tue, 10 Nov 2026 24:00:00 GMT', 'Tue, 10 Nov 2026 00:60:00 GMT', 'Tue, 10 Nov 2026 00:00:61 GMT', 'Tue, 31 Nov 2026 00:00:00 GMT',
            'Tue, 29 Feb 2026 00:00:00 GMT', 'Tue, 00 Nov 2026 00:00:00 GMT', 'Tue, 10 Nov 2026 00:00:05 UTC', 'tue, 10 Nov 2026 00:00:05 GMT',
            'Tue, 10 Nov 2026 00:00:05 +0000', 'Tue, 10 Nov 26 00:00:05 GMT', '10 Nov 2026 00:00:05 GMT', 'Tue, 10 Nov 2026 00:00:05 GMT.',
            'Tue, 10 Nov 2026 00:00:05.5 GMT', 'Tue, 10 Noo 2026 00:00:05 GMT',
        ] as $value) {
            yield "\"$value\"" => [$value];
        }
    }

    public function testADateAsksForTheRestOfTheSecond(): void
    {
        self::assertSame(4_750_000_000, Retry::readRetryAfter('Tue, 10 Nov 2026 00:00:05 GMT', self::NOW + 0.25));
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Attempt;
use LexQ\Outcome;

/**
 * Which failed attempt is sent again, and when.
 *
 * @internal
 */
final class Retry
{
    // The error codes that the retry table of the specification names. The client branches on these
    // and no others, and a code wins over the status it came with.
    private const string KEY_IN_USE = 'I-002';
    private const string KEY_SPENT = 'I-001';
    private const string QUOTA_EXCEEDED = 'B-008';
    public const string ACTION_FAILED = 'P-003';

    /** A second and a millisecond in nanoseconds. */
    private const int SECOND = 1_000_000_000;
    private const int MILLISECOND = 1_000_000;

    /** The three forms of a date that RFC 9110 has a recipient accept. */
    private const array DATES = [
        // IMF-fixdate, such as Sun, 06 Nov 1994 08:49:37 GMT
        '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (?<day>[0-9]{2}) (?<month>[A-Z][a-z]{2}) (?<year>[0-9]{4}) (?<hour>[0-9]{2}):(?<minute>[0-9]{2}):(?<second>[0-9]{2}) GMT$/D',
        // The form of RFC 850, such as Sunday, 06-Nov-94 08:49:37 GMT
        '/^(?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day, (?<day>[0-9]{2})-(?<month>[A-Z][a-z]{2})-(?<year>[0-9]{2}) (?<hour>[0-9]{2}):(?<minute>[0-9]{2}):(?<second>[0-9]{2}) GMT$/D',
        // The form of asctime() in C, such as Sun Nov  6 08:49:37 1994
        '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) (?<month>[A-Z][a-z]{2}) (?<day>[0-9]{2}| [0-9]) (?<hour>[0-9]{2}):(?<minute>[0-9]{2}):(?<second>[0-9]{2}) (?<year>[0-9]{4})$/D',
    ];
    private const array MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * Whether LexQ may have run the decision of a failed attempt: the attempt timed out, its
     * connection failed, or it got a 502 or 504 whose code the retry table does not name. A call
     * sends such an attempt again only once.
     */
    public static function mayHaveRun(Attempt $failed): bool
    {
        return match ($failed->outcome) {
            Outcome::Timeout, Outcome::Connection => true,
            Outcome::Response => in_array($failed->status, [502, 504], true) && $failed->errorCode !== self::KEY_IN_USE && !self::isFinal($failed),
        };
    }

    /**
     * Returns how many nanoseconds to wait before the next attempt, or null when the failed attempt
     * is not sent again.
     *
     * @param int $attempts how many attempts the call made so far
     * @param bool $resent whether the call used its one retry of an attempt that LexQ may have run
     * @param string $retryAfter the Retry-After of the answer, or an empty string
     * @param float $date the date now, as {@see Clock::date} gives it
     */
    public static function wait(Attempt $failed, int $attempts, bool $resent, string $retryAfter, float $date): ?int
    {
        return match (true) {
            self::mayHaveRun($failed) => $resent ? null : self::draw(Contract::BACKOFF_MS[$attempts - 1]),
            $failed->errorCode === self::KEY_IN_USE => self::draw(Contract::KEY_IN_USE_WAIT_MS),
            self::isFinal($failed) => null,
            $failed->status === 503 => self::draw(Contract::BACKOFF_MS[$attempts - 1]),
            $failed->status === 429 => self::readRetryAfter($retryAfter, $date) ?? self::draw(Contract::RATE_LIMIT_WAIT_MS),
            default => null,
        };
    }

    /**
     * Returns the wait that a Retry-After asks for, in nanoseconds, or null when the value is neither
     * a whole number of seconds nor an HTTP date. A date in the past asks for no wait.
     */
    public static function readRetryAfter(string $value, float $date): ?int
    {
        $value = trim($value, " \t");
        if (preg_match('/^[0-9]+$/D', $value) === 1) {
            $seconds = (float) $value;
        } else {
            $until = self::readDate($value, $date);
            if ($until === null) {
                return null;
            }
            $seconds = max(0.0, $until - $date);
        }
        // Longer than any deadline is long enough.
        return $seconds < 1e9 ? (int) ceil($seconds * self::SECOND) : PHP_INT_MAX;
    }

    /** Whether the retry table says never to send a request again that got this code. */
    private static function isFinal(Attempt $failed): bool
    {
        return in_array($failed->errorCode, [self::KEY_SPENT, self::QUOTA_EXCEEDED, self::ACTION_FAILED], true);
    }

    /**
     * Returns a random number of nanoseconds in a range of milliseconds. Being random, the wait keeps
     * clients that failed at the same moment from trying again at the same moment.
     *
     * @param array{int, int} $range
     */
    private static function draw(array $range): int
    {
        return random_int($range[0] * self::MILLISECOND, $range[1] * self::MILLISECOND);
    }

    /** Returns the seconds since 1970 of an HTTP date, or null when the value is none. */
    private static function readDate(string $value, float $date): ?int
    {
        foreach (self::DATES as $form) {
            if (preg_match($form, $value, $found) !== 1) {
                continue;
            }
            $now = new \DateTimeImmutable('@' . (int) $date);
            $twoDigits = strlen($found['year']) === 2;
            $year = (int) $found['year'] + ($twoDigits ? 100 * intdiv((int) $now->format('Y'), 100) : 0);
            $month = array_search($found['month'], self::MONTHS, true);
            $day = (int) $found['day'];
            // 60 is a leap second.
            if ($month === false || !checkdate($month + 1, $day, $year) || $found['hour'] > '23' || $found['minute'] > '59' || $found['second'] > '60') {
                return null;
            }
            $read = $now->setDate($year, $month + 1, $day)->setTime((int) $found['hour'], (int) $found['minute'], (int) $found['second']);
            if ($twoDigits && $read > $now->modify('+50 years')) {
                // A date that appears to be more than 50 years ahead is in the most recent past
                // year with those two digits.
                $read = $read->modify('-100 years');
            }
            return $read->getTimestamp();
        }
        return null;
    }
}

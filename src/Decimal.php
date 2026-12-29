<?php

declare(strict_types=1);

namespace LexQ;

/**
 * A number with every digit it was written with.
 *
 * Each number in the facts, contexts, and traces of a {@see Decision} is one and holds the text LexQ
 * wrote, so 1.50 stays 1.50. In the facts and contexts of a call, it goes out as its text. Use one
 * to send an exact amount: a float holds only about 15 digits reliably.
 *
 * Compare two with {@see equals} or {@see compare}. The operators ==, <, and > of PHP can make floats
 * of the texts, and then treat two different long amounts as equal.
 */
final readonly class Decimal implements \JsonSerializable, \Stringable
{
    private const string JSON_NUMBER = '/^-?(?:0|[1-9][0-9]*+)(?:\.[0-9]++)?(?:[eE][+-]?[0-9]++)?$/D';

    /** How many digits of any value an int holds. */
    private const int INT_DIGITS = 18;

    /**
     * @param string $text a number as JSON writes it, such as 150000, 1.50, or 1E+400
     *
     * @throws \InvalidArgumentException when the text is not such a number
     */
    public function __construct(#[\SensitiveParameter] private string $text)
    {
        self::check($text);
    }

    /** Returns the text of the number. */
    public function __toString(): string
    {
        return $this->text;
    }

    /** Whether the two numbers have the same value, as 20 and 20.0 do. */
    public function equals(#[\SensitiveParameter] self $other): bool
    {
        return $this->compare($other) === 0;
    }

    /** Returns -1, 0, or 1 when this number is less than, equal to, or greater than the other. */
    public function compare(#[\SensitiveParameter] self $other): int
    {
        [$sign, $power, $digits] = $this->parts();
        [$otherSign, $otherPower, $otherDigits] = $other->parts();
        if ($sign !== $otherSign) {
            return $sign <=> $otherSign;
        }
        return $sign * (self::compareWhole($power, $otherPower) ?: strcmp($digits, $otherDigits) <=> 0);
    }

    /**
     * Returns the text of the number, so json_encode() writes it as a string. It has no way to
     * write a number whose digits neither an int nor a float holds.
     */
    public function jsonSerialize(): string
    {
        return $this->text;
    }

    /** @return array{text: string} */
    public function __serialize(): array
    {
        return ['text' => $this->text];
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        $text = $data['text'] ?? null;
        // The text goes into a request as it is, so it must be a number however this object is made.
        $this->text = self::check(is_string($text) ? $text : '');
    }

    private static function check(#[\SensitiveParameter] string $text): string
    {
        if (preg_match(self::JSON_NUMBER, $text) !== 1) {
            throw new \InvalidArgumentException('A Decimal must be a number as JSON writes it, such as 150000, 1.50, or 1E+400');
        }
        return $text;
    }

    /**
     * Returns the sign, a power of ten, and the digits of the number, whose value is the sign times
     * 0.digits times that power. The digits neither start nor end with a zero, so two numbers of
     * equal value have equal parts. No zero is written out for an exponent, whatever its size.
     *
     * @return array{int, string, string}
     */
    private function parts(): array
    {
        preg_match('/^(-?)([0-9]++)(?:\.([0-9]++))?(?:[eE]\+?(-?)0*+([0-9]*+))?$/D', $this->text, $found);
        [, $minus, $whole, $fraction, $exponentMinus, $exponent] = $found + ['', '', '', '', '', ''];
        $all = $whole . $fraction;
        $digits = trim($all, '0');
        if ($digits === '') {
            return [0, '0', ''];
        }
        // How many places the point moves to stand before the first digit that is not zero.
        $places = strlen($whole) - strspn($all, '0');
        $power = match (true) {
            strlen($exponent) <= self::INT_DIGITS => (string) ((int) ($exponentMinus . $exponent) + $places),
            $exponentMinus === '' => self::add($exponent, $places),
            default => '-' . self::add($exponent, -$places),
        };
        return [$minus === '' ? 1 : -1, $power, $digits];
    }

    /** Adds a number of places to a whole number that has more digits than an int holds. */
    private static function add(string $whole, int $more): string
    {
        $limit = 10 ** self::INT_DIGITS;
        $first = substr($whole, 0, -self::INT_DIGITS);
        $last = (int) substr($whole, -self::INT_DIGITS) + $more;
        if ($last < 0 || $last >= $limit) {
            // The digits in front change by one. That turns 9s at their end into 0s, or 0s into 9s.
            [$step, $before, $after] = $last < 0 ? [-1, '0', '9'] : [1, '9', '0'];
            $kept = rtrim($first, $before);
            $first = substr($kept, 0, -1) . ((int) substr($kept, -1) + $step) . str_repeat($after, strlen($first) - strlen($kept));
            $last -= $step * $limit;
        }
        return ltrim($first . sprintf('%018d', $last), '0');
    }

    /** Compares two whole numbers of any length, written without leading zeros. */
    private static function compareWhole(string $a, string $b): int
    {
        $negative = $a[0] === '-';
        if ($negative !== ($b[0] === '-')) {
            return $negative ? -1 : 1;
        }
        $order = strlen($a) <=> strlen($b) ?: strcmp($a, $b) <=> 0;
        return $negative ? -$order : $order;
    }
}

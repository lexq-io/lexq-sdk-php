<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Decimal;

/**
 * Reads the body of an answer. json_decode() makes a float of a number with a fraction, and so
 * loses digits, and it refuses a string that holds an unpaired surrogate.
 *
 * @internal
 */
final class JsonReader
{
    private const string SPACE = " \t\n\r";
    private const string HEX = '0123456789abcdefABCDEF';
    private const array ESCAPES = ['"' => '"', '\\' => '\\', '/' => '/', 'b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t"];

    /** In how many levels of nesting the reader notes which arrays were objects. */
    private const int NOTED = 3;

    /** The longest key that a path holds. The paths that anyone asks about have shorter ones. */
    private const int LONGEST_STEP = 64;

    /** The memory is checked each time that what was read can have taken this much more. */
    private const int STRIDE = 1 << 20;

    /**
     * The most that a value takes with its key and its place in an array, apart from their text,
     * which takes at most twice its length. An array with a note can take more, but then it holds
     * another value that takes less.
     */
    private const int VALUE = 1 << 9;

    /** What PHP takes for each entry of an array with keys, and of a list. */
    public const int KEYED_ENTRY = 40;
    private const int LIST_ENTRY = 16;

    /** An array with keys that has this many entries gets a hash table, if PHP gave it none. */
    private const int HASHED = 1 << 10;

    /**
     * The least that a value takes, with its place in an array, if PHP's cycle collector goes
     * through it: a short text, or a reference.
     */
    private const int HELD = 48;

    /** Digits, at most one more than a number may have, so that PHP never copies millions of them. */
    private const string DIGITS = '[0-9]{1,' . (Contract::MAX_RESPONSE_NUMBER_LENGTH + 1) . '}+';
    private const string NUMBER = '/\G-?(?:0|(?!0)' . self::DIGITS . ')(?:\.' . self::DIGITS . ')?(?:[eE][+-]?' . self::DIGITS . ')?/';

    /**
     * The document. Objects and lists are arrays, each number is a {@see Decimal}, and an escape of
     * an unpaired surrogate is the three bytes that {@see JsonWriter} writes as the same escape.
     */
    public readonly mixed $value;

    /**
     * What the arrays in the first levels were, by their level and path: { for an object, [{ for a
     * list of nothing but objects, and [ for any other list. An array does not tell by itself, since
     * both {} and [] become an empty one.
     *
     * @var array<string, string>
     */
    private array $kinds = [];

    private int $at = 0;

    /** What the values can have taken when the memory is checked next. */
    private int $nextCheck = self::STRIDE;

    /** How many values began. */
    private int $values = 0;

    /** How many places are taken in PHP's table of all objects, as far as the numbers show. */
    private int $objects = 0;

    /** How many values the script can hold besides the answer, by the memory that it used before. */
    private readonly int $held;

    /** Whether the body has a tab or a line break, which JSON allows between values but not in a string. */
    private readonly bool $hasBreaks;

    /** @throws Unreadable when the body is not JSON or is past a limit */
    public function __construct(#[\SensitiveParameter] private readonly string $body)
    {
        // No control character but a tab or a line break has a place in JSON, not even in a string.
        // The match fails for a body that is not UTF-8.
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u', $body) !== 0) {
            throw self::notJson();
        }
        $this->held = intdiv(memory_get_usage() - strlen($body), self::HELD);
        $this->hasBreaks = strcspn($body, "\t\n\r") < strlen($body);
        $this->value = $this->value(1, '');
        $this->space();
        if ($this->at < strlen($body)) {
            throw self::notJson();
        }
    }

    /**
     * Whether an array was an object.
     *
     * @param string ...$path the keys that lead to the array, at most two
     */
    public function isObject(string ...$path): bool
    {
        return $this->kind($path) === '{';
    }

    /**
     * Whether an array was a list of nothing but objects.
     *
     * @param string ...$path the keys that lead to the array, at most two
     */
    public function isListOfObjects(string ...$path): bool
    {
        return $this->kind($path) === '[{';
    }

    /** @param array<string> $path */
    private function kind(array $path): string
    {
        return $this->kinds[implode('/', [count($path) + 1, ...$path])] ?? '';
    }

    /**
     * Notes what an array was. Its level keeps the path of an array apart from that of another whose
     * key has a slash in it.
     */
    private function note(int $level, string $path, string $kind): void
    {
        if ($level <= self::NOTED) {
            $this->checkGrowth(count($this->kinds), self::KEYED_ENTRY);
            $this->kinds["$level$path"] = $kind;
        }
    }

    /**
     * Reads one value.
     *
     * @param int $level the level of nesting that the value takes if it is an object or a list
     * @param string $path the keys that lead to the value, each after a slash, where they are noted
     */
    private function value(int $level, string $path): mixed
    {
        $this->values++;
        $this->checkProgress();
        $this->space();
        switch ($this->body[$this->at] ?? '') {
            case '"':
                $this->at++;
                return $this->text();
            case '{':
                return $this->object($level, $path);
            case '[':
                return $this->list($level, $path);
            case 't':
                return $this->word('true', true);
            case 'f':
                return $this->word('false', false);
            case 'n':
                return $this->word('null', null);
            default:
                return $this->number();
        }
    }

    /** @return array<array-key, mixed> */
    private function object(int $level, string $path): array
    {
        $this->nest($level);
        $object = [];
        if (!$this->next('}')) {
            do {
                if (!$this->next('"')) {
                    throw self::notJson();
                }
                $key = $this->text();
                if (!$this->next(':')) {
                    throw self::notJson();
                }
                $step = strlen($key) > self::LONGEST_STEP ? '?' : $key;
                $value = $this->value($level + 1, $level < self::NOTED ? "$path/$step" : '');
                if (count($object) === self::HASHED) {
                    // An array with integer keys alone may have no hash table, and can then grow at
                    // any of them. A text key gives it one for good, which grows only when it is
                    // full. This key is not UTF-8, so the body cannot hold it.
                    $object["\xff"] = null;
                    unset($object["\xff"]);
                }
                $this->checkGrowth(count($object), self::KEYED_ENTRY);
                // The last value of a repeated key counts.
                $object[$key] = $value;
            } while ($this->next(','));
            if (!$this->next('}')) {
                throw self::notJson();
            }
        }
        $this->note($level, $path, '{');
        return $object;
    }

    /** @return list<mixed> */
    private function list(int $level, string $path): array
    {
        $this->nest($level);
        $list = [];
        $onlyObjects = true;
        if (!$this->next(']')) {
            do {
                $this->space();
                $onlyObjects = $onlyObjects && ($this->body[$this->at] ?? '') === '{';
                // No one asks about an array in a list, so its path does not say which one it is.
                $value = $this->value($level + 1, '');
                $this->checkGrowth(count($list), self::LIST_ENTRY);
                $list[] = $value;
            } while ($this->next(','));
            if (!$this->next(']')) {
                throw self::notJson();
            }
        }
        $this->note($level, $path, $onlyObjects ? '[{' : '[');
        return $list;
    }

    private function number(): Decimal
    {
        if (preg_match(self::NUMBER, $this->body, $found, 0, $this->at) !== 1) {
            throw self::notJson();
        }
        $length = strlen($found[0]);
        if ($length > Contract::MAX_RESPONSE_NUMBER_LENGTH) {
            throw new Unreadable(' with a number longer than ' . Contract::MAX_RESPONSE_NUMBER_LENGTH . ' characters');
        }
        $this->at += $length;
        $number = new Decimal($found[0]);
        // The number of an object is its place in the table of all objects, counted from 0.
        $this->objects = max($this->objects, spl_object_id($number) + 1);
        return $number;
    }

    /** Reads the rest of a string, after its opening quote. */
    private function text(): string
    {
        $text = '';
        while (true) {
            $length = strcspn($this->body, '"\\', $this->at);
            $this->checkProgress(strlen($text), $length);
            $part = substr($this->body, $this->at, $length);
            if ($this->hasBreaks && strcspn($part, "\t\n\r") < $length) {
                throw self::notJson();
            }
            $this->at += $length + 1;
            if (($this->body[$this->at - 1] ?? '') === '"') {
                return $text . $part;
            }
            $text .= $part;
            // To add the escape can take another copy of the text, so the part must not stay.
            unset($part);
            $text .= $this->escape();
        }
    }

    /** Reads the rest of an escape, after its backslash, and returns what it stands for. */
    private function escape(): string
    {
        $escape = $this->body[$this->at] ?? '';
        $this->at++;
        if ($escape !== 'u') {
            return self::ESCAPES[$escape] ?? throw self::notJson();
        }
        $unit = $this->unit($this->at) ?? throw self::notJson();
        $this->at += 4;
        if ($unit >> 10 === 0xd800 >> 10 && substr($this->body, $this->at, 2) === '\u') {
            $low = $this->unit($this->at + 2);
            if ($low !== null && $low >> 10 === 0xdc00 >> 10) {
                $this->at += 6;
                return self::character(0x10000 + ($unit - 0xd800 << 10) + $low - 0xdc00);
            }
        }
        return self::character($unit);
    }

    /** Returns the code unit that the four hexadecimal digits there give, or null without four. */
    private function unit(int $at): ?int
    {
        return strspn($this->body, self::HEX, $at, 4) === 4 ? (int) hexdec(substr($this->body, $at, 4)) : null;
    }

    /** Returns the UTF-8 bytes of a code point, and the three bytes of the same scheme for a surrogate. */
    private static function character(int $point): string
    {
        return match (true) {
            $point < 0x80 => chr($point),
            $point < 0x800 => chr(0xc0 | $point >> 6) . chr(0x80 | $point & 0x3f),
            $point < 0x10000 => chr(0xe0 | $point >> 12) . chr(0x80 | $point >> 6 & 0x3f) . chr(0x80 | $point & 0x3f),
            default => chr(0xf0 | $point >> 18) . chr(0x80 | $point >> 12 & 0x3f) . chr(0x80 | $point >> 6 & 0x3f) . chr(0x80 | $point & 0x3f),
        };
    }

    /**
     * @template T of bool|null
     *
     * @param T $value
     *
     * @return T
     */
    private function word(string $word, ?bool $value): ?bool
    {
        if (substr($this->body, $this->at, strlen($word)) !== $word) {
            throw self::notJson();
        }
        $this->at += strlen($word);
        return $value;
    }

    /** Skips the white space that JSON allows. */
    private function space(): void
    {
        $this->at += strspn($this->body, self::SPACE, $this->at);
    }

    /** Skips white space, and then one byte if it is the given one. Returns whether it was. */
    private function next(string $byte): bool
    {
        $this->space();
        if (($this->body[$this->at] ?? '') !== $byte) {
            return false;
        }
        $this->at++;
        return true;
    }

    /** Begins an object or a list. */
    private function nest(int $level): void
    {
        if ($level > Contract::MAX_RESPONSE_NESTING_DEPTH) {
            throw new Unreadable(' with a body nested deeper than ' . Contract::MAX_RESPONSE_NESTING_DEPTH . ' levels');
        }
        $this->at++;
    }

    /**
     * Checks the memory once in each stride.
     *
     * @param int $text how long the text read so far is, when the next bytes belong to a text
     * @param int $part how long its next part is
     */
    private function checkProgress(int $text = 0, int $part = 0): void
    {
        $taken = 2 * ($this->at + $part) + self::VALUE * $this->values;
        if ($taken >= $this->nextCheck) {
            $this->nextCheck = $taken + self::STRIDE;
            // The part takes its length, and to add it to the text can take the length of both.
            $this->checkMemory($text + 2 * $part + self::STRIDE);
        }
    }

    /**
     * Checks the memory right before an entry goes into an array that has this many. When they fill
     * the array, PHP doubles it.
     */
    private function checkGrowth(int $count, int $entry): void
    {
        if (($count & $count - 1) === 0) {
            $this->checkMemory(2 * $count * $entry);
        }
    }

    private function checkMemory(int $bytes): void
    {
        if ($bytes >= Memory::LITTLE && !$this->hasRoom($bytes)) {
            throw new Unreadable(Memory::SHORT);
        }
    }

    /**
     * Whether the script can take this many more bytes, and after that what PHP can take by itself:
     * 8 bytes for each value when its cycle collector runs, and a table of all objects with twice
     * the places, 8 bytes each, when the one there is full.
     */
    public function hasRoom(int $bytes): bool
    {
        // No more values than this come before the next check.
        $coming = intdiv(self::STRIDE, self::VALUE);
        $places = 1 << 10;
        while ($places < $this->objects) {
            $places *= 2;
        }
        $next = $places - $this->objects <= $coming ? 2 * $places : 0;
        // The arrays and the numbers of an answer count toward what starts the collector, and it
        // then goes through what the script holds as well. PHP counts them even while the script
        // has turned the collector off, and starts it soon after the script turns it on again. In a
        // script that never does, an answer can be refused without need. Where php.ini turned the
        // collector off, the threshold is 0.
        ['roots' => $roots, 'threshold' => $enough] = gc_status();
        $held = $enough > 0 && $roots + 2 * $coming >= $enough ? $this->held : 0;
        return Memory::hasRoom($bytes, 8 * ($this->values + $held + $next));
    }

    private static function notJson(): Unreadable
    {
        return new Unreadable(' with a body that is not JSON');
    }
}

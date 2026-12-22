<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Decimal;

/**
 * Writes the body of a request. It runs no method of the caller's own classes.
 *
 * @internal
 */
final class JsonWriter
{
    /** JSON.stringify of JavaScript writes strings the same way, with only the escapes JSON needs. */
    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    private string $body = '';

    /** Where the value being written is: in the facts or in the contexts. */
    private string $root = '';

    /**
     * The key path of the value being written: under each level of nesting, a key of the object or an
     * index of the list there.
     *
     * @var array<int, string|int>
     */
    private array $path = [];

    private function __construct() {}

    /**
     * Returns the body with the facts, and with the contexts unless they are null.
     *
     * @param array<array-key, mixed>|\stdClass $facts
     * @param array<array-key, mixed>|\stdClass|null $contexts
     *
     * @throws Refusal when a value cannot go out as it is
     */
    public static function write(#[\SensitiveParameter] array|\stdClass $facts, #[\SensitiveParameter] array|\stdClass|null $contexts): string
    {
        $writer = new self();
        // The body's outermost braces are the first level, so the facts are the second.
        $writer->body = '{"facts":';
        $writer->root = 'facts';
        $writer->object($facts, 2);
        if ($contexts !== null) {
            $writer->body .= ',"contexts":';
            $writer->root = 'contexts';
            $writer->object($contexts, 2);
        }
        return $writer->body . '}';
    }

    /** Writes one value. $level is the level of nesting it takes if it is an object or a list. */
    private function value(#[\SensitiveParameter] mixed $value, int $level): void
    {
        match (true) {
            is_string($value) => $this->text($value, $level),
            is_int($value) => $this->body .= $value,
            is_array($value) => array_is_list($value) ? $this->list($value, $level) : $this->object($value, $level),
            $value === null => $this->body .= 'null',
            is_bool($value) => $this->body .= $value ? 'true' : 'false',
            is_float($value) => $this->float($value, $level),
            // PHP has the class BcMath\Number from version 8.4 on, and it is final.
            $value instanceof Decimal, $value instanceof \Stringable && $value::class === 'BcMath\Number' => $this->body .= $value,
            $value instanceof \stdClass => $this->object($value, $level),
            default => throw $this->refusal(self::unsent($value), $level),
        };
    }

    /** @param array<array-key, mixed>|\stdClass $object */
    private function object(#[\SensitiveParameter] array|\stdClass $object, int $level): void
    {
        $this->nest($level);
        // A class that extends stdClass can have private properties, and the cast below would show them.
        if ($object instanceof \stdClass && $object::class !== \stdClass::class) {
            throw $this->refusal(self::unsent($object), $level);
        }
        // A list that lost its order, or a value after the first one, as in array_filter(), keeps
        // integer keys, 0 among them.
        if (is_array($object) && !array_is_list($object) && array_key_exists(0, $object) && array_filter(array_keys($object), is_string(...)) === []) {
            throw $this->refusal('has integer keys with a gap or out of order, so the client cannot tell a list from an object. Send array_values() of it, or cast it to an object', $level);
        }
        $this->body .= '{';
        $comma = '';
        foreach ((array) $object as $key => $value) {
            // PHP keeps a key such as "5" as an integer.
            $key = (string) $key;
            $this->path[$level] = $key;
            $this->body .= $comma;
            $this->text($key, $level + 1);
            $this->body .= ':';
            $this->value($value, $level + 1);
            $comma = ',';
        }
        $this->body .= '}';
    }

    /** @param list<mixed> $list */
    private function list(#[\SensitiveParameter] array $list, int $level): void
    {
        $this->nest($level);
        $this->body .= '[';
        $comma = '';
        foreach ($list as $index => $value) {
            $this->path[$level] = $index;
            $this->body .= $comma;
            $this->value($value, $level + 1);
            $comma = ',';
        }
        $this->body .= ']';
    }

    private function text(#[\SensitiveParameter] string $text, int $level): void
    {
        try {
            $this->body .= json_encode($text, self::FLAGS);
        } catch (\JsonException) {
            $this->textWithSurrogates($text, $level);
        }
    }

    /** Writes a string that json_encode() does not take, because it is not UTF-8. */
    private function textWithSurrogates(#[\SensitiveParameter] string $text, int $level): void
    {
        if (preg_match('/\xed[\xa0-\xaf][\x80-\xbf]\xed[\xb0-\xbf]/', $text) === 1) {
            throw $this->refusal('holds a high surrogate followed by a low one, which LexQ reads as one character', $level);
        }
        $this->body .= '"';
        foreach (preg_split('/(' . Text::SURROGATE . ')/', $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $at => $part) {
            try {
                // What the pattern found comes between the parts it split the text into.
                $this->body .= $at % 2 === 1 ? Text::escapedSurrogate($part) : substr(json_encode($part, self::FLAGS), 1, -1);
            } catch (\JsonException) {
                throw $this->refusal('holds bytes that are not UTF-8, which JSON cannot carry', $level);
            }
        }
        $this->body .= '"';
    }

    private function float(#[\SensitiveParameter] float $number, int $level): void
    {
        if (!is_finite($number)) {
            throw $this->refusal('is ' . (is_nan($number) ? 'NaN' : ($number > 0 ? 'Infinity' : '-Infinity')) . ', which JSON cannot carry', $level);
        }
        // The shortest text that reads back as the same float. The precision -1 asks for it whatever
        // the ini setting precision is, and h, unlike g, leaves the locale alone.
        $this->body .= sprintf('%.*h', -1, $number);
    }

    private function nest(int $level): void
    {
        if ($level > Contract::MAX_REQUEST_NESTING_DEPTH) {
            throw $this->refusal('would nest the request body more than ' . Contract::MAX_REQUEST_NESTING_DEPTH . ' levels deep', $level);
        }
    }

    private static function unsent(#[\SensitiveParameter] mixed $value): string
    {
        $type = get_debug_type($value);
        // The name of a class can be long or hold any byte from 0x80 on.
        return strlen($type) <= 200 && preg_match('/^[ -~]+$/D', $type) === 1
            ? "has type $type, which the client does not send"
            : 'has a type the client does not send';
    }

    /** Returns the refusal of a value, or of a key, that takes this level of nesting. */
    private function refusal(string $problem, int $level): Refusal
    {
        $path = $this->root;
        foreach ($this->path as $at => $step) {
            if ($at < $level) {
                $path .= is_int($step) ? "[$step]" : ".$step";
            }
        }
        return new Refusal(Text::escaped($path, Contract::MAX_KEY_PATH_LENGTH) . " $problem");
    }
}

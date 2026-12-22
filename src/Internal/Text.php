<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Text that the client did not write, such as LexQ's message or a key of the facts, made fit for
 * one line of a log.
 *
 * A string can hold an unpaired surrogate as the three bytes that UTF-8's scheme gives it, such as
 * "\xed\xa0\x80" for U+D800. {@see JsonReader} reads one as these bytes, though they are not UTF-8.
 *
 * @internal
 */
final class Text
{
    /** An unpaired surrogate, for a pattern without the u modifier. */
    public const string SURROGATE = '\xed[\xa0-\xbf][\x80-\xbf]';

    /**
     * Characters that would break the line they are on or change how it reads: control characters
     * (Cc) such as a line feed, format characters (Cf) such as a right-to-left override, and line
     * and paragraph separators (Zl and Zp). A code point that PCRE's Unicode tables do not assign
     * (Cn) counts as one, because a later version of Unicode can make it a format character.
     */
    private const string UNPRINTABLE = '\p{Cc}\p{Cf}\p{Cn}\p{Zl}\p{Zp}';

    /**
     * Returns the text with each run of unprintable characters and unpaired surrogates made one
     * space, the spaces at either end removed, and the rest cut to $longest UTF-16 code units. Apart
     * from surrogates, the text must be UTF-8.
     */
    public static function oneLine(string $text, int $longest): string
    {
        $text = (string) preg_replace('/' . self::SURROGATE . '/', "\0", $text);
        $text = (string) preg_replace('/[' . self::UNPRINTABLE . ']+/u', ' ', $text);
        // The lookbehind lets each run of spaces be tried from its start only.
        return self::cut((string) preg_replace('/^\p{Zs}+|(?<!\p{Zs})\p{Zs}++$/Du', '', $text), $longest);
    }

    /**
     * Returns the text with each unprintable character and unpaired surrogate written as a \uXXXX
     * escape, one for each UTF-16 code unit, and with U+FFFD in place of other bytes that are not
     * UTF-8. The result is cut to $longest UTF-16 code units.
     */
    public static function escaped(string $text, int $longest): string
    {
        // A character takes at most four bytes, so what follows these bytes would be cut anyway.
        $text = substr($text, 0, 4 * $longest + 4);
        $text = (string) preg_replace_callback('/' . self::SURROGATE . '/', static fn(array $found): string => self::escapedSurrogate($found[0]), $text);
        $text = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        assert(is_string($text));
        $text = (string) preg_replace_callback('/[' . self::UNPRINTABLE . ']/u', static function (array $found): string {
            // json_encode gives some ASCII controls a short escape, such as \n.
            return strlen($found[0]) === 1 ? sprintf('\u%04x', ord($found[0])) : trim(json_encode($found[0], JSON_THROW_ON_ERROR), '"');
        }, $text);
        return self::cut($text, $longest);
    }

    /** Returns the \uXXXX escape of an unpaired surrogate, given as its three bytes. */
    public static function escapedSurrogate(string $bytes): string
    {
        return sprintf('\u%04x', 0xd000 | (ord($bytes[1]) & 0x3f) << 6 | ord($bytes[2]) & 0x3f);
    }

    /**
     * Returns UTF-8 text cut to at most $longest UTF-16 code units, with ... where it was cut. A cut
     * never splits a character that takes two code units, and the ... is not counted.
     */
    private static function cut(string $text, int $longest): string
    {
        $units = 0;
        for ($at = 0; $at < strlen($text); $at += $size) {
            $lead = ord($text[$at]);
            $size = match (true) {
                $lead < 0x80 => 1,
                $lead < 0xe0 => 2,
                $lead < 0xf0 => 3,
                default => 4,
            };
            $units += $size === 4 ? 2 : 1;
            if ($units > $longest) {
                return substr($text, 0, $at) . '...';
            }
        }
        return $text;
    }
}

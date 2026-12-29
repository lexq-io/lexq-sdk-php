<?php

/*
 * Writes src/Internal/Contract.php from spec/values.json, the values of the LexQ SDK specification.
 * A test fails when that file is not what this script writes. Run it from anywhere:
 *
 *     php scripts/generate-contract.php
 */

declare(strict_types=1);

namespace LexQ\Scripts;

/** A value of spec/values.json that the client uses. */
final readonly class Value
{
    /**
     * @param string $key its name in spec/values.json
     * @param string $name its name in Contract.php
     * @param callable(mixed): ?string $write returns the value as PHP, or null when the value in
     *     spec/values.json does not have the form it needs
     * @param string $is what the value is, for the comment
     */
    public function __construct(
        public string $key,
        public string $name,
        public mixed $write,
        public string $is,
    ) {}
}

/**
 * The LexQ constants that the client uses.
 *
 * @return list<Value>
 */
function constants(): array
{
    return [
        new Value('MAX_REQUEST_NESTING_DEPTH', 'MAX_REQUEST_NESTING_DEPTH', number(...), "How many levels of objects and lists a request body may nest, counting the body's outermost braces. LexQ refuses a deeper one."),
    ];
}

/**
 * Every default of the specification.
 *
 * @return list<Value>
 */
function defaults(): array
{
    return [
        new Value('baseUrl', 'DEFAULT_BASE_URL', address(...), 'Where calls go unless the client is given another base URL.'),
        new Value('deadlineMs', 'DEFAULT_DEADLINE_MS', number(...), 'The deadline for a call. It covers every attempt and every wait between attempts.'),
        new Value('attemptTimeoutMs', 'DEFAULT_ATTEMPT_TIMEOUT_MS', number(...), 'The timeout for one attempt while retries are on.'),
        new Value('maxAttempts', 'MAX_ATTEMPTS', number(...), 'The most attempts a call makes, counting the first.'),
        new Value('backoff', 'BACKOFF_MS', waits(...), 'The wait before the next attempt, from the shortest to the longest: the first range after the first failed attempt, the second after the second, and so on.'),
        new Value('rateLimitWait', 'RATE_LIMIT_WAIT_MS', wait(...), 'The wait after a 429 that has no Retry-After, from the shortest to the longest.'),
        new Value('keyInUseWait', 'KEY_IN_USE_WAIT_MS', wait(...), 'The wait after I-002, from the shortest to the longest.'),
        new Value('breakerThreshold', 'DEFAULT_BREAKER_THRESHOLD', number(...), 'How many counted calls in a row open the breaker.'),
        new Value('breakerCooldownMs', 'DEFAULT_BREAKER_COOLDOWN_MS', number(...), 'How long the breaker stays open before it lets a trial call through.'),
        new Value('maxResponseBytes', 'MAX_RESPONSE_BYTES', number(...), 'The largest response body the client reads, in bytes.'),
        new Value('maxResponseNestingDepth', 'MAX_RESPONSE_NESTING_DEPTH', number(...), "How many levels of objects and lists a response body may nest, counting the body's outermost braces."),
        new Value('maxResponseNumberLength', 'MAX_RESPONSE_NUMBER_LENGTH', number(...), 'The longest number a response body may hold, in characters as the body writes it.'),
        new Value('maxMessageLength', 'MAX_MESSAGE_LENGTH', number(...), "The longest part of LexQ's message that an error message keeps, in UTF-16 code units."),
        new Value('maxKeyPathLength', 'MAX_KEY_PATH_LENGTH', number(...), 'The longest key path that an error message keeps, in UTF-16 code units.'),
        new Value('maxErrorCodeLength', 'MAX_ERROR_CODE_LENGTH', number(...), 'The longest errorCode that an error keeps, in characters.'),
        new Value('maxTraceIdLength', 'MAX_TRACE_ID_LENGTH', number(...), 'The longest trace ID of a failed execution that an error keeps, in characters.'),
    ];
}

/**
 * Returns Contract.php for the text of spec/values.json. Fails when the text lacks a value this
 * file lists, when one has another form, or when it holds a default this file does not list.
 */
function render(string $source): string
{
    $values = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
    $constants = is_array($values) && is_array($values['constants'] ?? null) ? $values['constants'] : [];
    $defaults = is_array($values) && is_array($values['defaults'] ?? null) ? $values['defaults'] : [];
    foreach (array_diff_key($defaults, array_column(defaults(), 'key', 'key')) as $key => $_) {
        throw new \RuntimeException("spec/values.json: this script does not list the default $key");
    }
    $written = [];
    foreach ([[constants(), $constants], [defaults(), $defaults]] as [$listed, $given]) {
        foreach ($listed as $value) {
            $php = ($value->write)($given[$value->key] ?? null);
            if ($php === null) {
                throw new \RuntimeException("spec/values.json: $value->key is missing or has another form than this script reads");
            }
            $type = match ($php[0]) {
                "'" => 'string',
                '[' => 'array',
                default => 'int',
            };
            $written[] = comment($value->is) . "    public const $type $value->name = $php;\n";
        }
    }
    return <<<'PHP'
        <?php

        // Generated by scripts/generate-contract.php from spec/values.json. Do not edit.

        declare(strict_types=1);

        namespace LexQ\Internal;

        /**
         * The values of the LexQ SDK specification that the client uses.
         *
         * @internal
         */
        final class Contract
        {

        PHP . implode("\n", $written) . "}\n";
}

function address(mixed $value): ?string
{
    return is_string($value) && preg_match('~^https://[a-z.]+$~D', $value) === 1 ? "'$value'" : null;
}

function number(mixed $value): ?string
{
    return is_int($value) && $value > 0 ? (string) $value : null;
}

function wait(mixed $value): ?string
{
    if (!is_array($value)) {
        return null;
    }
    $shortest = $value['minMs'] ?? null;
    $longest = $value['maxMs'] ?? null;
    return is_int($shortest) && is_int($longest) && $shortest > 0 && $shortest <= $longest ? "[$shortest, $longest]" : null;
}

function waits(mixed $value): ?string
{
    if (!is_array($value) || $value === []) {
        return null;
    }
    $waits = array_map(wait(...), $value);
    return in_array(null, $waits, true) ? null : '[' . implode(', ', $waits) . ']';
}

/** Returns the text as a doc comment with lines of at most 100 characters. */
function comment(string $text): string
{
    if (strlen($text) <= 100 - strlen('    /**  */')) {
        return "    /** $text */\n";
    }
    return "    /**\n     * " . wordwrap($text, 100 - strlen('     * '), "\n     * ") . "\n     */\n";
}

if (get_included_files()[0] === __FILE__) {
    $root = dirname(__DIR__);
    file_put_contents("$root/src/Internal/Contract.php", render((string) file_get_contents("$root/spec/values.json")));
}

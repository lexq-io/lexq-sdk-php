<?php

declare(strict_types=1);

namespace LexQ\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function LexQ\Scripts\render;

require_once dirname(__DIR__) . '/scripts/generate-contract.php';

final class GenerateContractTest extends TestCase
{
    private static function values(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/spec/values.json');
    }

    public function testContractIsWhatTheScriptWrites(): void
    {
        self::assertStringEqualsFile(
            dirname(__DIR__) . '/src/Internal/Contract.php',
            render(self::values()),
            'Run php scripts/generate-contract.php',
        );
    }

    #[DataProvider('otherForms')]
    public function testValuesOfAnotherFormFail(string $old, string $new, string $message): void
    {
        self::assertSame(1, substr_count(self::values(), $old));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote("spec/values.json: $message", '/') . '$/D');
        render(str_replace($old, $new, self::values()));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function otherForms(): iterable
    {
        $other = 'is missing or has another form than this script reads';
        $attempts = '"maxAttempts": 4,';
        yield 'a default that the script does not list' => [$attempts, "$attempts \"maxTries\": 4,", 'this script does not list the default maxTries'];
        yield 'a missing default' => [$attempts, '', "maxAttempts $other"];
        yield 'a number that is zero' => [$attempts, '"maxAttempts": 0,', "maxAttempts $other"];
        yield 'a number that is a string' => [$attempts, '"maxAttempts": "4",', "maxAttempts $other"];
        yield 'a base URL without https' => ['"https://api.lexq.io"', '"http://api.lexq.io"', "baseUrl $other"];
        yield 'a range that ends before it starts' => ['"maxMs": 100', '"maxMs": 10', "backoff $other"];
        yield 'a missing constant' => ['"MAX_REQUEST_NESTING_DEPTH": 32,', '', "MAX_REQUEST_NESTING_DEPTH $other"];
    }
}

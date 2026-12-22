<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Decimal;
use LexQ\Tests\Support\CallTestCase;
use LexQ\Tests\Support\FakeLexQ;
use PHPUnit\Framework\Attributes\DataProvider;

/** README.md. A file of its own holds its example, so that PHPStan reads the example and a test runs it. */
final class ReadmeTest extends CallTestCase
{
    private const string EXAMPLE = __DIR__ . '/Readme/checkout.php';

    /** @return list<string> */
    private static function found(string $pattern): array
    {
        preg_match_all($pattern, (string) file_get_contents(dirname(__DIR__) . '/README.md'), $found);
        return $found[1];
    }

    public function testTheExampleIsTheOneThatRunsHere(): void
    {
        self::assertSame([file_get_contents(self::EXAMPLE)], self::found('/^```php\n(.*?)^```$/ms'));
    }

    #[DataProvider('answers')]
    public function testTheExample(string $answer, ?string $charged): void
    {
        putenv('LEXQ_API_KEY=' . self::API_KEY);
        try {
            require_once self::EXAMPLE;
        } finally {
            putenv('LEXQ_API_KEY');
        }
        $client = $this->connect([FakeLexQ::raw(200, $answer)]);
        $amount = \charge($client, 'group-1', '42', 'customer-1', new Decimal('150000'));
        self::assertSame($charged, $amount === null ? null : (string) $amount);
        self::assertCount(1, $this->lexq->requests);
        self::assertSame('checkout-42', $this->lexq->requests[0]->idempotencyKey);
        self::assertSame(
            '{"facts":{"paymentAmount":150000,"customerTier":"VIP"},"contexts":{"trafficKey":"customer-1"}}',
            $this->lexq->requests[0]->body,
        );
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function answers(): iterable
    {
        $decision = static fn(string $layer): string => '{"result":"SUCCESS","data":{"traceId":"t","executedAt":"now","totalProcessingTimeMs":1' . $layer . '}}';
        yield 'no rule fired' => [$decision(''), '150000'];
        yield 'a rule changed the amount' => [$decision(',"mutatedFacts":{"paymentAmount":135000.00}'), '135000.00'];
        yield 'a rule blocked' => [$decision(',"generatedVariables":{"isBlocked":true}'), null];
        yield 'a rule blocked a request that sent false' => [$decision(',"mutatedFacts":{"isBlocked":true}'), null];
        yield 'the request sent true' => [$decision(',"inputFacts":{"isBlocked":true}'), null];
        yield 'the request sent false' => [$decision(',"inputFacts":{"isBlocked":false}'), '150000'];
        yield 'LexQ failed' => ['{"result":"ERROR","errorCode":"P-015"}', '150000'];
    }

    public function testItInstallsThisPackage(): void
    {
        /** @var array{name: string} $package */
        $package = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        // Without a version, Composer writes the range itself, such as ^0.1.0. In PowerShell on Windows,
        // the caret of a range written here would have to be ^^^^.
        self::assertSame([$package['name']], self::found('/^composer require (.*)$/m'));
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Client;
use LexQ\Internal\ApcuStore;
use LexQ\Internal\Breaker;
use LexQ\Internal\BreakerStore;
use LexQ\Internal\Caller;
use LexQ\Internal\MemoryStore;
use LexQ\Tests\Support\BreakerTestCase;
use LexQ\Tests\Support\Process;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** The circuit breaker that the workers of one PHP-FPM server share through APCu. */
#[RequiresPhpExtension('apcu')]
final class ApcuBreakerTest extends BreakerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!apcu_enabled()) {
            self::markTestSkipped('APCu is off. Turn it on with -d apc.enable_cli=1');
        }
    }

    protected function newStore(): BreakerStore
    {
        return new ApcuStore('lexq-sdk-php-test:' . bin2hex(random_bytes(8)) . ':');
    }

    public function testClientsWithTheSameSettingsShareABreaker(): void
    {
        $client = static fn(string $apiKey = 'key-1', string $baseUrl = 'https://a.example', int $threshold = 3, int $cooldown = 4000, bool $retries = true): Client
            => new Client($apiKey, $baseUrl, retries: $retries, breakerThreshold: $threshold, breakerCooldownMs: $cooldown);
        $store = self::storeOf($client());
        self::assertEquals($store, self::storeOf($client(retries: false)));
        self::assertNotEquals($store, self::storeOf($client(apiKey: 'key-2')));
        self::assertNotEquals($store, self::storeOf($client(baseUrl: 'https://b.example')));
        self::assertNotEquals($store, self::storeOf($client(threshold: 4)));
        self::assertNotEquals($store, self::storeOf($client(cooldown: 5000)));
    }

    public function testTheNamesInAPCuDoNotHoldTheAPIKey(): void
    {
        $apiKey = 'lexq-secret-' . bin2hex(random_bytes(8));
        $client = new Client($apiKey, 'http://127.0.0.1:1', retries: false, breakerThreshold: 1);
        self::call($client);
        self::assertSame('breaker_open after 0 attempts', self::ended(self::call($client)));
        $listed = var_export(iterator_to_array(new \APCUIterator()), true);
        self::assertStringContainsString('lexq-sdk-php:', $listed);
        self::assertStringNotContainsString($apiKey, $listed);
    }

    public function testAPCuThatRunsOutOfMemoryForgetsTheState(): void
    {
        $process = new Process(self::class . '::runOutOfMemory', [], ['apc.enable_cli' => 1, 'apc.shm_size' => '1M']);
        self::assertSame(['connection', 'breaker_open', 'connection', 'breaker_open'], $process->next());
    }

    public static function runOutOfMemory(): void
    {
        $client = new Client(self::API_KEY, 'http://127.0.0.1:1', retries: false, breakerThreshold: 1);
        $reasons = [self::call($client)->error?->reason, self::call($client)->error?->reason];
        for ($number = 0; $number < 2000; $number++) {
            apcu_store("other-$number", str_repeat('x', 1000));
        }
        array_push($reasons, self::call($client)->error?->reason, self::call($client)->error?->reason);
        Process::report($reasons);
    }

    public function testAValueThatWasAddedForASecondGoesByItself(): void
    {
        $store = $this->newStore();
        self::assertTrue($store->add('trial', 'a', 1));
        self::assertFalse($store->add('trial', 'b', 1));
        self::assertSame('a', $store->get('trial'));
        usleep(2_100_000);
        self::assertNull($store->get('trial'));
        self::assertTrue($store->add('trial', 'b', 1));
    }

    private static function storeOf(Client $client): BreakerStore
    {
        $caller = self::property($client, 'caller');
        assert($caller instanceof Caller);
        $breaker = self::property($caller, 'breaker');
        assert($breaker instanceof Breaker);
        $store = self::property($breaker, 'store');
        assert($store instanceof BreakerStore && !$store instanceof MemoryStore);
        return $store;
    }
}

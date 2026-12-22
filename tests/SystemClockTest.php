<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Internal\SystemClock;
use LexQ\Tests\Support\FakeClock;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase
{
    #[RequiresPhpExtension('pcntl')]
    public function testASignalDoesNotEndASleepEarly(): void
    {
        $signals = 0;
        $wasAsync = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use (&$signals): void {
            $signals++;
        });
        try {
            $sender = proc_open(['sh', '-c', 'sleep 0.05; kill -USR1 ' . getmypid()], [], $pipes);
            self::assertIsResource($sender);
            $clock = new SystemClock();
            $began = $clock->now();
            $clock->sleep(300 * FakeClock::MILLISECOND);
            $slept = $clock->now() - $began;
            proc_close($sender);
        } finally {
            pcntl_signal(SIGUSR1, SIG_DFL);
            pcntl_async_signals($wasAsync);
        }
        self::assertSame(1, $signals);
        self::assertGreaterThanOrEqual(300 * FakeClock::MILLISECOND, $slept);
        self::assertLessThan(600 * FakeClock::MILLISECOND, $slept);
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/**
 * Throws an exception at the start of any one function of the client or after any one statement, as
 * the handler of a signal can when pcntl_async_signals() is on. PHP 8.6 has no such place after a
 * plain assignment.
 */
final class Statements
{
    private static int $left = 0;

    /** Prepares the classes of the client, none of which this process may have loaded yet. */
    public static function watch(): void
    {
        spl_autoload_register(static function (string $class): void {
            $path = dirname(__DIR__, 2) . '/src/' . strtr(substr($class, strlen('LexQ\\')), '\\', '/') . '.php';
            if (!str_starts_with($class, 'LexQ\\') || !is_file($path)) {
                return;
            }
            // PHP calls a tick function only from files that declare ticks, and only after a statement,
            // so each function gets one at its start.
            $code = str_replace('declare(strict_types=1);', 'declare(strict_types=1, ticks=1);', (string) file_get_contents($path));
            $code = preg_replace(['/^( {4}(?:\).* )?\{)$/m', '/^( {4}.*\).* \{)\}$/m'], ['$1 0;', '$1 0; }'], $code);
            $copy = (string) tempnam(sys_get_temp_dir(), 'lexq-');
            file_put_contents($copy, $code);
            try {
                // The end of a class is a statement too, so this can throw.
                require $copy;
            } finally {
                unlink($copy);
            }
        }, prepend: true);
        register_tick_function(static function (): void {
            if (self::$left > 0 && --self::$left === 0) {
                throw new \DomainException('interrupted');
            }
        });
    }

    /** Has a DomainException start at the nth of these places from here on, or at none for 0. */
    public static function interruptAfter(int $statements): void
    {
        self::$left = $statements;
    }
}

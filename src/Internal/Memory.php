<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * The memory that PHP lets the script use. Going past memory_limit ends the script with an error
 * that nothing can catch, so no fallback would run.
 *
 * @internal
 */
final class Memory
{
    /** What is wrong with an answer that there is no room for, in words that follow its status. */
    public const string SHORT = ' with a body too large for the memory_limit of PHP';

    /** Less than this is not worth a check. */
    public const int LITTLE = 1 << 16;

    /**
     * What has to stay free. PHP takes memory in chunks of 2 MiB, and on Windows it rounds a larger
     * block up to them. One chunk each is for the rounding of two blocks, and one for what comes
     * next.
     */
    private const int RESERVE = 6 << 20;

    /**
     * Whether the script can take this many more bytes.
     *
     * @param int $held how many bytes more than the reserve have to stay free then
     */
    public static function hasRoom(int $bytes, int $held = 0): bool
    {
        if ($bytes < self::LITTLE) {
            return true;
        }
        // PHP warns here about a value such as 1.5G, which it takes as 1G, as it did when it started.
        $limit = @ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = $bytes + $held + self::RESERVE;
        if ($limit <= 0 || memory_get_usage(true) + $needed <= $limit) {
            return true;
        }
        // PHP holds on to chunks that are empty.
        gc_mem_caches();
        return memory_get_usage(true) + $needed <= $limit;
    }
}

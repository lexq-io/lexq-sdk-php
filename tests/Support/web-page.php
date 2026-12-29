<?php

declare(strict_types=1);

namespace LexQ;

/**
 * Says what PHP's own function says where PHP was compiled to WebAssembly with Emscripten. PHP looks
 * for a function in the namespace of the caller first, so the client gets this one.
 */
function php_uname(string $mode = 'a'): string
{
    return $mode === 's' ? 'Emscripten' : 'Emscripten emscripten';
}

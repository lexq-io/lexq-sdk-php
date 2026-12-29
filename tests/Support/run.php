<?php

// Runs the static method that the command line names, with the arguments that follow it as JSON.
// Process starts this script.

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (function_exists('posix_setsid')) {
    // The processes that this one starts belong to its group, so that one signal ends them all.
    posix_setsid();
}
$argv = $_SERVER['argv'];
assert(is_array($argv) && is_callable($argv[1]) && is_string($argv[2]));
$arguments = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
assert(is_array($arguments));
$argv[1](...$arguments);

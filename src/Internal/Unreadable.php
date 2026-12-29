<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * What keeps the client from reading a body, in words that follow the status of the answer. They
 * never quote the body.
 *
 * @internal
 */
final class Unreadable extends \Exception {}

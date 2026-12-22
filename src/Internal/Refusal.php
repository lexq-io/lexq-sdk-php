<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Why the client does not send a request. The message names a value of the facts or contexts by its
 * key path and never quotes it.
 *
 * @internal
 */
final class Refusal extends \InvalidArgumentException {}

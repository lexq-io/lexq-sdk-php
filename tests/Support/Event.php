<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/** Something that happened on a connection to a {@see Server}. */
final readonly class Event
{
    /**
     * @param int $connection the number of the connection, counted from 1
     * @param string $name request, closed when the client closed the connection, secured after a TLS
     *     handshake and refused after a failed one, or sent with a number of bytes
     * @param string $detail the head of the request, up to its blank line, or what the name says
     * @param string $body the body of the request
     * @param float $at when, in seconds
     */
    public function __construct(
        public int $connection,
        public string $name,
        public string $detail,
        public string $body,
        public float $at,
    ) {}
}

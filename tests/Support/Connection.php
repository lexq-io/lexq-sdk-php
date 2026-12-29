<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/** A connection as the process of a {@see Server} sees it. Each method lets other connections go on. */
final class Connection
{
    private string $buffer = '';

    /** @param resource $stream */
    public function __construct(private $stream, public readonly int $number)
    {
        stream_set_blocking($stream, false);
    }

    /**
     * Returns the head and the body of the next request, or null once the client closed the
     * connection.
     *
     * @param bool $whole whether to wait for the body
     *
     * @return array{string, string}|null
     */
    public function request(bool $whole): ?array
    {
        while (($end = strpos($this->buffer, "\r\n\r\n")) === false) {
            if (!$this->fill()) {
                return null;
            }
        }
        $head = substr($this->buffer, 0, $end);
        $length = $whole && preg_match('/^content-length: ([0-9]+)/mi', $head, $found) === 1 ? (int) $found[1] : 0;
        while (strlen($this->buffer) < $end + 4 + $length) {
            if (!$this->fill()) {
                return null;
            }
        }
        $body = substr($this->buffer, $end + 4, $length);
        $this->buffer = substr($this->buffer, $end + 4 + $length);
        return [$head, $body];
    }

    /** Waits until the client closes the connection. */
    public function drain(): void
    {
        while ($this->fill()) {
            $this->buffer = '';
        }
    }

    /** Sends the bytes. Returns how many of them the connection took before the client closed it. */
    public function send(string $bytes): int
    {
        $sent = 0;
        while ($sent < strlen($bytes)) {
            $count = @fwrite($this->stream, substr($bytes, $sent, 1 << 16));
            if ($count === false) {
                break;
            }
            $sent += $count;
            if ($count === 0) {
                Server::wait($this->stream, true, 30);
            }
        }
        return $sent;
    }

    /**
     * Makes the TLS handshake of a server, with one version of TLS alone unless it is null. Returns
     * the protocols it ended with, or null if it failed.
     */
    public function secure(string $certificate, ?int $version): ?string
    {
        // OpenSSL has TLS 1.1 only at its lowest security level.
        $versions = $version === null ? [] : ['min_proto_version' => $version, 'max_proto_version' => $version, 'security_level' => 0];
        stream_context_set_options($this->stream, ['ssl' => $versions + ['local_cert' => $certificate, 'capture_session_meta' => true, 'alpn_protocols' => 'h2,http/1.1']]);
        while (($done = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_ANY_SERVER)) === 0) {
            Server::wait($this->stream, false, 30);
        }
        $crypto = stream_get_meta_data($this->stream)['crypto'] ?? [];
        $names = [$crypto['protocol'] ?? '', $crypto['alpn_protocol'] ?? ''];
        return $done === true ? implode(' ', array_filter($names, is_string(...))) : null;
    }

    /** Passes everything on to another server, and back, until one side closes its connection. */
    public function tunnel(string $address): void
    {
        $stream = stream_socket_client("tcp://$address");
        assert(is_resource($stream));
        $onward = new self($stream, $this->number);
        $onward->send($this->buffer);
        $this->buffer = '';
        Server::spawn(fn() => $onward->pass($this));
        $this->pass($onward);
    }

    private function pass(self $to): void
    {
        while ($this->fill() && $to->send($this->buffer) > 0) {
            $this->buffer = '';
        }
        $to->close();
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /** Reads what has arrived, or waits for it. Returns false once the connection is closed. */
    private function fill(): bool
    {
        while (is_resource($this->stream)) {
            $part = (string) @fread($this->stream, 1 << 16);
            if ($part !== '') {
                $this->buffer .= $part;
                return true;
            }
            if (feof($this->stream)) {
                return false;
            }
            Server::wait($this->stream, false, 30);
        }
        return false;
    }
}

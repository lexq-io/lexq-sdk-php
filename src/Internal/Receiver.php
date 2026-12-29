<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Takes in the answer to one attempt as libcurl reads it. header() and body() return whether libcurl
 * is to read on.
 *
 * @internal
 */
final class Receiver
{
    private const string TOO_LARGE = ' with a body larger than ' . Contract::MAX_RESPONSE_BYTES . ' bytes';

    /** Errors of libcurl whose own names say less than this one does. */
    private const string CLOSED = 'the connection closed before the whole answer arrived';
    private const array CLOSED_ERRORS = [
        0, // libcurl takes half a line of headers for an answer.
        18, // CURLE_PARTIAL_FILE
        52, // CURLE_GOT_NOTHING
        65, // CURLE_SEND_FAIL_REWIND: libcurl would send the request again if it could read the body again.
        26, // CURLE_READ_ERROR: the same in versions such as 8.7.1, which find out only as they read it again.
    ];

    /** Whether the status line of an answer came, and the blank line after its headers did not. */
    private bool $inHeaders = false;

    /** Whether the headers of the final answer are all there. */
    private bool $headersEnded = false;

    private int $status = 0;
    private ?string $retryAfter = null;
    private ?string $length = null;
    private bool $chunked = false;
    private string $body = '';

    /** Why the client stopped reading the body, in words that follow the status, or an empty string. */
    private string $unread = '';

    /** Why what came is no answer although libcurl would read on, or an empty string. */
    private string $broken = '';

    /** Takes a line of the headers, or the blank line after them. */
    public function header(#[\SensitiveParameter] string $line): bool
    {
        if ($this->headersEnded) {
            // A field that follows the body of a chunked answer.
            return true;
        }
        $line = rtrim($line, "\r\n");
        if (!$this->inHeaders) {
            return $this->begin($line);
        }
        if ($line === '') {
            return $this->end();
        }
        [$name, $value] = explode(':', $line, 2) + ['', ''];
        $value = trim($value, " \t");
        switch (strtolower($name)) {
            case 'retry-after':
                $this->retryAfter ??= $value;
                break;
            case 'transfer-encoding':
                $this->chunked = true;
                break;
            case 'content-length':
                if ($this->length !== null && $this->length !== $value) {
                    // No one can tell where such an answer ends.
                    $this->broken = 'the answer has two different lengths';
                    return false;
                }
                $this->length = $value;
                break;
        }
        return true;
    }

    /** Takes a part of the body. */
    public function body(#[\SensitiveParameter] string $part): bool
    {
        if (!$this->headersEnded) {
            // Before libcurl 7.66.0, bytes that are not HTTP arrive as a body without headers.
            $this->broken = (string) curl_strerror(CURLE_UNSUPPORTED_PROTOCOL);
            return false;
        }
        $size = strlen($this->body) + strlen($part);
        if ($size > Contract::MAX_RESPONSE_BYTES) {
            return $this->giveUp(self::TOO_LARGE);
        }
        // To add the part can take the size of the whole body once more.
        if (!Memory::hasRoom($size)) {
            return $this->giveUp(Memory::SHORT);
        }
        $this->body .= $part;
        return true;
    }

    /** Whether the answer was read to its end, so that its connection can carry another request. */
    public function isWhole(): bool
    {
        return $this->headersEnded && $this->unread === '';
    }

    /**
     * Returns what came of the attempt.
     *
     * @param int $error the error with which libcurl ended it
     * @param int $proxyStatus the status with which a proxy answered the request to connect it to
     *     LexQ, or 0 when none did
     */
    public function result(int $error, int $proxyStatus): Answer|NoAnswer
    {
        return match (true) {
            $this->broken !== '' => new NoAnswer($this->broken),
            $this->unread !== '' => new Answer($this->status, $this->retryAfter ?? '', '', $this->unread),
            $error === CURLE_OK && $this->headersEnded => new Answer($this->status, $this->retryAfter ?? '', $this->body),
            $error === CURLE_OPERATION_TIMEDOUT => new NoAnswer(),
            // The cause is in the caller's own network. What else the proxy said stays out of the error.
            $proxyStatus >= 300 => new NoAnswer("the proxy answered $proxyStatus"),
            in_array($error, self::CLOSED_ERRORS, true) => new NoAnswer(self::CLOSED),
            // The text belongs to the number of the error. That of curl_error() can quote the answer.
            default => new NoAnswer(curl_strerror($error) ?? "libcurl error $error"),
        };
    }

    /** Begins an answer with its status line. */
    private function begin(#[\SensitiveParameter] string $line): bool
    {
        // libcurl passes on only a line that starts so.
        $this->status = preg_match('~^HTTP/[0-9.]+ ([0-9]{3})~', $line, $found) === 1 ? (int) $found[1] : 0;
        $this->inHeaders = true;
        $this->retryAfter = null;
        $this->length = null;
        $this->chunked = false;
        if ($this->status === 101) {
            // The client asks for no other protocol, and what follows is not HTTP.
            $this->broken = '101 Switching Protocols';
            return false;
        }
        return true;
    }

    /** Ends the headers of an answer. */
    private function end(): bool
    {
        $this->inHeaders = false;
        if ($this->status >= 100 && $this->status < 200) {
            // An interim answer: the final one is still to come.
            return true;
        }
        $this->headersEnded = true;
        return $this->chunked || (int) $this->length <= Contract::MAX_RESPONSE_BYTES || $this->giveUp(self::TOO_LARGE);
    }

    /** Leaves the rest of the body unread. The problem is in words that follow the status. */
    private function giveUp(string $problem): bool
    {
        $this->unread = $problem;
        $this->body = '';
        return false;
    }
}

<?php

declare(strict_types=1);

namespace LexQ\Internal;

use LexQ\Client;

/**
 * Makes the attempts of a client with ext-curl, and keeps its connections.
 *
 * @internal
 */
final readonly class CurlSender implements Sender
{
    /** Nothing that prints an object shows what this one holds. */
    private \SensitiveParameterValue $apiKey;

    private Handles $handles;

    public function __construct(#[\SensitiveParameter] string $apiKey, Clock $clock)
    {
        $this->apiKey = new \SensitiveParameterValue($apiKey);
        $this->handles = new Handles($clock);
    }

    public function send(string $url, string $idempotencyKey, #[\SensitiveParameter] string $body, int $timeout): Answer|NoAnswer
    {
        $handle = $this->handles->take();
        $receiver = new Receiver();
        if (!curl_setopt_array($handle, $this->options($url, $idempotencyKey, $body, $timeout, $receiver))) {
            return new NoAnswer('this libcurl lacks an option that the client needs');
        }
        if (defined('CURLOPT_QUICK_EXIT')) {
            // Without it, as in a libcurl older than 7.87.0, which lacks it, an attempt that runs out of
            // time while a name server is silent goes on until the lookup ends.
            curl_setopt($handle, CURLOPT_QUICK_EXIT, true);
        }
        // An exception that a signal handler throws in here takes the handle and its connection along.
        curl_exec($handle);
        $result = $receiver->result(curl_errno($handle), curl_getinfo($handle, CURLINFO_HTTP_CONNECTCODE));
        if ($result instanceof NoAnswer) {
            // What broke the connection, such as a network device that dropped it, may have broken the
            // kept ones too, and the next attempt would take one of them.
            $this->handles->clear();
        }
        if ($receiver->isWhole() && $result instanceof Answer) {
            // These functions hold the body and the answer, and a handle that waits needs neither.
            curl_setopt_array($handle, [CURLOPT_READFUNCTION => null, CURLOPT_HEADERFUNCTION => null, CURLOPT_WRITEFUNCTION => null]);
            $this->handles->giveBack($handle);
        }
        return $result;
    }

    /** @return array<int, mixed> */
    private function options(string $url, string $idempotencyKey, #[\SensitiveParameter] string $body, int $timeout, Receiver $receiver): array
    {
        $isHttps = str_starts_with($url, 'https:');
        // Rounded up, because libcurl takes 0 for no timeout.
        $milliseconds = (int) ceil($timeout / 1_000_000);
        $sent = 0;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_PROTOCOLS => $isHttps ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // At least TLS 1.2, and TLS 1.3 where the other end has it.
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,

            CURLOPT_TIMEOUT_MS => $milliseconds,
            // Without this, libcurl stops trying to connect after 300 seconds, even when the
            // attempt has longer.
            CURLOPT_CONNECTTIMEOUT_MS => $milliseconds,
            // libcurl must not end a name lookup with a signal, which is not safe with threads.
            CURLOPT_NOSIGNAL => true,

            CURLOPT_USERAGENT => 'lexq-sdk-php/' . Client::VERSION,
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $this->apiKey->getValue(),
                'Content-Type: application/json',
                'Accept: application/json',
                "Idempotency-Key: $idempotencyKey",
                // libcurl would wait up to a second for a 100 before it sends a body of more than 1 MiB,
                // and an older one, such as 7.76.1, before any body.
                'Expect:',
            ],
            // A proxy gets none of these headers, and the client sees none of the proxy's.
            CURLOPT_HEADEROPT => CURLHEADER_SEPARATE,
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true,

            // libcurl sends a POST again by itself when a kept connection fails before an answer
            // arrives, if it has the body or can read it again. The client counts each attempt, so it
            // hands the body over in a way that libcurl cannot go back in.
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILESIZE => strlen($body),
            CURLOPT_READFUNCTION => static function (\CurlHandle $handle, mixed $stream, int $length) use ($body, &$sent): string {
                $part = substr($body, $sent, $length);
                $sent += strlen($part);
                return $part;
            },
            CURLOPT_HEADERFUNCTION => static fn(\CurlHandle $handle, #[\SensitiveParameter] string $line): int => $receiver->header($line) ? strlen($line) : -1,
            CURLOPT_WRITEFUNCTION => static fn(\CurlHandle $handle, #[\SensitiveParameter] string $part): int => $receiver->body($part) ? strlen($part) : -1,
        ];
        if (!$isHttps) {
            // The base URL is this machine, and a proxy would get the API key in plain text.
            $options[CURLOPT_PROXY] = '';
        }
        return $options;
    }
}

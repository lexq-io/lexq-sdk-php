<?php

declare(strict_types=1);

namespace LexQ\Internal;

/**
 * Checks and builds the URLs that calls go to.
 *
 * @internal
 */
final class Url
{
    /**
     * Returns the base URL without a slash at its end.
     *
     * @throws \InvalidArgumentException when the client cannot use the URL. The message never quotes
     *     it, because it could hold a password
     */
    public static function base(#[\SensitiveParameter] string $url): string
    {
        if (preg_match('/^[!-~]+$/D', $url) !== 1) {
            throw self::notAbsolute();
        }
        if (strpbrk($url, '?#') !== false) {
            throw new \InvalidArgumentException('baseUrl must not have a query or a fragment');
        }
        if (preg_match('~^([a-z][a-z0-9+.-]*)://([^/]+)(/.*)?$~Di', $url, $found) !== 1) {
            throw self::notAbsolute();
        }
        [, $scheme, $authority, $path] = $found + ['', '', '', ''];
        if (str_contains($authority, '@')) {
            throw new \InvalidArgumentException('baseUrl must not carry credentials. Pass the API key to LexQ\Client');
        }
        if (preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::([0-9]*))?$/Di', $authority, $found) !== 1) {
            throw self::notAbsolute();
        }
        $scheme = strtolower($scheme);
        $host = strtolower($found[1]);
        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
            throw new \InvalidArgumentException('baseUrl must use https. Plain http is accepted only for localhost, 127.0.0.1, and [::1]');
        }
        // A colon with no port after it means the port of the scheme.
        $port = $found[2] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            throw new \InvalidArgumentException('baseUrl must have a port from 1 to 65535');
        }
        return "$scheme://$host" . ($port === '' ? '' : ':' . (int) $port) . rtrim($path, '/');
    }

    /**
     * Returns the URL that runs a policy group, with the group ID as one segment of its path.
     *
     * @throws \InvalidArgumentException when the group ID would not arrive as it is
     */
    public static function group(string $base, string $groupId): string
    {
        if ($groupId === '') {
            throw new \InvalidArgumentException('groupId is empty');
        }
        if ($groupId === '.' || $groupId === '..') {
            throw new \InvalidArgumentException("groupId cannot be \"$groupId\": in a URL it moves the request to another path");
        }
        if (preg_match('//u', $groupId) !== 1) {
            throw new \InvalidArgumentException('groupId is not valid UTF-8');
        }
        return "$base/api/v1/execution/groups/" . rawurlencode($groupId);
    }

    private static function notAbsolute(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('baseUrl must be an absolute URL, such as ' . Contract::DEFAULT_BASE_URL);
    }
}

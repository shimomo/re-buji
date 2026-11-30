<?php

declare(strict_types=1);

namespace ReBuji\Install;

/**
 * How a redirect of the probe ({public URL}/install/probe/{nonce}) is read: whether the SSH install follows it, and where
 * the setup screen and the SSH install say it went.
 *
 * @author shimomo
 */
final class ProbeRedirect
{
    /**
     * Where a redirect of a probe of $publicUrl sends someone, in the form to tell them: the public URL it leads to when
     * that is another one (elsewhere()); the whole Location made absolute otherwise, without the console probe's
     * from=console. Naming $publicUrl back would leave the person nothing to change.
     */
    public static function target(string $location, string $publicUrl): string
    {
        return self::elsewhere($location, $publicUrl) ?? self::withoutProbeQuery(self::absolute($location, $publicUrl));
    }

    /**
     * The other public URL a redirect of a probe of $publicUrl leads to: the Location made absolute and cut back to
     * before /install/probe/, when it keeps the probe's path and is not $publicUrl itself. The scheme and host in either
     * case, and a trailing / on $publicUrl, name the same URL. Null otherwise.
     */
    public static function elsewhere(string $location, string $publicUrl): ?string
    {
        $base = self::probeBase(self::absolute($location, $publicUrl));

        return $base !== null && $base !== self::canonical(rtrim($publicUrl, '/')) ? $base : null;
    }

    /**
     * The URL a Location leads to when its path still ends in the probe's: scheme, host, port and the path before
     * /install/probe/, the scheme and host in lower case. Null for any other Location, one that only has the probe in its
     * query included.
     */
    public static function probeBase(string $location): ?string
    {
        $parts = parse_url($location);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $path = $parts['path'] ?? '';
        $position = strpos($path, '/install/probe/');

        if ($position === false) {
            return null;
        }

        return self::canonical($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim(substr($path, 0, $position), '/'));
    }

    /**
     * $url with its scheme and host in lower case, which name the same place either way (RFC 3986 6.2.2.1); the rest
     * as written.
     */
    public static function canonical(string $url): string
    {
        return (string) preg_replace_callback('#\A[a-z][a-z0-9+.-]*://[^/?\#:]*#i', static fn(array $match): string => strtolower($match[0]), $url);
    }

    /**
     * A Location made absolute against the probe that was asked ({public URL}/install/probe/{nonce}), as RFC 3986 5.2
     * resolves a reference: the scheme and host (and port) are kept, and a path that does not start with / goes on from
     * the probe's directory, whose name the nonce does not change.
     */
    public static function absolute(string $location, string $publicUrl): string
    {
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($publicUrl);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? 'https') : 'https';

        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        $origin = $scheme . '://' . (is_array($parts) ? ($parts['host'] ?? '') : '') . (is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $directory = rtrim(is_array($parts) ? ($parts['path'] ?? '') : '', '/') . '/install/probe/';
        $end = strcspn($location, '?#');

        return $origin . self::withoutDotSegments($directory . substr($location, 0, $end)) . substr($location, $end);
    }

    /**
     * $path (starting with /) without its . and .. segments (RFC 3986 5.2.4): .. never goes above the root, and a
     * trailing . or .. leaves the directory with its /.
     */
    private static function withoutDotSegments(string $path): string
    {
        $segments = array_slice(explode('/', $path), 1);
        $last = count($segments) - 1;
        $kept = [];

        foreach ($segments as $i => $segment) {
            if ($segment !== '.' && $segment !== '..') {
                $kept[] = $segment;

                continue;
            }

            if ($segment === '..') {
                array_pop($kept);
            }

            if ($i === $last) {
                $kept[] = '';
            }
        }

        return '/' . implode('/', $kept);
    }

    /**
     * $location without the console probe's own from=console: taken out of the query, and out of a query after the
     * fragment (Apache adds the query to a Location that has a fragment, such as a hash router's #/), with the & that
     * followed it and a ? or & that is then left at the end. The path and the rest stay as written.
     */
    public static function withoutProbeQuery(string $location): string
    {
        $fragment = strcspn($location, '#');

        return self::withoutProbeParameter(substr($location, 0, $fragment)) . self::withoutProbeParameter(substr($location, $fragment));
    }

    /**
     * $part (a URL before its fragment, or the fragment) without from=console in what follows its first ?.
     */
    private static function withoutProbeParameter(string $part): string
    {
        $query = strcspn($part, '?');

        if ($query === strlen($part)) {
            return $part;
        }

        $cleaned = (string) preg_replace('/(?<=[?&])from=console(?:&|\z)/', '', substr($part, $query), -1, $taken);

        return substr($part, 0, $query) . ($taken > 0 ? rtrim($cleaned, '?&') : $cleaned);
    }
}

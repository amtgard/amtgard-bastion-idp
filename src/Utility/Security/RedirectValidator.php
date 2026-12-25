<?php
declare(strict_types=1);

namespace Amtgard\IdP\Utility\Security;

/**
 * Validates redirect targets to prevent open-redirect vulnerabilities.
 */
class RedirectValidator
{
    /**
     * @psalm-assert-if-true non-empty-string $url
     */
    public static function isSafe(?string $url): bool
    {
        if ($url === null || $url === '') {
            return false;
        }

        // Backslash tricks (blocker 5): browsers treat /\evil.com
        // and \/evil.com as protocol-relative //evil.com. Any
        // backslash, whitespace, or control character anywhere in
        // the target is rejected outright, never normalized.
        if (str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return false;
        }

        if (str_starts_with($url, '//')) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return true;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if ($host === null || $host === false) {
            return false;
        }

        $requestHost = $_SERVER['HTTP_HOST'] ?? null;
        return $requestHost !== null && strcasecmp($host, $requestHost) === 0;
    }

    /**
     * @psalm-taint-escape url
     * @psalm-flow ($url) -> return
     */
    public static function sanitize(?string $url, string $fallback): string
    {
        if (!self::isSafe($url)) {
            return $fallback;
        }

        return $url;
    }

    /**
     * Registered OAuth client redirect URI (blocker 5): absolute
     * https (http only for loopback dev), no backslash/control/
     * whitespace, no userinfo, no fragment. League exact-matches
     * the authorize redirect_uri against this list, so a backslash
     * URI registered here would be browser-interpreted as a
     * different host than the string that was matched.
     */
    public static function isValidClientRedirectUri(?string $url): bool
    {
        if ($url === null || $url === ''
            || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1
            || str_contains($url, '#')) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme === 'http') {
            return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        }

        // Native-app custom schemes (RFC 8252), e.g. prod client
        // mork://auth. League exact-matches the full URI, and the
        // checks above already reject backslash/control/fragment/
        // userinfo. Dangerous non-navigational schemes stay denied.
        if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1) {
            return false;
        }

        return !in_array($scheme, [
            'javascript', 'data', 'file', 'vbscript', 'blob',
            'about', 'chrome', 'intent', 'ws', 'wss', 'ftp',
        ], true);
    }

    /**
     * @psalm-taint-escape url
     * @psalm-flow ($url) -> return
     */
    public static function sanitizeOrNull(?string $url): ?string
    {
        if (!self::isSafe($url)) {
            return null;
        }

        return $url;
    }
}

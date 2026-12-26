<?php

declare(strict_types=1);

namespace Amtgard\IdP\Services\Username;

/**
 * Per-client fixed-window limiter for the relying-party username
 * search. In-process buckets (worker mode keeps them across
 * requests on a slot), following LogReaderRateLimiter: this is an
 * abuse brake on enumeration, not a billing-grade quota. The
 * endpoint also requires confidential-client credentials, a
 * minimum prefix length, and a small result cap.
 */
final class UsernameSearchRateLimiter
{
    /** @var array<string, array{count: int, window_start: int}> */
    private static array $buckets = [];

    public function __construct(
        private readonly int $perMinute = 300,
        private readonly int $windowSeconds = 60,
    ) {
    }

    public function allow(string $clientId, ?int $now = null): bool
    {
        $now ??= time();
        $bucket = self::$buckets[$clientId]
            ?? ['count' => 0, 'window_start' => $now];
        if ($now - $bucket['window_start'] >= $this->windowSeconds) {
            $bucket = ['count' => 0, 'window_start' => $now];
        }
        if ($bucket['count'] >= $this->perMinute) {
            self::$buckets[$clientId] = $bucket;

            return false;
        }
        ++$bucket['count'];
        self::$buckets[$clientId] = $bucket;

        return true;
    }

    /** Test hook: buckets are process state. */
    public static function reset(): void
    {
        self::$buckets = [];
    }
}

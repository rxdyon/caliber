<?php
declare(strict_types=1);

namespace Relay\Core;

final class RateLimit
{
    /** Returns true while the limit is not exceeded. */
    public static function hit(string $key, int $max, int $window): bool
    {
        $now = time();
        DB::q(
            'INSERT INTO rate_limits (k, hits, reset_at) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE
               hits = IF(reset_at < ?, 1, hits + 1),
               reset_at = IF(reset_at < ?, VALUES(reset_at), reset_at)',
            [$key, $now + $window, $now, $now]
        );
        return (int) DB::val('SELECT hits FROM rate_limits WHERE k = ?', [$key]) <= $max;
    }

    public static function retryIn(string $key): int
    {
        return max(1, (int) DB::val('SELECT reset_at FROM rate_limits WHERE k = ?', [$key]) - time());
    }
}

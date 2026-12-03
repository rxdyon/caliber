<?php
declare(strict_types=1);

namespace Relay\Core;

/** Small runtime state (poller offsets, heartbeats, cooldowns). Not user-editable, unlike Settings. */
final class Kv
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = DB::val('SELECT v FROM kv WHERE k = ?', [$key]);
        return $v === null ? $default : (string) $v;
    }

    public static function set(string $key, string|int $value): void
    {
        DB::q('INSERT INTO kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, (string) $value]);
    }

    public static function delete(string $key): void
    {
        DB::q('DELETE FROM kv WHERE k = ?', [$key]);
    }

    /** Heartbeat for long-running processes, read by the health check. */
    public static function beat(string $name): void
    {
        self::set('beat.' . $name, time());
    }

    public static function age(string $name): ?int
    {
        $t = self::get('beat.' . $name);
        return $t === null ? null : time() - (int) $t;
    }

    /** True at most once per $seconds for the given key (cheap cross-process throttle). */
    public static function once(string $key, int $seconds): bool
    {
        $last = (int) (self::get('once.' . $key) ?? 0);
        if ($last > time() - $seconds) {
            return false;
        }
        self::set('once.' . $key, time());
        return true;
    }
}

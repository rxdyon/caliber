<?php
declare(strict_types=1);

namespace Relay\Core;

/**
 * Runtime settings stored in the database (editable from the panel), falling back to config.php.
 * Keys: telegram.token, telegram.staff_chat, telegram.bot_username, telegram.secret,
 *       vk.token, vk.group_id, vk.confirmation, vk.secret, ai.enabled, ai.base_url, ai.key, ai.model ...
 */
final class Settings
{
    private static ?array $cache = null;

    /** Secret keys: the panel only shows whether they are set. */
    public const SECRET = ['telegram.token', 'telegram.secret', 'telegram.proxy', 'vk.token', 'vk.secret', 'ai.key', 'ai.gemini_key', 'ai.gemini_relay_secret', 'ai.proxy', 'ai.giga_key', 'ai.cf_account', 'ai.cf_token', 'ai.or_key', 'voice.yandex_key', 'metrics.token'];

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                foreach (DB::all('SELECT k, v FROM settings') as $r) {
                    self::$cache[$r['k']] = $r['v'];
                }
            } catch (\Throwable) {
                // database not migrated yet: fall back to config.php
            }
        }
        if (array_key_exists($key, self::$cache) && self::$cache[$key] !== '') {
            return self::$cache[$key];
        }
        return Config::get($key, $default);
    }

    public static function set(string $key, string $value): void
    {
        DB::q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, $value]);
        self::$cache = null;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key, $default);
        return is_bool($v) ? $v : in_array(strtolower((string) $v), ['1', 'true', 'on', 'yes'], true);
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}

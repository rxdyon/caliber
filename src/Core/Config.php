<?php
declare(strict_types=1);

namespace Relay\Core;

/** config.php (outside the web root) with RELAY_* environment overrides for CI. */
final class Config
{
    private static ?array $data = null;

    public static function all(): array
    {
        if (self::$data === null) {
            $file = getenv('RELAY_CONFIG') ?: APP_ROOT . '/config.php';
            self::$data = is_file($file) ? (array) require $file : [];
        }
        return self::$data;
    }

    /** Dot notation: get('db.host'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        $env = getenv('RELAY_' . strtoupper(str_replace('.', '_', $key)));
        if ($env !== false) {
            return $env;
        }
        $v = self::all();
        foreach (explode('.', $key) as $part) {
            if (!is_array($v) || !array_key_exists($part, $v)) {
                return $default;
            }
            $v = $v[$part];
        }
        return $v;
    }

    public static function set(array $data): void
    {
        self::$data = $data;
    }

    /** Absolute URL without a trailing slash, e.g. https://rxdyon.tech/relay/panel */
    public static function url(string $path = ''): string
    {
        return rtrim((string) self::get('app.url', 'http://localhost'), '/') . '/' . ltrim($path, '/');
    }

    /** Path from the domain root, e.g. /relay/panel */
    public static function path(string $path = ''): string
    {
        $base = rtrim((string) parse_url((string) self::get('app.url', ''), PHP_URL_PATH), '/');
        return $base . '/' . ltrim($path, '/');
    }
}

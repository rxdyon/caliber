<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\Core\Settings;

final class Texts
{
    private static array $cache = [];

    public static function get(string $key, array $vars = [], string $lang = 'ru'): string
    {
        $lang = in_array($lang, ['ru', 'en'], true) ? $lang : 'ru';
        self::$cache[$lang] ??= require APP_ROOT . "/locales/{$lang}.php";
        $text = self::$cache[$lang][$key] ?? self::$cache['ru'][$key] ?? (require APP_ROOT . '/locales/ru.php')[$key] ?? $key;
        $vars += ['brand' => (string) Settings::get('brand.name', 'Relay')];
        return strtr($text, array_combine(array_map(static fn($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)));
    }

    /** Reverse lookup: which button key does this label belong to (any language)? */
    public static function buttonKey(string $label): ?string
    {
        foreach (['ru', 'en'] as $lang) {
            self::$cache[$lang] ??= require APP_ROOT . "/locales/{$lang}.php";
            foreach (self::$cache[$lang] as $k => $v) {
                if (str_starts_with($k, 'btn.') && self::bare($v) === self::bare($label)) {
                    return substr($k, 4);
                }
            }
        }
        return null;
    }

    /** Button labels match with or without the leading emoji («🏠 Меню» == «Меню»). */
    private static function bare(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/^[^\p{L}\p{N}]+/u', '', $s)));
    }
}

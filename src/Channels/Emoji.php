<?php
declare(strict_types=1);

namespace Relay\Channels;

use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Core\Settings;

/**
 * Premium custom emoji and coloured buttons (Bot API 9.4+), ported from the Polina bot.
 *
 * Code keeps writing ordinary "✅ Готово" — Telegram::call() swaps emoji for animated custom ones
 * (<tg-emoji> in HTML, icon_custom_emoji_id on buttons) and colours buttons by meaning (style).
 * Custom emoji show only when the bot owner has Telegram Premium: on an emoji-related error the
 * icons switch off (per chat for groups, for a day globally) and the call is retried without them.
 */
final class Emoji
{
    private const METHODS = [
        'sendMessage' => 'text', 'editMessageText' => 'text',
        'sendPhoto' => 'caption', 'sendDocument' => 'caption', 'sendVideo' => 'caption', 'sendAnimation' => 'caption',
        'sendAudio' => 'caption', 'sendVoice' => 'caption', 'editMessageCaption' => 'caption', 'copyMessage' => 'caption',
        'editMessageReplyMarkup' => '', 'editMessageMedia' => 'media',
    ];
    private const BUTTON_ONLY = ['‹' => 1, '›' => 1, '∞' => 1, '☰' => 1];
    private const STYLE = [
        '✅' => 'success', '✔' => 'success', '🟢' => 'success', '💬' => 'success', '🙋' => 'success', '➕' => 'success', '👍' => 'success',
        '❌' => 'danger', '🗑' => 'danger', '⛔' => 'danger', '🚫' => 'danger', '🔴' => 'danger', '✖' => 'danger', '🚨' => 'danger',
        '💎' => 'primary', '▶' => 'primary', '🚀' => 'primary', '🤖' => 'primary', '✨' => 'primary', '🔐' => 'primary', '👑' => 'primary',
    ];

    private static ?array $map = null;
    private static ?string $re = null;

    public static function apply(string $method, array $p): array
    {
        if (!isset(self::METHODS[$method])) {
            return $p;
        }
        $icons = self::iconsOn($p['chat_id'] ?? null);
        $style = Settings::bool('emoji.style', true);
        if (!$icons && !$style) {
            return $p;
        }
        $field = self::METHODS[$method];
        if ($icons && $field === 'media') {
            $m = is_string($p['media'] ?? null) ? json_decode($p['media'], true) : ($p['media'] ?? null);
            if (is_array($m) && is_string($m['caption'] ?? null) && strtoupper((string) ($m['parse_mode'] ?? '')) === 'HTML') {
                $m['caption'] = self::html($m['caption']);
                $p['media'] = is_string($p['media']) ? json_encode($m, JSON_UNESCAPED_UNICODE) : $m;
            }
        } elseif ($icons && $field !== '' && is_string($p[$field] ?? null) && strtoupper((string) ($p['parse_mode'] ?? '')) === 'HTML') {
            $p[$field] = self::html($p[$field]);
        }
        $markup = $p['reply_markup'] ?? null;
        $wasString = is_string($markup);
        if ($wasString) {
            $markup = json_decode($markup, true);
        }
        if (is_array($markup)) {
            foreach (['inline_keyboard', 'keyboard'] as $kind) {
                foreach ($markup[$kind] ?? [] as $i => $row) {
                    foreach ((array) $row as $j => $b) {
                        if (is_array($b) && isset($b['text'])) {
                            $markup[$kind][$i][$j] = self::button($b, $icons, $style);
                        }
                    }
                }
            }
            $p['reply_markup'] = $wasString ? json_encode($markup, JSON_UNESCAPED_UNICODE) : $markup;
        }
        return $p;
    }

    /** The call failed with icons: decide whether to turn them off. Returns true when a retry without icons makes sense. */
    public static function failed(string $error, mixed $chat): bool
    {
        if (!preg_match('/emoji|DOCUMENT_INVALID|entit|style|BUTTON_|icon|premium/i', $error)) {
            return false;
        }
        if ($chat !== null && (int) $chat < 0) {
            Kv::set('emoji.off:' . $chat, time() + 7 * 86400);
        } else {
            Kv::set('emoji.off_until', time() + 86400);
        }
        Log::error('emoji: icons off — ' . $error);
        return true;
    }

    public static function iconsOn(mixed $chat = null): bool
    {
        if (!Settings::bool('emoji.enabled', true) || !self::load()) {
            return false;
        }
        if ((int) Kv::get('emoji.off_until', '0') > time()) {
            return false;
        }
        return !($chat !== null && (int) $chat < 0 && (int) Kv::get('emoji.off:' . $chat, '0') > time());
    }

    public static function html(string $s): string
    {
        if (!self::load() || !preg_match('/[\x{2190}-\x{2BFF}\x{1F000}-\x{1FAFF}]/u', $s)) {
            return $s;
        }
        $parts = preg_split('/(<[^>]+>)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return $s;
        }
        $skip = 0;
        $left = 40;
        $out = '';
        foreach ($parts as $part) {
            if ($part[0] === '<') {
                if (preg_match('#^<(code|pre|tg-emoji|a)\b#i', $part)) {
                    $skip++;
                } elseif (preg_match('#^</(code|pre|tg-emoji|a)>#i', $part)) {
                    $skip = max(0, $skip - 1);
                }
                $out .= $part;
                continue;
            }
            if ($skip || $left <= 0) {
                $out .= $part;
                continue;
            }
            $out .= preg_replace_callback((string) self::$re, static function ($m) use (&$left) {
                $id = self::$map[self::norm($m[1])] ?? null;
                if ($id === null || $left <= 0) {
                    return $m[0];
                }
                $left--;
                return '<tg-emoji emoji-id="' . $id . '">' . $m[0] . '</tg-emoji>';
            }, $part) ?? $part;
        }
        return $out;
    }

    public static function button(array $b, bool $icons, bool $style): array
    {
        $text = (string) $b['text'];
        if (!preg_match('/^\s*([\x{2039}\x{203A}\x{2139}\x{2190}-\x{2BFF}\x{1F000}-\x{1FAFF}][\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]*)\s*(.*)$/us', $text, $m)) {
            return $b;
        }
        $lead = self::norm($m[1]);
        if ($style && !isset($b['style']) && isset(self::STYLE[$lead])) {
            $b['style'] = self::STYLE[$lead];
        }
        // reply-keyboard buttons keep their text: the bot recognises them by label
        if ($icons && !isset($b['icon_custom_emoji_id']) && trim($m[2]) !== '' && self::load() && isset(self::$map[$lead]) && (isset($b['callback_data']) || isset($b['url']))) {
            $b['icon_custom_emoji_id'] = self::$map[$lead];
            $b['text'] = trim($m[2]);
        }
        return $b;
    }

    private static function load(): bool
    {
        if (self::$map === null) {
            $custom = json_decode((string) Settings::get('emoji.custom', '{}'), true);
            self::$map = (is_array($custom) ? $custom : []) + EmojiMap::MAP;
            $keys = array_values(array_filter(array_keys(self::$map), static fn($k) => !isset(self::BUTTON_ONLY[(string) $k])));
            usort($keys, static fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
            self::$re = $keys ? '/(' . implode('|', array_map(static fn($k) => preg_quote((string) $k, '/'), $keys)) . ')\x{FE0F}?/u' : null;
        }
        return self::$map !== [] && self::$re !== null;
    }

    private static function norm(string $e): string
    {
        return str_replace("\u{FE0F}", '', trim($e));
    }
}

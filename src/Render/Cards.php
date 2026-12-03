<?php
declare(strict_types=1);

namespace Relay\Render;

use Relay\Channels\Emoji;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/**
 * Renders cards once and reuses the uploaded copies: Telegram file_id and VK photo attachment are
 * stored per content hash, so a repeated screen costs one API call and zero rendering.
 */
final class Cards
{
    public static function enabled(): bool
    {
        return Settings::bool('cards.enabled', true) && function_exists('imagettftext') && !Http::faked();
    }

    public static function hash(array $spec): string
    {
        $spec['_v'] = Card::VERSION;
        $spec['_b'] = (string) Settings::get('brand.name', 'Relay');
        ksort($spec);
        return sha1(json_encode($spec, JSON_UNESCAPED_UNICODE));
    }

    /** JPEG bytes (rendered on first use, then read from disk). */
    public static function bytes(array $spec): string
    {
        $file = Card::dir() . '/' . self::hash($spec) . '.jpg';
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        $jpg = Card::render($spec);
        @file_put_contents($file, $jpg, LOCK_EX);
        return $jpg;
    }

    private static function cached(string $hash): ?array
    {
        return DB::row('SELECT * FROM cards WHERE hash = ?', [$hash]);
    }

    private static function remember(string $hash, string $kind, string $field, string $value): void
    {
        DB::q("INSERT INTO cards (hash, kind, $field) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE $field = VALUES($field)", [$hash, $kind, $value]);
    }

    /** sendPhoto with the card; returns message_id or null (the caller then falls back to text). */
    public static function sendTelegram(int|string $chat, array $spec, string $caption, array $extra = []): ?int
    {
        $hash = self::hash($spec);
        $row = self::cached($hash);
        if (!empty($row['tg_file_id'])) {
            $mid = Telegram::sendMedia($chat, ['type' => 'photo', 'file_id' => $row['tg_file_id']], $caption, $extra);
            if ($mid !== null) {
                return $mid;
            }
        }
        $res = self::multipart('sendPhoto', ['chat_id' => $chat, 'caption' => Telegram::cut($caption, 1024), 'parse_mode' => 'HTML'] + $extra, 'photo', self::bytes($spec));
        if ($res === null) {
            return null;
        }
        if ($id = self::fileId($res)) {
            self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'tg_file_id', $id);
        }
        return (int) $res['message_id'];
    }

    /** Smooth screen change: the same message gets a new picture, caption and buttons. */
    public static function editTelegram(int|string $chat, int $messageId, array $spec, string $caption, array $markup): bool
    {
        $hash = self::hash($spec);
        $row = self::cached($hash);
        $media = ['type' => 'photo', 'caption' => Telegram::cut($caption, 1024), 'parse_mode' => 'HTML'];
        if (!empty($row['tg_file_id'])) {
            $res = Telegram::call('editMessageMedia', ['chat_id' => $chat, 'message_id' => $messageId, 'media' => $media + ['media' => $row['tg_file_id']], 'reply_markup' => $markup]);
            if ($res['ok'] ?? false) {
                return true;
            }
            if (str_contains((string) ($res['description'] ?? ''), 'not modified')) {
                return true;
            }
        }
        $res = self::multipart('editMessageMedia', ['chat_id' => $chat, 'message_id' => $messageId, 'media' => $media + ['media' => 'attach://card'], 'reply_markup' => $markup], 'card', self::bytes($spec));
        if (is_array($res) && ($id = self::fileId($res))) {
            self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'tg_file_id', $id);
        }
        return $res !== null;
    }

    /** VK photo attachment for $peer ("photo-123_456_key"); the uploaded photo is reused for other people. */
    public static function vkAttachment(int $peer, array $spec): ?string
    {
        $hash = self::hash($spec);
        $row = self::cached($hash);
        if (!empty($row['vk_photo'])) {
            return $row['vk_photo'];
        }
        $att = Vk::uploadFor($peer, 'photo', self::bytes($spec), 'card.jpg');
        if ($att) {
            self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'vk_photo', $att);
        }
        return $att;
    }

    private static function fileId(array $message): ?string
    {
        $photo = $message['photo'] ?? null;
        return is_array($photo) && $photo ? (string) end($photo)['file_id'] : null;
    }

    /** Multipart Bot API call with the card bytes attached under $field. */
    private static function multipart(string $method, array $params, string $field, string $bytes, bool $retry = true): ?array
    {
        $token = (string) Settings::get('telegram.token', '');
        $fields = [$field => ['bytes' => $bytes, 'name' => 'card.jpg', 'mime' => 'image/jpeg']];
        foreach (Emoji::apply($method, $params) as $k => $v) {
            $fields[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
        }
        $proxy = (string) Settings::get('telegram.proxy', '');
        $res = Http::upload(Telegram::base() . "/bot{$token}/{$method}", $fields, 30, $proxy !== '' ? ['proxy' => $proxy] : []);
        $json = $res['json'] ?? null;
        if (!($json['ok'] ?? false)) {
            $err = (string) ($json['description'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
            if (str_contains($err, 'not modified')) {
                return [];
            }
            Log::error("cards.$method: $err");
            if ($retry && Emoji::failed($err, $params['chat_id'] ?? null)) {
                return self::multipart($method, $params, $field, $bytes, false);
            }
            return null;
        }
        return is_array($json['result']) ? $json['result'] : [];
    }
}

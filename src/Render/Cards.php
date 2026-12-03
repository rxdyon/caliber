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

    public static function animated(): bool
    {
        return Settings::bool('cards.animated', true) && \Relay\AI\Voice::ffmpeg() !== null;
    }

    private static function animFile(string $hash): string
    {
        return Card::dir() . '/' . $hash . '.mp4';
    }

    /**
     * Animation for a card if it is ready: ['file_id' => …] or ['bytes' => …]. Otherwise queues the render
     * in the background and returns null, so this screen goes out as a photo and the next one moves.
     */
    private static function anim(string $hash, array $spec, ?array $row): ?array
    {
        if (!self::animated()) {
            return null;
        }
        if (!empty($row['tg_anim_id'])) {
            return ['file_id' => $row['tg_anim_id']];
        }
        if (is_file($f = self::animFile($hash))) {
            return ['bytes' => (string) file_get_contents($f)];
        }
        if (\Relay\Core\Kv::get('card.anim.' . $hash) === null) {
            \Relay\Core\Kv::set('card.anim.' . $hash, (string) time());
            \Relay\Core\Jobs::push('card_anim', ['spec' => $spec], 1);
        }
        return null;
    }

    /** Background job: renders the looping MP4 for a card. */
    public static function renderAnim(array $spec): void
    {
        $hash = self::hash($spec);
        if (!is_file($f = self::animFile($hash))) {
            Card::animate($spec, $f);
        }
    }

    /**
     * Background: renders the loops of every scenario screen ahead of time, so in Telegram even the first view
     * is animated. Works in ~40 s slices and re-queues itself; VK keeps still cards unless «vk.gif» is on.
     */
    public static function warm(): int
    {
        if (!self::animated() || !self::enabled()) {
            return 0;
        }
        $t = microtime(true);
        $left = 0;
        foreach (\Relay\Bot\Screens::allCards() as $spec) {
            $hash = self::hash($spec);
            if (is_file(self::animFile($hash)) || !empty(self::cached($hash)['tg_anim_id'])) {
                continue;
            }
            if (microtime(true) - $t > 40) {
                $left++;
                continue;
            }
            Card::animate($spec, self::animFile($hash));
        }
        $left && \Relay\Core\Jobs::push('cards_warm', [], 5);
        return $left;
    }

    private static function animId(array $message): ?string
    {
        return isset($message['animation']['file_id']) ? (string) $message['animation']['file_id'] : (isset($message['document']['file_id']) ? (string) $message['document']['file_id'] : null);
    }

    /** sendPhoto (or sendAnimation once the loop is rendered); returns message_id or null (caller falls back to text). */
    public static function sendTelegram(int|string $chat, array $spec, string $caption, array $extra = []): ?int
    {
        $hash = self::hash($spec);
        $row = self::cached($hash);
        if ($a = self::anim($hash, $spec, $row)) {
            $params = ['chat_id' => $chat, 'caption' => Telegram::cut($caption, 1024), 'parse_mode' => 'HTML'] + $extra;
            if (isset($a['file_id'])) {
                $res = Telegram::call('sendAnimation', Emoji::apply('sendAnimation', $params + ['animation' => $a['file_id']]));
                if ($res['ok'] ?? false) {
                    return (int) $res['result']['message_id'];
                }
            } elseif (is_array($res = self::multipart('sendAnimation', $params, 'animation', $a['bytes'], true, 'card.mp4', 'video/mp4')) && isset($res['message_id'])) {
                if ($id = self::animId($res)) {
                    self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'tg_anim_id', $id);
                }
                return (int) $res['message_id'];
            }
        }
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
        if ($a = self::anim($hash, $spec, $row)) {
            $am = ['type' => 'animation'] + $media;
            if (isset($a['file_id'])) {
                $res = Telegram::call('editMessageMedia', ['chat_id' => $chat, 'message_id' => $messageId, 'media' => $am + ['media' => $a['file_id']], 'reply_markup' => $markup]);
                if (($res['ok'] ?? false) || str_contains((string) ($res['description'] ?? ''), 'not modified')) {
                    return true;
                }
            } else {
                $res = self::multipart('editMessageMedia', ['chat_id' => $chat, 'message_id' => $messageId, 'media' => $am + ['media' => 'attach://card'], 'reply_markup' => $markup], 'card', $a['bytes'], true, 'card.mp4', 'video/mp4');
                if (is_array($res)) {
                    if ($id = self::animId($res)) {
                        self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'tg_anim_id', $id);
                    }
                    return true;
                }
            }
        }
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

    /**
     * Best VK attachment for a card right now: the looping GIF if it was already uploaded, otherwise the photo.
     * $swap receives true when the GIF is not ready yet: send the photo now, then call vkSwapLater() with the
     * message id and the job replaces the picture with the GIF in the same message (no wait in the chat).
     */
    public static function vkAttachment(int $peer, array $spec, ?bool &$swap = null): ?string
    {
        $hash = self::hash($spec);
        $row = self::cached($hash);
        $swap = false;
        // VK shows a GIF as a document with a play button, not inline: a still card by default, GIF only when asked
        if (self::animated() && Settings::bool('vk.gif', false)) {
            if (!empty($row['vk_doc'])) {
                return $row['vk_doc'];
            }
            $swap = true;
        }
        if (!empty($row['vk_photo'])) {
            return $row['vk_photo'];
        }
        $att = Vk::uploadFor($peer, 'photo', self::bytes($spec), 'card.jpg');
        if ($att) {
            self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'vk_photo', $att);
        }
        return $att;
    }

    /** Queues the photo → GIF swap for a sent VK message. $byCmid: the id is a conversation_message_id. */
    public static function vkSwapLater(int $peer, int $id, array $spec, string $text, ?array $keyboard, bool $byCmid = false): void
    {
        if ($id <= 0) {
            return;
        }
        $hash = self::hash($spec);
        \Relay\Core\Kv::set("vk.card.$peer." . ($byCmid ? 'c' : 'm') . $id, $hash);
        \Relay\Core\Jobs::push('vk_gif', ['peer' => $peer, 'id' => $id, 'cmid' => $byCmid, 'spec' => $spec, 'text' => $text, 'kb' => $keyboard], 1);
    }

    /** Background: render MP4 → GIF once, upload it as a VK document once, then edit the message if it still shows this card. */
    public static function vkGif(array $p): void
    {
        $spec = (array) $p['spec'];
        $hash = self::hash($spec);
        $row = self::cached($hash);
        $doc = $row['vk_doc'] ?? null;
        if (!$doc) {
            $mp4 = self::animFile($hash);
            if (!is_file($mp4) && !Card::animate($spec, $mp4)) {
                return;
            }
            $gif = Card::dir() . '/' . $hash . '.gif';
            if (!is_file($gif) && !Card::gif($mp4, $gif)) {
                return;
            }
            $doc = Vk::uploadFor((int) $p['peer'], 'doc', (string) file_get_contents($gif), 'relay.gif');
            if (!$doc) {
                return;
            }
            self::remember($hash, (string) ($spec['kind'] ?? 'card'), 'vk_doc', $doc);
        }
        $key = 'vk.card.' . (int) $p['peer'] . '.' . (!empty($p['cmid']) ? 'c' : 'm') . (int) $p['id'];
        if (\Relay\Core\Kv::get($key) !== $hash) {
            return; // the message has moved on to another screen
        }
        $kb = $p['kb'] ?? null;
        $res = Vk::call('messages.edit', array_filter([
            'peer_id' => (int) $p['peer'], (!empty($p['cmid']) ? 'conversation_message_id' : 'message_id') => (int) $p['id'],
            'message' => Vk::plain((string) $p['text']), 'attachment' => $doc, 'dont_parse_links' => 1, 'keep_forward_messages' => 1,
            'keyboard' => is_array($kb) && !empty($kb['inline']) ? json_encode($kb, JSON_UNESCAPED_UNICODE) : null,
        ], static fn($v) => $v !== null));
        if (!isset($res['response']) && str_contains((string) Vk::$lastError, 'ccess')) {
            DB::q('UPDATE cards SET vk_doc = NULL WHERE hash = ?', [$hash]); // doc not reusable in this chat — upload again next time
        }
    }

    private static function fileId(array $message): ?string
    {
        $photo = $message['photo'] ?? null;
        return is_array($photo) && $photo ? (string) end($photo)['file_id'] : null;
    }

    /** Multipart Bot API call with the card bytes attached under $field. */
    private static function multipart(string $method, array $params, string $field, string $bytes, bool $retry = true, string $name = 'card.jpg', string $mime = 'image/jpeg'): ?array
    {
        $token = (string) Settings::get('telegram.token', '');
        $fields = [$field => ['bytes' => $bytes, 'name' => $name, 'mime' => $mime]];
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
                return self::multipart($method, $params, $field, $bytes, false, $name, $mime);
            }
            return null;
        }
        return is_array($json['result']) ? $json['result'] : [];
    }
}

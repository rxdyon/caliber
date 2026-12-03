<?php
declare(strict_types=1);

namespace Relay\Channels;

use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/** VK community API client: Bots Long Poll or Callback API, messages, media upload, one-click setup. */
final class Vk
{
    public const VERSION = '5.199';

    public static ?string $lastError = null;

    public static function enabled(): bool
    {
        return (string) Settings::get('vk.token', '') !== '';
    }

    public static function call(string $method, array $params = [], ?string $token = null, int $timeout = 15): ?array
    {
        $token ??= (string) Settings::get('vk.token', '');
        if ($token === '') {
            return null;
        }
        $res = Http::postForm("https://api.vk.com/method/{$method}", [...$params, 'access_token' => $token, 'v' => self::VERSION], $timeout);
        $json = $res['json'] ?? null;
        self::$lastError = null;
        if (isset($json['error']) || $json === null) {
            self::$lastError = (string) ($json['error']['error_msg'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
            Log::error("vk.$method: " . self::$lastError);
        }
        return $json;
    }

    /** Sends a message to a VK user; returns the message id or null. */
    public static function send(int|string $peerId, string $text, ?array $keyboard = null, ?string $attachment = null): ?int
    {
        $params = [
            'peer_id'          => $peerId,
            'random_id'        => random_int(1, PHP_INT_MAX),
            'message'          => mb_substr(self::plain($text), 0, 4096),
            'dont_parse_links' => 1,
        ];
        if ($keyboard !== null) {
            $params['keyboard'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
        }
        if ($attachment) {
            $params['attachment'] = $attachment;
        }
        $res = self::call('messages.send', $params);
        return isset($res['response']) ? (int) $res['response'] : null;
    }

    /** VK has no HTML: turn our markup into plain text. */
    public static function plain(string $html): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $html);
        $text = preg_replace('~<a\s+href="([^"]+)"[^>]*>(.*?)</a>~iu', '$2 ($1)', (string) $text);
        return html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Text-button keyboard: [[label, color, cmd], ...] rows; colors: primary, secondary, positive, negative. Link buttons: [label, 'link', url]. */
    public static function keyboard(array $rows, bool $inline = false): array
    {
        return [
            'one_time' => false,
            'inline'   => $inline,
            'buttons'  => array_map(static fn(array $row) => array_map(static fn(array $b) => ($b[1] ?? '') === 'link'
                ? ['action' => ['type' => 'open_link', 'label' => mb_substr($b[0], 0, 40), 'link' => $b[2]]]
                : [
                    'action' => ['type' => 'text', 'label' => mb_substr($b[0], 0, 40), 'payload' => json_encode(['cmd' => $b[2] ?? $b[0]], JSON_UNESCAPED_UNICODE)],
                    'color'  => $b[1] ?? 'secondary',
                ], $row), $rows),
        ];
    }

    public static function userName(int $userId): array
    {
        $res = self::call('users.get', ['user_ids' => $userId, 'fields' => 'screen_name']);
        $u = $res['response'][0] ?? null;
        return $u ? [trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')), $u['screen_name'] ?? null] : ['VK ' . $userId, null];
    }

    /**
     * Normalises VK attachments to our format:
     * ['type' => photo|document|voice|video|sticker|link, 'url' => ..., 'name' => ..., 'vk' => 'photo1_2_key']
     */
    public static function attachments(array $msg): ?array
    {
        $out = [];
        foreach ($msg['attachments'] ?? [] as $a) {
            $t = $a['type'] ?? '';
            $o = $a[$t] ?? [];
            $ref = isset($o['owner_id'], $o['id']) ? $t . $o['owner_id'] . '_' . $o['id'] . (isset($o['access_key']) ? '_' . $o['access_key'] : '') : null;
            switch ($t) {
                case 'photo':
                    $sizes = $o['sizes'] ?? [];
                    usort($sizes, static fn($x, $y) => ($y['width'] ?? 0) * ($y['height'] ?? 0) <=> ($x['width'] ?? 0) * ($x['height'] ?? 0));
                    $out[] = ['type' => 'photo', 'url' => $sizes[0]['url'] ?? ($o['orig_photo']['url'] ?? null), 'vk' => $ref];
                    break;
                case 'doc':
                    $out[] = ['type' => 'document', 'url' => $o['url'] ?? null, 'name' => $o['title'] ?? 'file', 'vk' => $ref];
                    break;
                case 'audio_message':
                    $out[] = ['type' => 'voice', 'url' => $o['link_ogg'] ?? ($o['link_mp3'] ?? null), 'vk' => $ref, 'text' => $o['transcript'] ?? null];
                    break;
                case 'video':
                    $out[] = ['type' => 'link', 'url' => 'https://vk.com/video' . ($o['owner_id'] ?? '') . '_' . ($o['id'] ?? ''), 'name' => $o['title'] ?? 'видео'];
                    break;
                case 'sticker':
                    $img = end($o['images']) ?: [];
                    $out[] = ['type' => 'sticker_img', 'url' => $img['url'] ?? null];
                    break;
                case 'wall':
                    $out[] = ['type' => 'link', 'url' => 'https://vk.com/wall' . ($o['from_id'] ?? $o['owner_id'] ?? '') . '_' . ($o['id'] ?? ''), 'name' => 'запись'];
                    break;
                case 'link':
                    $out[] = ['type' => 'link', 'url' => $o['url'] ?? null, 'name' => $o['title'] ?? 'ссылка'];
                    break;
                default:
                    $out[] = ['type' => 'link', 'url' => null, 'name' => $t];
            }
        }
        return $out ?: null;
    }

    /** Uploads bytes for a message to $peer: photos as photos, everything else as a document. Returns an attachment string. */
    public static function uploadFor(int $peer, string $type, string $bytes, string $filename): ?string
    {
        if ($type === 'photo') {
            $srv = self::call('photos.getMessagesUploadServer', ['peer_id' => $peer]);
            $url = $srv['response']['upload_url'] ?? null;
            if (!$url) {
                return null;
            }
            $up = Http::upload($url, ['photo' => ['bytes' => $bytes, 'name' => $filename ?: 'photo.jpg', 'mime' => 'image/jpeg']]);
            $j = $up['json'] ?? [];
            if (empty($j['photo']) || $j['photo'] === '[]') {
                return null;
            }
            $saved = self::call('photos.saveMessagesPhoto', ['photo' => $j['photo'], 'server' => $j['server'], 'hash' => $j['hash']]);
            $p = $saved['response'][0] ?? null;
            return $p ? 'photo' . $p['owner_id'] . '_' . $p['id'] . (isset($p['access_key']) ? '_' . $p['access_key'] : '') : null;
        }
        $docType = $type === 'voice' ? 'audio_message' : 'doc';
        $srv = self::call('docs.getMessagesUploadServer', ['peer_id' => $peer, 'type' => $docType]);
        $url = $srv['response']['upload_url'] ?? null;
        if (!$url) {
            return null;
        }
        $up = Http::upload($url, ['file' => ['bytes' => $bytes, 'name' => $filename ?: 'file.bin', 'mime' => 'application/octet-stream']]);
        $file = $up['json']['file'] ?? null;
        if (!$file) {
            return null;
        }
        $saved = self::call('docs.save', ['file' => $file, 'title' => $filename ?: 'file']);
        $d = $saved['response'][$saved['response']['type'] ?? 'doc'] ?? null;
        return $d ? ($docType === 'audio_message' ? 'audio_message' : 'doc') . $d['owner_id'] . '_' . $d['id'] . (isset($d['access_key']) ? '_' . $d['access_key'] : '') : null;
    }

    /**
     * One-click setup from a community token: enables messages and bot features, turns on Bots Long Poll
     * with the events we use. Returns [ok, group info|null, list of steps].
     */
    public static function connect(string $token): array
    {
        $steps = [];
        $g = self::call('groups.getById', ['fields' => 'can_message,screen_name'], $token);
        $group = $g['response']['groups'][0] ?? ($g['response'][0] ?? null);
        if (!$group) {
            return [false, null, ['Токен не подошёл: ' . (self::$lastError ?? 'нет ответа')]];
        }
        $gid = (int) $group['id'];
        $steps[] = 'Сообщество: ' . $group['name'] . ' (club' . $gid . ')';
        $r = self::call('groups.setSettings', ['group_id' => $gid, 'messages' => 1, 'bots_capabilities' => 1, 'bots_start_button' => 1, 'bots_add_to_chat' => 1], $token);
        $steps[] = isset($r['response']) ? 'Сообщения и возможности ботов включены, кнопка «Начать» показана' : 'Не удалось включить сообщения: ' . self::$lastError;
        $r = self::call('groups.setLongPollSettings', [
            'group_id' => $gid, 'enabled' => 1, 'api_version' => self::VERSION,
            'message_new' => 1, 'message_allow' => 1, 'message_deny' => 1, 'message_edit' => 0, 'message_reply' => 0, 'message_event' => 1,
        ], $token);
        $steps[] = isset($r['response']) ? 'Bots Long Poll включён (сообщения, кнопки, беседы)' : 'Long Poll: ' . self::$lastError;
        return [true, $group, $steps];
    }
}

<?php
declare(strict_types=1);

namespace Relay\Channels;

use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/** VK community API client (Callback API + messages.send). */
final class Vk
{
    private const VERSION = '5.199';

    public static function enabled(): bool
    {
        return (string) Settings::get('vk.token', '') !== '';
    }

    public static function call(string $method, array $params = []): ?array
    {
        $token = (string) Settings::get('vk.token', '');
        if ($token === '') {
            return null;
        }
        $res = Http::postForm("https://api.vk.com/method/{$method}", [...$params, 'access_token' => $token, 'v' => self::VERSION]);
        $json = $res['json'] ?? null;
        if (isset($json['error']) || $json === null) {
            Log::error("vk.$method: " . ($json['error']['error_msg'] ?? $res['error'] ?? 'HTTP ' . $res['code']));
        }
        return $json;
    }

    /** Sends a message to a VK user; returns the message id or null. */
    public static function send(int|string $peerId, string $text, ?array $keyboard = null): ?int
    {
        $params = [
            'peer_id'   => $peerId,
            'random_id' => random_int(1, PHP_INT_MAX),
            'message'   => mb_substr(self::plain($text), 0, 4096),
            'dont_parse_links' => 1,
        ];
        if ($keyboard !== null) {
            $params['keyboard'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
        }
        $res = self::call('messages.send', $params);
        return isset($res['response']) ? (int) $res['response'] : null;
    }

    /** VK has no HTML: turn our markup into plain text. */
    public static function plain(string $html): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $html);
        return html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Text-button keyboard: [[label, color], ...] rows; colors: primary, secondary, positive, negative. */
    public static function keyboard(array $rows, bool $inline = false): array
    {
        return [
            'one_time' => false,
            'inline'   => $inline,
            'buttons'  => array_map(static fn(array $row) => array_map(static fn(array $b) => [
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
}

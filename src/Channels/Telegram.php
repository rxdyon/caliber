<?php
declare(strict_types=1);

namespace Relay\Channels;

use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/** Telegram Bot API client. */
final class Telegram
{
    public static function enabled(): bool
    {
        return (string) Settings::get('telegram.token', '') !== '';
    }

    public static function call(string $method, array $params = []): ?array
    {
        $token = (string) Settings::get('telegram.token', '');
        if ($token === '') {
            return null;
        }
        $res = Http::postJson("https://api.telegram.org/bot{$token}/{$method}", $params);
        $json = $res['json'] ?? null;
        if (!($json['ok'] ?? false)) {
            Log::error("telegram.$method: " . ($json['description'] ?? $res['error'] ?? 'HTTP ' . $res['code']));
            return $json ?? ['ok' => false, 'description' => $res['error'] ?: 'network error'];
        }
        return $json;
    }

    /** Sends a message; returns the Telegram message_id or null. */
    public static function send(int|string $chatId, string $html, array $extra = []): ?int
    {
        $res = self::call('sendMessage', [
            'chat_id'                  => $chatId,
            'text'                     => mb_substr($html, 0, 4096),
            'parse_mode'               => 'HTML',
            'link_preview_options'     => ['is_disabled' => true],
            ...$extra,
        ]);
        return ($res['ok'] ?? false) ? (int) $res['result']['message_id'] : null;
    }

    public static function inlineKeyboard(array $rows): array
    {
        return ['reply_markup' => ['inline_keyboard' => $rows]];
    }

    public static function replyKeyboard(array $rows): array
    {
        return ['reply_markup' => [
            'keyboard'        => array_map(static fn($r) => array_map(static fn($t) => ['text' => $t], $r), $rows),
            'resize_keyboard' => true,
            'is_persistent'   => true,
        ]];
    }

    /** True when the last error says the user blocked the bot. */
    public static function isBlockedError(?array $res): bool
    {
        return isset($res['error_code']) && (int) $res['error_code'] === 403;
    }

    public static function setWebhook(string $url, string $secret): array
    {
        return self::call('setWebhook', [
            'url'                  => $url,
            'secret_token'         => $secret,
            'allowed_updates'      => ['message', 'edited_message', 'callback_query', 'my_chat_member'],
            'drop_pending_updates' => false,
            'max_connections'      => 20,
        ]) ?? ['ok' => false, 'description' => 'token is not set'];
    }

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

<?php
declare(strict_types=1);

namespace Relay\Channels;

use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/** Telegram Bot API client. */
final class Telegram
{
    /** Media types we can relay, mapped to their send method and field. */
    public const MEDIA = [
        'photo'      => ['sendPhoto', 'photo'],
        'document'   => ['sendDocument', 'document'],
        'video'      => ['sendVideo', 'video'],
        'voice'      => ['sendVoice', 'voice'],
        'audio'      => ['sendAudio', 'audio'],
        'animation'  => ['sendAnimation', 'animation'],
        'video_note' => ['sendVideoNote', 'video_note'],
        'sticker'    => ['sendSticker', 'sticker'],
    ];

    public static ?array $last = null;

    public static function enabled(): bool
    {
        return (string) Settings::get('telegram.token', '') !== '';
    }

    /** API base: api.telegram.org or a relay (Cloudflare worker / Vercel) when Telegram is slow from the server. */
    public static function base(): string
    {
        return rtrim((string) Settings::get('telegram.api_base', 'https://api.telegram.org'), '/') ?: 'https://api.telegram.org';
    }

    private static function opt(): array
    {
        $proxy = (string) Settings::get('telegram.proxy', '');
        return $proxy !== '' ? ['proxy' => $proxy] : [];
    }

    public static function call(string $method, array $params = [], int $timeout = 15): ?array
    {
        $token = (string) Settings::get('telegram.token', '');
        if ($token === '') {
            return null;
        }
        $orig = $params;
        $params = Emoji::apply($method, $params);
        $res = Http::postJson(self::base() . "/bot{$token}/{$method}", $params, [], $timeout, self::opt());
        $json = $res['json'] ?? null;
        if (!($json['ok'] ?? false) && $params !== $orig && Emoji::failed((string) ($json['description'] ?? ''), $orig['chat_id'] ?? null)) {
            $params = Emoji::apply($method, $orig); // icons are off now; colours stay
            $res = Http::postJson(self::base() . "/bot{$token}/{$method}", $params, [], $timeout, self::opt());
            $json = $res['json'] ?? null;
            if (!($json['ok'] ?? false) && $params !== $orig) {
                Settings::set('emoji.style', '0');
                $res = Http::postJson(self::base() . "/bot{$token}/{$method}", $orig, [], $timeout, self::opt());
                $json = $res['json'] ?? null;
            }
        }
        if (!($json['ok'] ?? false) && isset($orig['message_effect_id']) && stripos((string) ($json['description'] ?? ''), 'effect') !== false) {
            unset($orig['message_effect_id']); // effects are a nicety, never a reason to lose a message
            return self::call($method, $orig, $timeout);
        }
        if (!($json['ok'] ?? false)) {
            if ($method !== 'getUpdates' || ($json['error_code'] ?? 0) !== 409) {
                Log::error("telegram.$method: " . ($json['description'] ?? ($res['error'] ?: 'HTTP ' . $res['code'])));
            }
            $json ??= ['ok' => false, 'description' => $res['error'] ?: 'network error'];
        }
        return self::$last = $json;
    }

    /** Full-screen message effects (private chats only): 🎉 confetti, ❤️ hearts, 🔥 fire, 👍 like. */
    public const EFFECTS = ['party' => '5046509860389126442', 'heart' => '5159385139981059251', 'fire' => '5104841245755180586', 'like' => '5107584321108051014'];

    /** ['message_effect_id' => …] for a private chat, or [] when effects are off / it is a group. */
    public static function effect(string $name, int|string $chatId): array
    {
        return isset(self::EFFECTS[$name]) && (int) $chatId > 0 && Settings::bool('telegram.effects', true) ? ['message_effect_id' => self::EFFECTS[$name]] : [];
    }

    /** Sends a message; returns the Telegram message_id or null. */
    public static function send(int|string $chatId, string $html, array $extra = []): ?int
    {
        $res = self::call('sendMessage', [
            'chat_id'              => $chatId,
            'text'                 => self::cut($html, 4096),
            'parse_mode'           => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            ...$extra,
        ]);
        return ($res['ok'] ?? false) ? (int) $res['result']['message_id'] : null;
    }

    /**
     * Sends a file by file_id or URL with an optional HTML caption. Returns message_id or null.
     * $media = ['type' => 'photo', 'file_id' => ...] or ['type' => 'photo', 'url' => ...]
     */
    public static function sendMedia(int|string $chatId, array $media, string $captionHtml = '', array $extra = []): ?int
    {
        [$method, $field] = self::MEDIA[$media['type']] ?? self::MEDIA['document'];
        $params = ['chat_id' => $chatId, $field => $media['file_id'] ?? $media['url'] ?? ''] + $extra;
        if ($captionHtml !== '' && !in_array($media['type'], ['sticker', 'video_note'], true)) {
            $params['caption'] = self::cut($captionHtml, 1024);
            $params['parse_mode'] = 'HTML';
        }
        $res = self::call($method, $params, 60);
        return ($res['ok'] ?? false) ? (int) $res['result']['message_id'] : null;
    }

    /** Uploads raw bytes (voice notes from TTS, files from VK). Returns the Bot API result or null. */
    public static function upload(int|string $chatId, string $type, string $bytes, string $filename, string $mime, array $extra = []): ?array
    {
        $token = (string) Settings::get('telegram.token', '');
        [$method, $field] = self::MEDIA[$type] ?? self::MEDIA['document'];
        $fields = ['chat_id' => (string) $chatId, $field => ['bytes' => $bytes, 'name' => $filename, 'mime' => $mime]];
        foreach ($extra as $k => $v) {
            $fields[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
        }
        $res = Http::upload(self::base() . "/bot{$token}/{$method}", $fields, 90, self::opt());
        $json = $res['json'] ?? null;
        if (!($json['ok'] ?? false)) {
            Log::error("telegram.$method upload: " . ($json['description'] ?? ($res['error'] ?: 'HTTP ' . $res['code'])));
            return null;
        }
        return $json['result'];
    }

    /** Downloads a file the bot received (up to 20 MB). Returns [bytes, path] or null. */
    public static function download(string $fileId): ?array
    {
        $res = self::call('getFile', ['file_id' => $fileId]);
        $path = $res['result']['file_path'] ?? null;
        if (!$path) {
            return null;
        }
        $token = (string) Settings::get('telegram.token', '');
        $file = Http::get(self::base() . "/file/bot{$token}/{$path}", 60, [], self::opt());
        return $file['code'] === 200 && $file['raw'] !== '' ? [$file['raw'], $path] : null;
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

    public const UPDATES = ['message', 'edited_message', 'callback_query', 'my_chat_member'];

    public static function setWebhook(string $url, string $secret): array
    {
        return self::call('setWebhook', [
            'url'                  => $url,
            'secret_token'         => $secret,
            'allowed_updates'      => self::UPDATES,
            'drop_pending_updates' => false,
            'max_connections'      => 40,
        ]) ?? ['ok' => false, 'description' => 'token is not set'];
    }

    /** Commands shown in the "/" menu: customers in private chats, the team in groups. */
    public static function setCommands(): void
    {
        self::call('setMyCommands', ['scope' => ['type' => 'all_private_chats'], 'language_code' => 'ru', 'commands' => [
            ['command' => 'start', 'description' => 'Главное меню'],
            ['command' => 'status', 'description' => 'Что с моим обращением'],
            ['command' => 'end', 'description' => 'Завершить диалог'],
            ['command' => 'ai', 'description' => 'Спросить ИИ-помощника'],
            ['command' => 'operator', 'description' => 'Позвать оператора'],
            ['command' => 'tickets', 'description' => 'Мои обращения'],
            ['command' => 'help', 'description' => 'Все команды'],
            ['command' => 'terms', 'description' => 'Документы и персональные данные'],
            ['command' => 'revoke', 'description' => 'Отозвать согласие на обработку данных'],
        ]]);
        self::call('setMyCommands', ['scope' => ['type' => 'all_private_chats'], 'commands' => [
            ['command' => 'start', 'description' => 'Main menu'],
            ['command' => 'status', 'description' => 'My request status'],
            ['command' => 'end', 'description' => 'End the chat'],
            ['command' => 'ai', 'description' => 'Ask the AI assistant'],
            ['command' => 'operator', 'description' => 'Talk to an agent'],
            ['command' => 'tickets', 'description' => 'My requests'],
            ['command' => 'help', 'description' => 'All commands'],
            ['command' => 'terms', 'description' => 'Documents and personal data'],
            ['command' => 'revoke', 'description' => 'Withdraw consent'],
        ]]);
        self::call('setMyCommands', ['scope' => ['type' => 'all_group_chats'], 'commands' => [
            ['command' => 'help', 'description' => 'Как работать с тикетами'],
            ['command' => 'stats', 'description' => 'Сводка за 7 дней'],
            ['command' => 'close', 'description' => 'Закрыть тикет'],
            ['command' => 'toai', 'description' => 'Передать диалог ИИ-помощнику'],
            ['command' => 'next', 'description' => 'Взять следующий свободный'],
            ['command' => 'agents', 'description' => 'Команда'],
            ['command' => 'invite', 'description' => 'Пригласить сотрудника'],
            ['command' => 'bind', 'description' => 'Сделать группу пультом поддержки'],
        ]]);
    }

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Cuts HTML text without breaking an entity or leaving a dangling tag. */
    public static function cut(string $html, int $limit): string
    {
        if (mb_strlen($html) <= $limit) {
            return $html;
        }
        $cut = mb_substr($html, 0, $limit - 1);
        $cut = preg_replace('~<[^>]*$~u', '', $cut);
        $cut = preg_replace('~&[a-z#0-9]*$~iu', '', (string) $cut);
        return strip_tags((string) $cut) . '…'; // tags dropped: an unclosed <b> would make Telegram reject the message
    }
}

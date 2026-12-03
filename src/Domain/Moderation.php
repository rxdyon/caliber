<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Channels\Telegram;
use Relay\Core\DB;

/** Group moderation commands: /warn /mute /kick /ban /unban (staff with manager rank and above). */
final class Moderation
{
    public const WARN_LIMIT = 3;           // third warning turns into a mute
    public const WARN_MUTE_MINUTES = 60;

    /** "30m", "2h", "1d" → minutes */
    public static function parseDuration(?string $s, int $default): int
    {
        if ($s === null || !preg_match('/^(\d{1,4})([mhd])$/i', $s, $m)) {
            return $default;
        }
        return (int) $m[1] * ['m' => 1, 'h' => 60, 'd' => 1440][strtolower($m[2])];
    }

    /** Executes an action and returns a human-readable result line for the chat. */
    public static function apply(int $chatId, int $userId, string $userName, string $action, string $reason, ?int $minutes, array $agent): string
    {
        $until = $minutes ? time() + $minutes * 60 : 0;
        $who = '<a href="tg://user?id=' . $userId . '">' . Telegram::escape($userName) . '</a>';

        if ($action === 'warn') {
            $warns = 1 + (int) DB::val(
                "SELECT COUNT(*) FROM moderation WHERE chat_id = ? AND user_id = ? AND action = 'warn' AND created_at > NOW() - INTERVAL 30 DAY",
                [$chatId, $userId]
            );
            self::log($chatId, $userId, $userName, 'warn', $reason, null, $agent);
            if ($warns >= self::WARN_LIMIT) {
                return self::apply($chatId, $userId, $userName, 'mute', "{$warns}/" . self::WARN_LIMIT . ' предупреждений', self::WARN_MUTE_MINUTES, $agent);
            }
            return "⚠️ {$who}: предупреждение {$warns}/" . self::WARN_LIMIT . ($reason ? ' · ' . Telegram::escape($reason) : '');
        }

        $res = match ($action) {
            'mute'  => Telegram::call('restrictChatMember', [
                'chat_id' => $chatId, 'user_id' => $userId, 'until_date' => $until,
                'permissions' => ['can_send_messages' => false],
            ]),
            'kick'  => Telegram::call('banChatMember', ['chat_id' => $chatId, 'user_id' => $userId, 'until_date' => time() + 60]),
            'ban'   => Telegram::call('banChatMember', ['chat_id' => $chatId, 'user_id' => $userId, 'until_date' => $until, 'revoke_messages' => true]),
            'unban' => self::unban($chatId, $userId),
            default => ['ok' => false, 'description' => 'unknown action'],
        };
        if (!($res['ok'] ?? false)) {
            return '✖️ Не получилось: ' . Telegram::escape($res['description'] ?? 'нет прав у бота');
        }
        self::log($chatId, $userId, $userName, $action, $reason, $minutes, $agent);
        $verb = ['mute' => '🔇 мут', 'kick' => '👢 кик', 'ban' => '⛔ бан', 'unban' => '♻️ разбан'][$action];
        $span = $minutes && $action !== 'kick' ? ' на ' . self::humanize($minutes) : ($action === 'ban' ? ' навсегда' : '');
        return "{$verb}{$span}: {$who}" . ($reason ? ' · ' . Telegram::escape($reason) : '');
    }

    private static function unban(int $chatId, int $userId): ?array
    {
        Telegram::call('restrictChatMember', [
            'chat_id' => $chatId, 'user_id' => $userId,
            'permissions' => ['can_send_messages' => true, 'can_send_other_messages' => true, 'can_add_web_page_previews' => true],
        ]);
        return Telegram::call('unbanChatMember', ['chat_id' => $chatId, 'user_id' => $userId, 'only_if_banned' => true]);
    }

    private static function log(int $chatId, int $userId, string $userName, string $action, string $reason, ?int $minutes, array $agent): void
    {
        DB::insert('moderation', [
            'chat_id' => $chatId, 'user_id' => $userId, 'user_name' => mb_substr($userName, 0, 120),
            'action' => $action, 'reason' => mb_substr($reason, 0, 255), 'minutes' => $minutes, 'agent_id' => $agent['id'],
        ]);
    }

    public static function humanize(int $minutes): string
    {
        return match (true) {
            $minutes % 1440 === 0 => ($minutes / 1440) . ' дн',
            $minutes % 60 === 0   => ($minutes / 60) . ' ч',
            default               => $minutes . ' мин',
        };
    }
}

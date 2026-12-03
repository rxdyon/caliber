<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Bot\Texts;
use Relay\Channels\Telegram;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\Settings;

/**
 * Mirrors tickets into the staff Telegram group.
 * Forum groups get one topic per ticket; regular groups get a card, and follow-ups are replies to it.
 */
final class StaffDesk
{
    public static function chatId(): ?int
    {
        $id = (string) Settings::get('telegram.staff_chat', '');
        return $id !== '' && Telegram::enabled() ? (int) $id : null;
    }

    public static function isForum(): bool
    {
        return Settings::bool('telegram.staff_forum');
    }

    public static function announce(array $ticket, array $contact, string $text, bool $isNew): void
    {
        $chat = self::chatId();
        if ($chat === null) {
            return;
        }
        $channelIcon = ['telegram' => '✈️', 'vk' => '🟦', 'web' => '🌐'][$contact['channel']] ?? '•';
        $name = Telegram::escape(Contacts::displayName($contact));
        $url = Contacts::profileUrl($contact);
        $who = $url ? "<a href=\"" . Telegram::escape($url) . "\">{$name}</a>" : $name;

        if ($isNew) {
            $topic = null;
            if (self::isForum()) {
                $res = Telegram::call('createForumTopic', [
                    'chat_id'    => $chat,
                    'name'       => mb_substr("#{$ticket['public_id']} · {$contact['name']}", 0, 120),
                    'icon_color' => $ticket['category'] === 'complaint' ? 0xFF93B2 : ($ticket['category'] === 'bug' ? 0xFFD67E : 0x6FB9F0),
                ]);
                $topic = $res['result']['message_thread_id'] ?? null;
            }
            $card = sprintf(
                "%s <b>#%s</b> · %s\n%s · %s\n\n%s",
                $channelIcon,
                $ticket['public_id'],
                Texts::get('category.' . $ticket['category']),
                $who,
                $contact['channel'],
                Telegram::escape($text)
            );
            $extra = Telegram::inlineKeyboard([[
                ['text' => '🙋 Взять', 'callback_data' => "take:{$ticket['id']}"],
                ['text' => '✨ Черновик ИИ', 'callback_data' => "draft:{$ticket['id']}"],
                ['text' => '✅ Закрыть', 'callback_data' => "close:{$ticket['id']}"],
            ], [
                ['text' => '↗ Открыть в панели', 'url' => Config::url('panel/tickets/' . $ticket['id'])],
            ]]);
            if ($topic) {
                $extra['message_thread_id'] = $topic;
            }
            $mid = Telegram::send($chat, $card, $extra);
            DB::q('UPDATE tickets SET staff_topic_id = ?, staff_card_id = ? WHERE id = ?', [$topic, $mid, $ticket['id']]);
            if ($mid) {
                self::link($chat, $mid, (int) $ticket['id']);
            }
            return;
        }

        $ticket = Tickets::find((int) $ticket['id']);
        $extra = [];
        if ($ticket['staff_topic_id']) {
            $extra['message_thread_id'] = (int) $ticket['staff_topic_id'];
            if ($ticket['status'] === 'open') {
                Telegram::call('reopenForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id']]);
            }
        } elseif ($ticket['staff_card_id']) {
            $extra['reply_parameters'] = ['message_id' => (int) $ticket['staff_card_id'], 'allow_sending_without_reply' => true];
        }
        $mid = Telegram::send($chat, "{$channelIcon} <b>#{$ticket['public_id']}</b> · {$name}\n" . Telegram::escape($text), $extra);
        if ($mid) {
            self::link($chat, $mid, (int) $ticket['id']);
        }
    }

    /** Copies panel activity into the staff chat so the team sees everything in one place. */
    public static function mirror(array $ticket, string $html): void
    {
        $chat = self::chatId();
        if ($chat === null) {
            return;
        }
        $ticket = Tickets::find((int) $ticket['id']);
        $extra = $ticket['staff_topic_id'] ? ['message_thread_id' => (int) $ticket['staff_topic_id']] : [];
        if (!$extra && $ticket['staff_card_id']) {
            $extra['reply_parameters'] = ['message_id' => (int) $ticket['staff_card_id'], 'allow_sending_without_reply' => true];
        }
        $mid = Telegram::send($chat, $html, $extra + ['disable_notification' => true]);
        if ($mid) {
            self::link($chat, $mid, (int) $ticket['id']);
        }
    }

    public static function closed(array $ticket, ?array $agent): void
    {
        $chat = self::chatId();
        if ($chat === null) {
            return;
        }
        $ticket = Tickets::find((int) $ticket['id']);
        self::mirror($ticket, '✅ <b>#' . $ticket['public_id'] . '</b> закрыт' . ($agent ? ' · ' . Telegram::escape($agent['name']) : ''));
        if ($ticket['staff_topic_id']) {
            Telegram::call('closeForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id']]);
        }
    }

    public static function link(int $chat, int $messageId, int $ticketId): void
    {
        DB::q('INSERT IGNORE INTO staff_links (chat_id, message_id, ticket_id) VALUES (?, ?, ?)', [$chat, $messageId, $ticketId]);
    }

    /** Which ticket does a staff-chat message belong to (by topic or by the replied message)? */
    public static function ticketFor(array $message): ?array
    {
        $chat = (int) $message['chat']['id'];
        if (!empty($message['message_thread_id']) && !empty($message['is_topic_message'])) {
            $t = DB::row('SELECT * FROM tickets WHERE staff_topic_id = ? ORDER BY id DESC LIMIT 1', [(int) $message['message_thread_id']]);
            if ($t) {
                return $t;
            }
        }
        $replyTo = $message['reply_to_message']['message_id'] ?? null;
        if ($replyTo) {
            $id = DB::val('SELECT ticket_id FROM staff_links WHERE chat_id = ? AND message_id = ?', [$chat, (int) $replyTo]);
            return $id ? Tickets::find((int) $id) : null;
        }
        return null;
    }
}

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

    /** Topics are used only when the group is a forum AND the bot may manage topics; otherwise cards + replies. */
    public static function isForum(): bool
    {
        return Settings::bool('telegram.staff_forum') && Settings::bool('telegram.can_topics', true);
    }

    /**
     * Re-reads the staff group: forum on/off and the bot's rights. Called on /bind, on start of the poller,
     * when the bot's rights change and every 10 minutes by the worker. Returns a short status for the panel.
     */
    public static function refresh(): array
    {
        $chat = self::chatId();
        if ($chat === null) {
            return ['ok' => false, 'text' => 'Группа команды не привязана'];
        }
        $info = Telegram::call('getChat', ['chat_id' => $chat]);
        if (!($info['ok'] ?? false)) {
            return ['ok' => false, 'text' => 'Бот не видит группу: ' . ($info['description'] ?? 'ошибка')];
        }
        $forum = !empty($info['result']['is_forum']);
        $me = Telegram::call('getMe');
        $member = Telegram::call('getChatMember', ['chat_id' => $chat, 'user_id' => (int) ($me['result']['id'] ?? 0)]);
        $m = $member['result'] ?? [];
        $admin = in_array($m['status'] ?? '', ['administrator', 'creator'], true);
        $topics = $admin && (($m['status'] ?? '') === 'creator' || !empty($m['can_manage_topics']));
        $was = Settings::bool('telegram.can_topics', true) && Settings::bool('telegram.staff_forum');
        Settings::set('telegram.staff_forum', $forum ? '1' : '0');
        Settings::set('telegram.can_topics', $topics ? '1' : '0');
        Settings::set('telegram.staff_title', (string) ($info['result']['title'] ?? ''));
        if ($forum && !$topics && $was !== false && \Relay\Core\Kv::once('warn_topics', 6 * 3600)) {
            Telegram::send($chat, "⚠️ <b>Relay</b>: включите боту право <b>«Управление темами»</b> (Настройки группы → Администраторы → бот). Пока его нет, тикеты приходят карточками в общий чат — отвечайте на них реплаем.");
        }
        $text = ($info['result']['title'] ?? 'группа') . ' · ' . ($forum ? ($topics ? 'темы на каждый тикет' : 'форум, но нет права «Управление темами» → карточки') : 'обычная группа → карточки');
        return ['ok' => $admin, 'forum' => $forum, 'topics' => $topics, 'admin' => $admin, 'text' => $admin ? $text : 'Бот не администратор группы — выдайте права'];
    }

    public static function announce(array $ticket, array $contact, string $text, bool $isNew, ?array $attachments = null): void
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
                $res = Telegram::call('createForumTopic', array_filter([
                    'chat_id'    => $chat,
                    'name'       => self::topicName($ticket, $contact),
                    'icon_color' => $ticket['category'] === 'complaint' ? 0xFF93B2 : ($ticket['category'] === 'bug' ? 0xFFD67E : 0x6FB9F0),
                    'icon_custom_emoji_id' => self::topicIcon($ticket['category']),
                ]));
                $topic = $res['result']['message_thread_id'] ?? null;
                if ($topic === null && preg_match('~rights|not enough|CHAT_ADMIN_REQUIRED|not a forum~i', (string) ($res['description'] ?? ''))) {
                    Settings::set('telegram.can_topics', '0'); // stop trying; the health check tells the owner what to fix
                }
            }
            $card = sprintf(
                "%s <b>#%s</b> · %s\n%s · %s%s\n\n%s",
                $channelIcon,
                $ticket['public_id'],
                Texts::get('category.' . $ticket['category']),
                $who,
                $contact['channel'],
                !empty($ticket['flow_path']) ? "\n🧭 " . Telegram::escape($ticket['flow_path']) : '',
                Telegram::escape($text)
            );
            $extra = ['reply_markup' => self::cardMarkup($ticket)];
            if ($topic) {
                $extra['message_thread_id'] = $topic;
            }
            $mid = Telegram::send($chat, $card, $extra);
            if ($mid === null && $topic) { // topic got deleted between calls: fall back to the main chat
                unset($extra['message_thread_id']);
                $topic = null;
                $mid = Telegram::send($chat, $card, $extra);
            }
            DB::q('UPDATE tickets SET staff_topic_id = ?, staff_card_id = ? WHERE id = ?', [$topic, $mid, $ticket['id']]);
            if ($mid) {
                self::link($chat, $mid, (int) $ticket['id']);
                if ($topic) {
                    Telegram::call('pinChatMessage', ['chat_id' => $chat, 'message_id' => $mid, 'disable_notification' => true], 5);
                }
            }
            self::relayMedia($chat, Tickets::find((int) $ticket['id']), $attachments);
            return;
        }

        $ticket = Tickets::find((int) $ticket['id']);
        $extra = [];
        if ($ticket['staff_topic_id']) {
            $extra['message_thread_id'] = (int) $ticket['staff_topic_id'];
            if ($ticket['status'] === 'open') {
                Telegram::call('reopenForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id']]);
                self::sync($ticket);
            }
        } elseif ($ticket['staff_card_id']) {
            $extra['reply_parameters'] = ['message_id' => (int) $ticket['staff_card_id'], 'allow_sending_without_reply' => true];
        }
        $mid = Telegram::send($chat, "{$channelIcon} <b>#{$ticket['public_id']}</b> · {$name}\n" . Telegram::escape($text), $extra);
        if ($mid) {
            self::link($chat, $mid, (int) $ticket['id']);
        }
        self::relayMedia($chat, $ticket, $attachments);
    }

    /** Customer files go to the ticket topic as real files (photos stay photos), not as "[attachment]". */
    private static function relayMedia(int $chat, array $ticket, ?array $attachments): void
    {
        foreach (array_slice($attachments ?? [], 0, 10) as $a) {
            $extra = ['disable_notification' => true];
            if ($ticket['staff_topic_id']) {
                $extra['message_thread_id'] = (int) $ticket['staff_topic_id'];
            } elseif ($ticket['staff_card_id']) {
                $extra['reply_parameters'] = ['message_id' => (int) $ticket['staff_card_id'], 'allow_sending_without_reply' => true];
            }
            $mid = null;
            if (isset($a['from_chat'], $a['message_id'])) {
                $res = Telegram::call('copyMessage', ['chat_id' => $chat, 'from_chat_id' => $a['from_chat'], 'message_id' => $a['message_id']] + $extra);
                $mid = ($res['ok'] ?? false) ? (int) $res['result']['message_id'] : null;
            } elseif (!empty($a['url']) && in_array($a['type'], ['photo', 'document', 'sticker_img', 'voice'], true)) {
                $type = $a['type'] === 'sticker_img' ? 'photo' : ($a['type'] === 'voice' ? 'document' : $a['type']);
                $mid = Telegram::sendMedia($chat, ['type' => $type, 'url' => $a['url']], !empty($a['text']) ? '🎙 ' . Telegram::escape($a['text']) : '', $extra);
            }
            if ($mid === null && !empty($a['url'])) {
                $mid = Telegram::send($chat, '📎 <a href="' . Telegram::escape($a['url']) . '">' . Telegram::escape($a['name'] ?? $a['type']) . '</a>', $extra);
            }
            if ($mid) {
                self::link($chat, $mid, (int) $ticket['id']);
            }
        }
    }

    /** Copies panel activity into the staff chat so the team sees everything in one place. */
    public static function mirror(array $ticket, string $html, bool $loud = false): void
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
        $mid = Telegram::send($chat, $html, $extra + ['disable_notification' => !$loud]);
        if ($mid) {
            self::link($chat, $mid, (int) $ticket['id']);
        }
    }

    /** Card buttons: free ticket → «Взять»; taken → who leads it, seniors can take it over. */
    public static function cardMarkup(array $ticket): array
    {
        $id = (int) $ticket['id'];
        $owner = !empty($ticket['assignee_id']) ? Agents::find((int) $ticket['assignee_id']) : null;
        $closed = ($ticket['status'] ?? '') === 'closed';
        $first = $closed
            ? ['text' => '✅ Закрыт', 'callback_data' => "info:{$id}"]
            : ($owner
                ? ['text' => '🔒 ' . mb_substr(Agents::publicName($owner), 0, 28), 'callback_data' => "take:{$id}"]
                : ['text' => '🙋 Взять', 'callback_data' => "take:{$id}", 'style' => 'success']);
        $row = [$first, ['text' => '✨ Черновик', 'callback_data' => "draft:{$id}"]];
        if (!$closed) {
            $row[] = ['text' => '✅ Закрыть', 'callback_data' => "close:{$id}"];
        }
        return ['inline_keyboard' => [$row, [['text' => '↗ Открыть в панели', 'url' => Config::url('panel/tickets/' . $id)]]]];
    }

    /** 🟢 new · 🟡 in work (with the assignee) · ✅ closed — visible right in the topic list. */
    public static function topicName(array $ticket, ?array $contact = null): string
    {
        $contact ??= Contacts::find((int) $ticket['contact_id']);
        $owner = !empty($ticket['assignee_id']) ? Agents::find((int) $ticket['assignee_id']) : null;
        $mark = ($ticket['status'] ?? 'open') === 'closed' ? '✅' : ($owner ? '🟡' : '🟢');
        $name = $mark . ' #' . $ticket['public_id'] . ' · ' . ($contact['name'] ?? '');
        if ($owner && ($ticket['status'] ?? '') !== 'closed') {
            $name .= ' → ' . $owner['name'];
        }
        return mb_substr($name, 0, 120);
    }

    /** Custom emoji topic icons by category (from getForumTopicIconStickers, cached for a day). */
    public static function topicIcon(string $category): ?string
    {
        $want = ['payment' => ['💰', '💸', '💳'], 'account' => ['🔐', '🔑', '👤'], 'bug' => ['🔥', '⚡️', '💥'], 'complaint' => ['❗️', '‼️', '🔥'], 'idea' => ['💡', '✨'], 'ai' => ['🤖', '💬'], 'question' => ['💬', '❓', '📝']][$category] ?? ['💬'];
        [$exp, $map] = array_pad(explode('|', (string) \Relay\Core\Kv::get('tg.topic_icons', ''), 2), 2, null);
        if ((int) $exp < time()) {
            $res = Telegram::call('getForumTopicIconStickers', [], 5);
            $list = [];
            foreach ($res['result'] ?? [] as $st) {
                if (!empty($st['emoji']) && !empty($st['custom_emoji_id'])) {
                    $list[$st['emoji']] ??= $st['custom_emoji_id'];
                }
            }
            $map = json_encode($list, JSON_UNESCAPED_UNICODE);
            \Relay\Core\Kv::set('tg.topic_icons', (time() + ($list ? 86400 : 600)) . '|' . $map);
        }
        $list = json_decode((string) $map, true) ?: [];
        foreach ($want as $e) {
            if (isset($list[$e])) {
                return (string) $list[$e];
            }
        }
        return null;
    }

    /** Keeps the topic title and the card buttons in line with the ticket state. */
    public static function sync(array $ticket): void
    {
        $chat = self::chatId();
        if ($chat === null) {
            return;
        }
        if ($ticket['staff_topic_id']) {
            Telegram::call('editForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id'], 'name' => self::topicName($ticket)], 5);
        }
        if ($ticket['staff_card_id']) {
            Telegram::call('editMessageReplyMarkup', ['chat_id' => $chat, 'message_id' => (int) $ticket['staff_card_id'], 'reply_markup' => self::cardMarkup($ticket)], 5);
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
        self::sync($ticket);
        if ($ticket['staff_topic_id']) {
            Telegram::call('closeForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id']]);
        }
    }

    public static function link(int $chat, int $messageId, int $ticketId): void
    {
        DB::q('INSERT IGNORE INTO staff_links (chat_id, message_id, ticket_id) VALUES (?, ?, ?)', [$chat, $messageId, $ticketId]);
        $thread = $chat < 0 ? DB::val('SELECT staff_topic_id FROM tickets WHERE id = ?', [$ticketId]) : null;
        Cleanup::track($chat, $messageId, $ticketId, Cleanup::TICKET, $thread ? (int) $thread : null);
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

<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Audit;
use Relay\Core\DB;
use Relay\Core\Jobs;
use Relay\Core\Settings;

/**
 * Keeps the staff chats tidy in Telegram and VK.
 *
 * Every message the desk sends or reads in a staff chat is recorded in chat_trail (chat id + message id,
 * ticket, kind). Neither API can list a chat's history for a bot reliably, so this trail is what makes
 * precise cleanup possible:
 *  - service replies (/help, /stats, lock warnings…) disappear by themselves after desk.ephemeral seconds;
 *  - /clean — local: this topic / this ticket / the last N messages;
 *  - /cleanall — global: closed-ticket topics and all service noise, in the background.
 * Telegram deletes in batches of 100 (deleteMessages, 48 h window; whole forum topics at any age),
 * VK in batches of 100 (messages.delete delete_for_all, 24 h window for the community's messages).
 */
final class Cleanup
{
    public const NOISE = 0;
    public const TICKET = 1;

    public static function isVk(int $chat): bool
    {
        return $chat > 2000000000;
    }

    public static function track(int $chat, int $messageId, ?int $ticketId = null, int $kind = self::NOISE, ?int $thread = null): void
    {
        if ($messageId <= 0) {
            return;
        }
        DB::q(
            'INSERT INTO chat_trail (chat_id, message_id, thread_id, ticket_id, kind) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ticket_id = COALESCE(VALUES(ticket_id), ticket_id), kind = GREATEST(kind, VALUES(kind))',
            [$chat, $messageId, $thread, $ticketId, $kind]
        );
    }

    /** Service messages vanish after a while (setting desk.ephemeral, seconds; 0 = keep). */
    public static function ephemeral(int $chat, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        $ttl = (int) Settings::get('desk.ephemeral', '90');
        if ($ids && $ttl > 0) {
            Jobs::push('chat_delete', ['chat' => $chat, 'ids' => $ids], max(5, $ttl));
        }
    }

    /** Deletes messages in a staff chat; returns how many the API accepted. */
    public static function delete(int $chat, array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $done = 0;
        foreach (array_chunk($ids, 100) as $chunk) {
            if (self::isVk($chat)) {
                $res = Vk::call('messages.delete', ['peer_id' => $chat, 'cmids' => implode(',', $chunk), 'delete_for_all' => 1]);
                if (isset($res['response'])) {
                    $done += is_array($res['response']) ? count(array_filter($res['response'], static fn($v) => (int) ($v['response'] ?? $v) === 1)) ?: count($chunk) : count($chunk);
                } else { // some are too old or not ours — try one by one so the rest still go
                    foreach ($chunk as $id) {
                        $r = Vk::call('messages.delete', ['peer_id' => $chat, 'cmids' => $id, 'delete_for_all' => 1], null, 5);
                        isset($r['response']) && $done++;
                    }
                }
            } else {
                $res = Telegram::call('deleteMessages', ['chat_id' => $chat, 'message_ids' => $chunk]);
                if ($res['ok'] ?? false) {
                    $done += count($chunk);
                } else {
                    foreach ($chunk as $id) {
                        $r = Telegram::call('deleteMessage', ['chat_id' => $chat, 'message_id' => $id], 5);
                        ($r['ok'] ?? false) && $done++;
                    }
                }
            }
            $in = implode(',', array_fill(0, count($chunk), '?'));
            DB::q("DELETE FROM chat_trail WHERE chat_id = ? AND message_id IN ($in)", [$chat, ...$chunk]);
            DB::q("DELETE FROM staff_links WHERE chat_id = ? AND message_id IN ($in)", [$chat, ...$chunk]);
        }
        return $done;
    }

    /** Service noise in one place: a topic (thread) or the main chat. */
    public static function noise(int $chat, ?int $thread): int
    {
        $ids = array_column(DB::all(
            'SELECT message_id FROM chat_trail WHERE chat_id = ? AND kind = 0 AND ' . ($thread ? 'thread_id = ?' : 'thread_id IS NULL') . ' ORDER BY message_id',
            $thread ? [$chat, $thread] : [$chat]
        ), 'message_id');
        return self::delete($chat, $ids);
    }

    /** All tracked messages of a ticket except its card; or the whole forum topic when the ticket is closed. */
    public static function ticket(int $chat, array $ticket, bool $wholeTopic = false): int
    {
        if (!self::isVk($chat) && $wholeTopic && !empty($ticket['staff_topic_id'])) {
            $r = Telegram::call('deleteForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $ticket['staff_topic_id']]);
            if ($r['ok'] ?? false) {
                $n = (int) DB::val('SELECT COUNT(*) FROM chat_trail WHERE chat_id = ? AND (ticket_id = ? OR thread_id = ?)', [$chat, $ticket['id'], $ticket['staff_topic_id']]);
                DB::q('DELETE FROM chat_trail WHERE chat_id = ? AND (ticket_id = ? OR thread_id = ?)', [$chat, $ticket['id'], $ticket['staff_topic_id']]);
                DB::q('DELETE FROM staff_links WHERE chat_id = ? AND ticket_id = ?', [$chat, $ticket['id']]);
                DB::q('UPDATE tickets SET staff_topic_id = NULL, staff_card_id = NULL WHERE id = ?', [$ticket['id']]);
                return max(1, $n);
            }
        }
        $keep = self::isVk($chat) ? (int) ($ticket['vk_staff_cmid'] ?? 0) : (int) ($ticket['staff_card_id'] ?? 0);
        $ids = array_column(DB::all('SELECT message_id FROM chat_trail WHERE chat_id = ? AND ticket_id = ? AND message_id <> ?', [$chat, $ticket['id'], $keep]), 'message_id');
        return self::delete($chat, $ids);
    }

    /** The last N tracked messages in a topic / the main chat (any kind, cards included). */
    public static function last(int $chat, ?int $thread, int $n): int
    {
        $ids = array_column(DB::all(
            'SELECT message_id FROM chat_trail WHERE chat_id = ? AND ' . ($thread ? 'thread_id = ?' : 'thread_id IS NULL') . ' ORDER BY message_id DESC LIMIT ' . max(1, min(300, $n)),
            $thread ? [$chat, $thread] : [$chat]
        ), 'message_id');
        return self::delete($chat, $ids);
    }

    /** Telegram, ordinary group: everything from a replied message up to now (ids are sequential there). */
    public static function range(int $chat, int $from, int $to): int
    {
        if ($to - $from > 500 || $to <= $from) {
            return 0;
        }
        return self::delete($chat, range($from, $to));
    }

    /**
     * Global cleanup of one staff chat: closed tickets older than $hours (whole topics in TG forums,
     * tracked messages elsewhere) plus every service message. Returns counters for the report.
     */
    public static function global(int $chat, int $hours = 0, ?int $agentId = null): array
    {
        $out = ['tickets' => 0, 'messages' => 0, 'noise' => 0];
        $closed = DB::all(
            "SELECT * FROM tickets WHERE status = 'closed' AND closed_at <= NOW() - INTERVAL ? HOUR
               AND (staff_topic_id IS NOT NULL OR id IN (SELECT ticket_id FROM chat_trail WHERE chat_id = ? AND ticket_id IS NOT NULL))
             ORDER BY id LIMIT 400",
            [$hours, $chat]
        );
        $forum = !self::isVk($chat) && StaffDesk::isForum();
        foreach ($closed as $t) {
            $n = self::ticket($chat, $t, $forum);
            if ($n > 0 && !self::isVk($chat) && !$forum && !empty($t['staff_card_id'])) {
                $n += self::delete($chat, [(int) $t['staff_card_id']]);
            } elseif ($n > 0 && self::isVk($chat) && !empty($t['vk_staff_cmid'])) {
                $n += self::delete($chat, [(int) $t['vk_staff_cmid']]);
            }
            $out['tickets'] += $n > 0 ? 1 : 0;
            $out['messages'] += $n;
        }
        $ids = array_column(DB::all('SELECT message_id FROM chat_trail WHERE chat_id = ? AND kind = 0', [$chat]), 'message_id');
        $out['noise'] = self::delete($chat, $ids);
        // Telegram/VK refuse old messages anyway; forget them so the trail stays small.
        DB::q('DELETE FROM chat_trail WHERE chat_id = ? AND kind = 0 AND created_at < NOW() - INTERVAL 3 DAY', [$chat]);
        Audit::log($agentId, 'chat_cleanup', ($chat > 0 ? 'vk ' : 'tg ') . json_encode($out));
        return $out;
    }

    public static function report(array $r): string
    {
        return sprintf('🧹 Готово: %d %s закрытых тикетов, %d сообщений, %d служебных.',
            $r['tickets'], plural($r['tickets'], 'тема/ветка', 'темы/ветки', 'тем/веток'), $r['messages'], $r['noise']);
    }

    /** "12h", "3d", "45m" → hours (0 for empty). */
    public static function hours(string $arg): int
    {
        if (preg_match('/^(\d+)\s*([mhdчдм]?)$/u', trim($arg), $m)) {
            $n = (int) $m[1];
            return match ($m[2]) { 'd', 'д' => $n * 24, 'm', 'м' => intdiv($n, 60), default => $n };
        }
        return 0;
    }
}

<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Bot\Texts;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Audit;
use Relay\Core\DB;

final class Tickets
{
    public const CATEGORIES = ['question', 'bug', 'complaint', 'ai', 'payment', 'account', 'idea'];

    public static function find(int $id): ?array
    {
        return DB::row('SELECT * FROM tickets WHERE id = ?', [$id]);
    }

    public static function findByPublicId(string $publicId): ?array
    {
        return DB::row('SELECT * FROM tickets WHERE public_id = ?', [strtoupper($publicId)]);
    }

    /** The latest ticket of the contact that is not closed. */
    public static function activeFor(int $contactId): ?array
    {
        return DB::row("SELECT * FROM tickets WHERE contact_id = ? AND status <> 'closed' ORDER BY id DESC LIMIT 1", [$contactId]);
    }

    public static function create(array $contact, string $category, string $firstMessage, string $via, ?array $attachments = null): array
    {
        $category = in_array($category, self::CATEGORIES, true) ? $category : 'question';
        $id = DB::tx(static function () use ($contact, $category, $firstMessage, $via, $attachments) {
            $id = DB::insert('tickets', [
                'public_id'  => self::newPublicId(),
                'contact_id' => $contact['id'],
                'category'   => $category,
                'priority'   => $category === 'complaint' ? 1 : 0,
                'subject'    => self::subjectFrom($firstMessage),
                'last_customer_at' => date('Y-m-d H:i:s'),
                'flow_path'  => ($contact['flow_path'] ?? null) ?: null,
            ]);
            self::insertMessage($id, 'contact', $firstMessage, $via, null, $attachments);
            return $id;
        });
        $ticket = self::find($id);
        if (!empty($contact['flow_path'])) {
            Contacts::update((int) $contact['id'], ['flow_path' => null]);
        }
        Desk::announce($ticket, $contact, $firstMessage, true, $attachments);
        if (\Relay\AI\Triage::enabled()) {
            \Relay\Core\Jobs::push('triage', ['ticket_id' => $id], 1);
        }
        return $ticket;
    }

    /** Oldest open ticket nobody has taken yet (urgent first). */
    public static function nextFree(?array $agent = null, string $desk = 'panel'): ?array
    {
        [$w, $p] = $agent ? Desk::scopeSql($agent, $desk) : ['1', []];
        return DB::row("SELECT t.* FROM tickets t JOIN contacts c ON c.id = t.contact_id WHERE t.status = 'open' AND t.assignee_id IS NULL AND $w ORDER BY t.priority DESC, COALESCE(t.last_customer_at, t.created_at) ASC LIMIT 1", $p);
    }

    /** A new customer message on an existing ticket. Reopens closed or pending tickets. */
    public static function addCustomerMessage(array $ticket, array $contact, string $text, string $via, ?array $attachments = null): array
    {
        self::insertMessage((int) $ticket['id'], 'contact', $text, $via, null, $attachments);
        DB::q("UPDATE tickets SET status = 'open', closed_at = NULL, last_customer_at = NOW() WHERE id = ?", [$ticket['id']]);
        $ticket['status'] = 'open';
        Desk::announce($ticket, $contact, $text, false, $attachments);
        return $ticket;
    }

    /**
     * Agent reply from the panel or the staff chat. Internal notes are stored but never delivered.
     * Returns the message id.
     */
    public static function reply(array $ticket, array $agent, string $text, string $via, bool $internal = false, ?array $media = null): int
    {
        $text = trim($text);
        $contact = Contacts::find((int) $ticket['contact_id']);
        $messageId = self::insertMessage((int) $ticket['id'], 'agent', $text, $via, (int) $agent['id'], $media, $internal);
        if ($internal) {
            Desk::mirror($ticket, '📝 <b>' . Telegram::escape(Agents::publicName($agent)) . '</b> (заметка): ' . Telegram::escape($text), false, $via);
            return $messageId;
        }

        $wasFree = empty($ticket['assignee_id']);
        DB::q(
            "UPDATE tickets SET status = 'pending', first_reply_at = COALESCE(first_reply_at, NOW()),
                    assignee_id = COALESCE(assignee_id, ?) WHERE id = ?",
            [$agent['id'], $ticket['id']]
        );
        if ($wasFree) {
            Desk::status(self::find((int) $ticket['id']));
        }
        $html = Texts::get('reply.prefix', ['agent' => Telegram::escape($agent['name']), 'no' => Agents::tag($agent)], $contact['lang'])
            . ($text !== '' ? "\n" . Telegram::escape($text) : '');
        $delivered = Delivery::toContact($contact, $html, [], $messageId, $media);
        if (!$delivered) {
            DB::q('UPDATE messages SET delivered = 0 WHERE id = ?', [$messageId]);
        }
        Desk::mirror($ticket, '↩️ <b>' . Telegram::escape(Agents::publicName($agent)) . '</b>: ' . Telegram::escape($text), false, $via);
        return $messageId;
    }

    /** Sends a reply template: renders variables, counts usage, closes the ticket when the template says so. */
    public static function replyWithMacro(array $ticket, array $agent, array $macro, string $via): int
    {
        $contact = Contacts::find((int) $ticket['contact_id']);
        $id = self::reply($ticket, $agent, Macros::render($macro['body'], $ticket, $contact, $agent), $via);
        Macros::used((int) $macro['id']);
        if (!empty($macro['close_after'])) {
            self::close(self::find((int) $ticket['id']), $agent);
        }
        return $id;
    }

    public static function close(array $ticket, ?array $agent, bool $notify = true): void
    {
        if ($ticket['status'] === 'closed') {
            return;
        }
        DB::q("UPDATE tickets SET status = 'closed', closed_at = NOW() WHERE id = ?", [$ticket['id']]);
        self::insertMessage((int) $ticket['id'], 'system', 'Тикет закрыт' . ($agent ? ' · ' . $agent['name'] : ''), 'system', $agent['id'] ?? null);
        $contact = Contacts::find((int) $ticket['contact_id']);
        if ($notify && $contact) {
            $btn = self::ratingButtons($ticket, $contact);
            if (isset($btn['telegram'])) {
                $btn['telegram'] += Telegram::effect('party', $contact['external_id']); // confetti on "solved"
            }
            Delivery::toContact($contact, Texts::get('ticket.closed', ['id' => $ticket['public_id']], $contact['lang']), $btn);
        }
        Desk::closed($ticket, $agent);
    }

    /** The customer ended the dialog themselves (/end or the button). */
    public static function endByCustomer(array $ticket, array $contact): void
    {
        if ($ticket['status'] === 'closed') {
            return;
        }
        self::insertMessage((int) $ticket['id'], 'system', '👤 Клиент сам завершил диалог', 'system');
        Desk::mirror($ticket, '👤 #' . $ticket['public_id'] . ' · клиент сам завершил диалог', false, 'all');
        self::close($ticket, null, false);
        Delivery::toContact($contact, Texts::get('dialog.ended', ['id' => $ticket['public_id']], $contact['lang']), self::ratingButtons($ticket, $contact));
    }

    /**
     * Staff hands the dialog to the AI assistant: the ticket closes quietly, the conversation so far becomes
     * the assistant's context, and the customer can call a human back at any time. Returns an error text or ''.
     */
    public static function handToAi(array $ticket, array $agent, string $from = 'panel'): string
    {
        if (!\Relay\AI\Assistant::enabled()) {
            return 'ИИ-помощник выключен: Настройки → ИИ.';
        }
        if ($ticket['status'] === 'closed') {
            return 'Тикет уже закрыт.';
        }
        $contact = Contacts::find((int) $ticket['contact_id']);
        if (!$contact) {
            return 'Клиент не найден.';
        }
        DB::q('DELETE FROM ai_turns WHERE contact_id = ?', [$contact['id']]);
        $rows = array_reverse(DB::all("SELECT author, body FROM messages WHERE ticket_id = ? AND is_internal = 0 AND author IN ('contact', 'agent', 'ai') ORDER BY id DESC LIMIT 10", [$ticket['id']]));
        foreach ($rows as $r) {
            DB::q('INSERT INTO ai_turns (contact_id, role, content) VALUES (?, ?, ?)', [$contact['id'], $r['author'] === 'contact' ? 'user' : 'assistant', mb_substr((string) $r['body'], 0, 2000)]);
        }
        $who = Agents::publicName($agent);
        self::insertMessage((int) $ticket['id'], 'system', '🤖 ' . $agent['name'] . ' передал(а) диалог ИИ-помощнику', 'system', (int) $agent['id']);
        Desk::mirror($ticket, '🤖 #' . $ticket['public_id'] . ' · ' . $who . ' передал(а) диалог ИИ-помощнику. Клиент может позвать человека — придёт новый тикет.', false, $from);
        self::close($ticket, $agent, false);
        Contacts::update((int) $contact['id'], ['mode' => 'ai', 'awaiting' => null]);
        Delivery::toContact($contact, Texts::get('ai.handover', ['agent' => htmlspecialchars($who)], $contact['lang']), \Relay\Bot\Keyboards::ai($contact));
        Audit::log((int) $agent['id'], 'ticket_to_ai', $ticket['public_id']);
        return '';
    }

    public static function assign(array $ticket, array $agent, ?array $by = null): void
    {
        DB::q('UPDATE tickets SET assignee_id = ? WHERE id = ?', [$agent['id'], $ticket['id']]);
        if ((int) ($ticket['assignee_id'] ?? 0) !== (int) $agent['id']) {
            $note = $by && (int) $by['id'] !== (int) $agent['id']
                ? '🔁 ' . $by['name'] . ' передал(а) тикет → ' . $agent['name']
                : '🙋 ' . $agent['name'] . ' взял(а) тикет';
            self::insertMessage((int) $ticket['id'], 'system', $note, 'system', (int) $agent['id']);
            Desk::status(self::find((int) $ticket['id']));
        }
    }

    /**
     * Ownership lock: who may answer / close this ticket.
     * Free ticket — anyone; taken — only the assignee, plus seniors (manager, admin, owner).
     * Returns null when allowed, otherwise the agent who leads the ticket.
     */
    public static function lockedBy(array $ticket, array $agent): ?array
    {
        $owner = (int) ($ticket['assignee_id'] ?? 0);
        if ($owner === 0 || $owner === (int) $agent['id'] || Agents::isSenior($agent)) {
            return null;
        }
        return Agents::find($owner) ?: null;
    }

    /** Text for a blocked attempt, the same in Telegram, VK and the panel. */
    public static function lockText(array $ticket, array $owner): string
    {
        return '🔒 #' . $ticket['public_id'] . ' ведёт ' . Agents::publicName($owner) . '. Можно оставить заметку (//текст) или попросить старшего передать тикет.';
    }

    public static function rate(array $ticket, int $score): bool
    {
        if ($score < 1 || $score > 5 || $ticket['status'] !== 'closed') {
            return false;
        }
        return DB::q('UPDATE tickets SET rating = ? WHERE id = ? AND rating IS NULL', [$score, $ticket['id']])->rowCount() > 0;
    }

    public static function messages(int $ticketId, int $afterId = 0): array
    {
        return DB::all(
            'SELECT m.*, a.name AS agent_name, a.number AS agent_number, a.avatar_seed AS agent_seed FROM messages m LEFT JOIN agents a ON a.id = m.agent_id
             WHERE m.ticket_id = ? AND m.id > ? ORDER BY m.id',
            [$ticketId, $afterId]
        );
    }

    public static function insertMessage(int $ticketId, string $author, string $body, string $via, ?int $agentId = null, ?array $attachments = null, bool $internal = false): int
    {
        $id = DB::insert('messages', [
            'ticket_id'   => $ticketId,
            'author'      => $author,
            'agent_id'    => $agentId,
            'body'        => mb_substr($body, 0, 8000),
            'via'         => $via,
            'attachments' => $attachments ? json_encode($attachments, JSON_UNESCAPED_UNICODE) : null,
            'is_internal' => $internal ? 1 : 0,
        ]);
        DB::q('UPDATE tickets SET last_message_at = NOW() WHERE id = ?', [$ticketId]);
        return $id;
    }

    public static function ratingButtons(array $ticket, array $contact): array
    {
        $stars = ['1' => '😞', '2' => '😕', '3' => '😐', '4' => '🙂', '5' => '🤩'];
        return match ($contact['channel']) {
            'telegram' => ['telegram' => Telegram::inlineKeyboard([array_map(
                static fn($n, $e) => ['text' => $e, 'callback_data' => "rate:{$ticket['id']}:{$n}"],
                array_keys($stars), $stars
            )])],
            'vk' => ['vk' => [
                'inline'  => true,
                'buttons' => [array_map(static fn($n, $e) => [
                    'action' => ['type' => 'text', 'label' => $e, 'payload' => json_encode(['rate' => (int) $ticket['id'], 'score' => (int) $n])],
                    'color'  => 'secondary',
                ], array_keys($stars), $stars)],
            ]],
            default => [],
        };
    }

    private static function newPublicId(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I to avoid confusion
        do {
            $id = '';
            for ($i = 0; $i < 6; $i++) {
                $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::val('SELECT 1 FROM tickets WHERE public_id = ?', [$id]));
        return $id;
    }

    private static function subjectFrom(string $text): string
    {
        $line = trim(strtok(trim($text), "\n") ?: '');
        return mb_strlen($line) > 80 ? mb_substr($line, 0, 79) . '…' : $line;
    }
}

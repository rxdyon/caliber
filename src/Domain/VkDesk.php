<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Bot\Texts;
use Relay\Channels\Vk;
use Relay\Core\Audit;
use Relay\Core\Auth;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\Jobs;
use Relay\Core\Settings;

/**
 * Support desk inside a VK conversation (the community bot is an admin there).
 * Every ticket gets a card with callback buttons; staff answer by replying to the card
 * (or to any ticket message), or by writing "#ID текст". "//" = internal note, "!шаблон" = template.
 */
final class VkDesk
{
    public static function peer(): ?int
    {
        $p = (int) Settings::get('vk.staff_peer', '0');
        return $p > 2000000000 && Vk::enabled() ? $p : null;
    }

    /** Sends into the staff conversation; returns conversation_message_id. */
    public static function send(string $html, ?array $keyboard = null, ?int $replyTo = null, ?string $attachment = null): ?int
    {
        $peer = self::peer();
        if ($peer === null) {
            return null;
        }
        $params = [
            'peer_ids'         => $peer,
            'random_id'        => random_int(1, PHP_INT_MAX),
            'message'          => mb_substr(Vk::plain($html), 0, 4096),
            'dont_parse_links' => 1,
            'disable_mentions' => 1,
        ];
        if ($keyboard !== null) {
            $params['keyboard'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
        }
        if ($attachment) {
            $params['attachment'] = $attachment;
        }
        if ($replyTo) {
            $params['forward'] = json_encode(['peer_id' => $peer, 'conversation_message_ids' => [$replyTo], 'is_reply' => 1]);
        }
        $res = Vk::call('messages.send', $params);
        if (!isset($res['response']) && $replyTo) { // the card may be gone — send without the reply
            unset($params['forward']);
            $res = Vk::call('messages.send', $params);
        }
        $cmid = $res['response'][0]['conversation_message_id'] ?? null;
        return $cmid ? (int) $cmid : null;
    }

    public static function link(int $cmid, int $ticketId): void
    {
        $peer = self::peer();
        if ($peer !== null) {
            StaffDesk::link($peer, $cmid, $ticketId);
        }
    }

    private static function cardText(array $ticket, array $contact, string $text): string
    {
        $icon = ['telegram' => '✈️', 'vk' => '🟦', 'web' => '🌐'][$contact['channel']] ?? '•';
        $url = Contacts::profileUrl($contact);
        return sprintf(
            "%s #%s · %s\n%s%s · %s%s\n\n%s",
            $icon,
            $ticket['public_id'],
            Texts::get('category.' . $ticket['category']),
            self::stateLine($ticket),
            Contacts::displayName($contact),
            $contact['channel'] . ($url ? ' ' . $url : ''),
            !empty($ticket['flow_path']) ? "\n🧭 " . $ticket['flow_path'] : '',
            mb_substr($text, 0, 3000)
        );
    }

    private static function stateLine(array $ticket): string
    {
        if (($ticket['status'] ?? '') === 'closed') {
            return "✅ закрыт\n";
        }
        $owner = !empty($ticket['assignee_id']) ? Agents::find((int) $ticket['assignee_id']) : null;
        return $owner ? '🔒 ведёт ' . Agents::publicName($owner) . "\n" : "🟢 свободен — ответьте на карточку или нажмите «Взять»\n";
    }

    public static function keyboard(array $ticket): array
    {
        $id = (int) $ticket['id'];
        $cb = static fn(string $label, string $cmd, string $color) => ['action' => ['type' => 'callback', 'label' => $label, 'payload' => json_encode(['d' => $cmd . ':' . $id])], 'color' => $color];
        $closed = ($ticket['status'] ?? '') === 'closed';
        $row = [];
        if (!$closed) {
            $row[] = !empty($ticket['assignee_id']) ? $cb('🔒 Перехватить', 'take', 'secondary') : $cb('🙋 Взять', 'take', 'positive');
        }
        $row[] = $cb('✨ Черновик', 'draft', 'secondary');
        if (!$closed) {
            $row[] = $cb('✅ Закрыть', 'close', 'negative');
        }
        return ['inline' => true, 'buttons' => [$row, [['action' => ['type' => 'open_link', 'label' => '↗ Открыть в панели', 'link' => Config::url('panel/tickets/' . $id)]]]]];
    }

    public static function announce(array $ticket, array $contact, string $text, bool $isNew, ?array $attachments = null): void
    {
        if (self::peer() === null) {
            return;
        }
        $ticket = Tickets::find((int) $ticket['id']) ?? $ticket;
        if ($isNew || empty($ticket['vk_staff_cmid'])) {
            $cmid = self::send(self::cardText($ticket, $contact, $text), self::keyboard($ticket), null, self::vkAttachments($attachments));
            if ($cmid) {
                DB::q('UPDATE tickets SET vk_staff_cmid = ? WHERE id = ?', [$cmid, $ticket['id']]);
                self::link($cmid, (int) $ticket['id']);
            }
            self::links((int) $ticket['id'], $attachments, $cmid);
            return;
        }
        $icon = ['telegram' => '✈️', 'vk' => '🟦', 'web' => '🌐'][$contact['channel']] ?? '•';
        $cmid = self::send("{$icon} #{$ticket['public_id']} · " . Contacts::displayName($contact) . "\n" . $text, null, (int) $ticket['vk_staff_cmid'], self::vkAttachments($attachments));
        if ($cmid) {
            self::link($cmid, (int) $ticket['id']);
        }
        self::links((int) $ticket['id'], $attachments, $cmid);
    }

    /** VK-native files are re-attached as they are; files from other channels go as links. */
    private static function vkAttachments(?array $attachments): ?string
    {
        $refs = array_values(array_filter(array_map(static fn($a) => $a['vk'] ?? null, $attachments ?? [])));
        return $refs ? implode(',', array_slice($refs, 0, 10)) : null;
    }

    private static function links(int $ticketId, ?array $attachments, ?int $replyTo): void
    {
        $lines = [];
        foreach ($attachments ?? [] as $a) {
            if (empty($a['vk']) && !empty($a['url'])) {
                $lines[] = '📎 ' . ($a['name'] ?? $a['type']) . ': ' . $a['url'];
            } elseif (empty($a['vk']) && !empty($a['file_id'])) {
                $lines[] = '📎 ' . ($a['name'] ?? $a['type']) . ' — файл из Telegram, откройте в панели';
            }
        }
        if ($lines && ($cmid = self::send(implode("\n", $lines), null, $replyTo))) {
            self::link($cmid, $ticketId);
        }
    }

    public static function mirror(array $ticket, string $html, bool $loud = false): void
    {
        $ticket = Tickets::find((int) $ticket['id']) ?? $ticket;
        if (self::peer() === null) {
            return;
        }
        $cmid = self::send($html, null, $ticket['vk_staff_cmid'] ? (int) $ticket['vk_staff_cmid'] : null);
        if ($cmid) {
            self::link($cmid, (int) $ticket['id']);
        }
    }

    public static function closed(array $ticket, ?array $agent): void
    {
        self::mirror($ticket, '✅ #' . $ticket['public_id'] . ' закрыт' . ($agent ? ' · ' . Agents::publicName($agent) : ''));
        self::sync(Tickets::find((int) $ticket['id']) ?? $ticket);
    }

    /** Re-renders the ticket card (state line + buttons). */
    public static function sync(array $ticket): void
    {
        $peer = self::peer();
        if ($peer === null || empty($ticket['vk_staff_cmid'])) {
            return;
        }
        $contact = Contacts::find((int) $ticket['contact_id']);
        $first = (string) DB::val("SELECT body FROM messages WHERE ticket_id = ? AND author = 'contact' ORDER BY id LIMIT 1", [$ticket['id']]);
        Vk::call('messages.edit', [
            'peer_id' => $peer, 'conversation_message_id' => (int) $ticket['vk_staff_cmid'],
            'message' => mb_substr(Vk::plain(self::cardText($ticket, $contact, $first)), 0, 4096),
            'keyboard' => json_encode(self::keyboard($ticket), JSON_UNESCAPED_UNICODE),
            'dont_parse_links' => 1, 'keep_forward_messages' => 1, 'keep_snippets' => 1,
        ]);
    }

    // ── incoming from the staff conversation ──────────────────────────────

    public static function ticketFor(array $msg): ?array
    {
        $peer = (int) $msg['peer_id'];
        $reply = (int) ($msg['reply_message']['conversation_message_id'] ?? 0);
        if (!$reply && !empty($msg['fwd_messages'][0]['conversation_message_id'])) {
            $reply = (int) $msg['fwd_messages'][0]['conversation_message_id'];
        }
        if ($reply) {
            $id = DB::val('SELECT ticket_id FROM staff_links WHERE chat_id = ? AND message_id = ?', [$peer, $reply]);
            if ($id) {
                return Tickets::find((int) $id);
            }
        }
        return null;
    }

    public static function say(string $text, ?int $replyTo = null): void
    {
        self::send($text, null, $replyTo);
    }

    /** message_new from a conversation (peer_id > 2e9). */
    public static function message(array $msg): void
    {
        $peer = (int) $msg['peer_id'];
        $from = (int) ($msg['from_id'] ?? 0);
        $text = trim((string) ($msg['text'] ?? ''));
        $text = trim((string) preg_replace('~^\[club\d+\|[^\]]*\]\s*[,:]?\s*~u', '', $text)); // "@club123, ..." mention
        $cmid = (int) ($msg['conversation_message_id'] ?? 0);
        $agent = Agents::byVk($from);

        if (preg_match('~^/bind\b~i', $text)) {
            self::bind($peer, $from, $agent, $cmid);
            return;
        }
        if ($peer !== self::peer() || $from <= 0) {
            return;
        }
        if (!$agent) {
            if (preg_match('~^[/!#]~', $text) || self::ticketFor($msg)) {
                self::reply($peer, $cmid, 'Вы не привязаны к сотруднику. Панель → Профиль → «Привязать VK».');
            }
            return;
        }
        if (preg_match('~^/(help|stats|tickets)\b~i', $text, $mm)) {
            self::command($peer, $cmid, strtolower($mm[1]), $agent);
            return;
        }
        $ticket = self::ticketFor($msg);
        if (!$ticket && preg_match('~^#([A-Z0-9]{4,10})\s+(.+)$~su', $text, $mm)) {
            $ticket = Tickets::findByPublicId($mm[1]);
            $text = trim($mm[2]);
        }
        $media = self::media($msg);
        if (!$ticket || ($text === '' && !$media)) {
            return;
        }
        $internal = str_starts_with($text, '//');
        if (!$internal && $text !== '!' && ($owner = Tickets::lockedBy($ticket, $agent))) {
            self::reply($peer, $cmid, Tickets::lockText($ticket, $owner));
            return;
        }
        if (preg_match('~^!([\wа-яё\-]*)$~u', $text, $mm)) {
            $macro = $mm[1] !== '' ? Macros::byShortcut($mm[1]) : null;
            if (!$macro) {
                $list = array_map(static fn($x) => '!' . $x['shortcut'] . ' — ' . $x['title'], array_filter(array_merge(...array_values(Macros::grouped() ?: [[]])), static fn($x) => !empty($x['shortcut'])));
                self::reply($peer, $cmid, $list ? "Шаблоны:\n" . implode("\n", array_slice($list, 0, 40)) : 'Шаблонов пока нет: Панель → Шаблоны.');
                return;
            }
            Tickets::replyWithMacro($ticket, $agent, $macro, 'staff_vk');
            self::ok($peer, $cmid);
            return;
        }
        $body = $internal ? ltrim(substr($text, 2)) : $text;
        Tickets::reply($ticket, $agent, $body, 'staff_vk', $internal, $internal ? null : $media);
        if (!$internal) {
            self::ok($peer, $cmid);
        }
    }

    /** message_event from a callback button in the staff conversation. Returns the snackbar text. */
    public static function button(array $obj, string $cmd): string
    {
        if (!preg_match('/^(take|close|draft):(\d+)$/', $cmd, $mm)) {
            return '';
        }
        $agent = Agents::byVk((int) ($obj['user_id'] ?? 0));
        $ticket = Tickets::find((int) $mm[2]);
        if (!$agent || !$ticket) {
            return 'Только для сотрудников (Панель → Профиль → «Привязать VK»)';
        }
        switch ($mm[1]) {
            case 'take':
                return \Relay\Bot\TelegramBot::take($ticket, $agent, 'staff_vk');
            case 'close':
                if ($owner = Tickets::lockedBy($ticket, $agent)) {
                    return Tickets::lockText($ticket, $owner);
                }
                Tickets::close($ticket, $agent);
                return 'Закрыт';
            case 'draft':
                Jobs::push('draft', ['ticket_id' => (int) $ticket['id'], 'desk' => 'vk']);
                return 'Пишу черновик…';
        }
        return '';
    }

    private static function bind(int $peer, int $from, ?array $agent, int $cmid): void
    {
        $allowed = $agent && Auth::can('admin', $agent);
        if (!$allowed && $from > 0) { // community admins may bind before linking their account
            $gid = (int) Settings::get('vk.group_id', '0');
            $res = $gid ? Vk::call('groups.getMembers', ['group_id' => $gid, 'filter' => 'managers']) : null;
            foreach ($res['response']['items'] ?? [] as $it) {
                if ((int) ($it['id'] ?? 0) === $from && in_array($it['role'] ?? '', ['administrator', 'creator'], true)) {
                    $allowed = true;
                }
            }
        }
        if (!$allowed) {
            self::reply($peer, $cmid, 'Привязать беседу может администратор сообщества или сотрудник с ролью «Админ».');
            return;
        }
        Settings::set('vk.staff_peer', (string) $peer);
        Audit::log($agent['id'] ?? null, 'vk_staff_bound', (string) $peer);
        $test = Vk::call('messages.getConversationMembers', ['peer_id' => $peer]);
        $admin = isset($test['response']);
        self::reply($peer, $cmid, "✅ Эта беседа — пульт поддержки VK.\nСюда приходят обращения из VK (и с сайта). Отвечайте ответом на карточку тикета или «#ID текст».\n// в начале — заметка для своих, ! — шаблоны, /help — команды."
            . ($admin ? '' : "\n⚠️ Сделайте бота администратором беседы, иначе он не видит ответы."));
    }

    private static function command(int $peer, int $cmid, string $cmd, array $agent): void
    {
        if ($cmd === 'help') {
            self::reply($peer, $cmid, "Пульт поддержки VK\n• ответ на карточку или сообщение тикета → уходит клиенту\n• #ID текст — ответ по номеру\n• //текст — заметка, клиент не видит\n• !шаблон — отправить шаблон, ! — список\n• кнопки: Взять / Черновик / Закрыть\nВзятый тикет ведёт только его сотрудник; старшие могут перехватить.\n/stats — сводка, /tickets — открытые");
            return;
        }
        if ($cmd === 'stats') {
            $s = Stats::overview(7);
            self::reply($peer, $cmid, sprintf("Сводка за 7 дней\nОткрыто: %d · ждут клиента: %d · без исполнителя: %d\nСегодня новых: %d · закрыто: %d · оценка: %s", $s['open'], $s['pending'], $s['unassigned'], $s['today'], $s['closed_period'], $s['rating'] ?? '—'));
            return;
        }
        $rows = DB::all("SELECT t.public_id, t.subject, a.name AS who FROM tickets t LEFT JOIN agents a ON a.id = t.assignee_id WHERE t.status = 'open' ORDER BY t.id DESC LIMIT 15");
        self::reply($peer, $cmid, $rows ? "Открытые:\n" . implode("\n", array_map(static fn($r) => '#' . $r['public_id'] . ' · ' . mb_substr($r['subject'], 0, 50) . ($r['who'] ? ' → ' . $r['who'] : ' · свободен'), $rows)) : 'Открытых тикетов нет');
    }

    private static function reply(int $peer, int $cmid, string $text): void
    {
        self::send($text, null, $cmid ?: null);
    }

    private static function ok(int $peer, int $cmid): void
    {
        if ($cmid) { // reaction 👍 (id 1); quietly ignored where reactions are unavailable
            Vk::call('messages.sendReaction', ['peer_id' => $peer, 'cmid' => $cmid, 'reaction_id' => 1]);
        }
    }

    private static function media(array $msg): ?array
    {
        return Vk::attachments($msg);
    }
}

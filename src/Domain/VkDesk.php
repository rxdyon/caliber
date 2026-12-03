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
    /** Where send() goes: the staff conversation, or an agent's personal dialog while handling it. */
    private static ?int $to = null;

    public static function send(string $html, ?array $keyboard = null, ?int $replyTo = null, ?string $attachment = null): ?int
    {
        $peer = self::$to ?? self::peer();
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
        $cmid && Cleanup::track($peer, (int) $cmid);
        return $cmid ? (int) $cmid : null;
    }

    // ── focus mode: VK has no topics and replies are clumsy, so an agent can "enter" a ticket ──

    private const FOCUS_TTL = 1800;

    public static function focus(array $agent): ?array
    {
        $v = (string) \Relay\Core\Kv::get('vk.focus.' . $agent['id'], '');
        if (!preg_match('/^(\d+):(\d+)$/', $v, $m) || (int) $m[2] < time()) {
            return null;
        }
        $t = Tickets::find((int) $m[1]);
        return $t && $t['status'] !== 'closed' ? $t : null;
    }

    public static function setFocus(array $agent, ?array $ticket): void
    {
        $ticket
            ? \Relay\Core\Kv::set('vk.focus.' . $agent['id'], $ticket['id'] . ':' . (time() + self::FOCUS_TTL))
            : \Relay\Core\Kv::delete('vk.focus.' . $agent['id']);
    }

    private static function focusText(array $ticket): string
    {
        return "🎯 Вы в тикете #{$ticket['public_id']}" . (!empty($ticket['ai_summary']) ? ' · ' . $ticket['ai_summary'] : '')
            . "\nПишите обычным сообщением — оно уйдёт клиенту. // — заметка, ! — шаблоны.\n/t — выйти, /t ID — другой тикет. Режим сам выключится через 30 мин тишины.";
    }

    public static function link(int $cmid, int $ticketId): void
    {
        $peer = self::$to ?? self::peer();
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
        return $owner ? '🔒 ведёт ' . Agents::publicName($owner) . (self::dmPeer($ticket) ? ' · переписка у него в личке' : '') . "\n" : "🟢 свободен — ответьте на карточку или нажмите «Взять»\n";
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
        $row2 = $closed ? [] : [$cb('🎯 Вести здесь', 'focus', 'primary')];
        $row2[] = ['action' => ['type' => 'open_link', 'label' => '↗ В панели', 'link' => Config::url('panel/tickets/' . $id)]];
        return ['inline' => true, 'buttons' => [$row, $row2]];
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
        if ($dm = self::dmPeer($ticket)) { // the ticket is taken: follow-ups go to the agent's own dialog, the conversation stays clean
            self::via($dm, function () use ($ticket, $contact, $text, $attachments, $icon) {
                $cmid = self::send("{$icon} #{$ticket['public_id']} · " . Contacts::displayName($contact) . "\n" . $text, null, null, self::vkAttachments($attachments));
                $cmid && self::link($cmid, (int) $ticket['id']);
                self::links((int) $ticket['id'], $attachments, $cmid);
            });
            self::bump($ticket);
            return;
        }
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
        if ($dm = self::dmPeer($ticket)) {
            self::via($dm, static function () use ($ticket, $html) {
                ($cmid = self::send($html)) && self::link($cmid, (int) $ticket['id']);
            });
            return;
        }
        $cmid = self::send($html, null, $ticket['vk_staff_cmid'] ? (int) $ticket['vk_staff_cmid'] : null);
        if ($cmid) {
            self::link($cmid, (int) $ticket['id']);
        }
    }

    public static function closed(array $ticket, ?array $agent): void
    {
        $dm = self::dmPeer($ticket, false);
        $dm && self::via($dm, static fn() => self::send('✅ #' . $ticket['public_id'] . ' закрыт. /next — следующий свободный.'));
        if ($agent && $dm) {
            self::sync(Tickets::find((int) $ticket['id']) ?? $ticket);
            return; // the card already says "закрыт"
        }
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
        self::handover($ticket, $contact);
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
        self::handle($peer, $msg, $agent, $text, $cmid);
    }

    // ── personal desk: VK has no topics, so a taken ticket moves into the agent's own dialog with the community ──

    /** The agent's dialog for this ticket, if it should be handled there. */
    public static function dmPeer(array $ticket, bool $openOnly = true): ?int
    {
        if (empty($ticket['assignee_id']) || ($openOnly && ($ticket['status'] ?? '') === 'closed') || Settings::get('vk.dm', '1') !== '1' || self::peer() === null) {
            return null;
        }
        $a = Agents::find((int) $ticket['assignee_id']);
        if (!$a || empty($a['vk_id']) || !self::dmOn($a) || !Desk::allowed($ticket, $a, 'vk')) {
            return null;
        }
        if (self::isSelf($ticket, (int) $a['vk_id'])) {
            return null; // the agent is the customer of this ticket: never answer himself
        }
        return (int) $a['vk_id'];
    }

    public static function isSelf(array $ticket, int $vkId): bool
    {
        $c = Contacts::find((int) ($ticket['contact_id'] ?? 0));
        return $c && $c['channel'] === 'vk' && (string) $c['external_id'] === (string) $vkId;
    }

    /** Opt-in: an agent turns the personal desk on with /desk, off with /client. */
    public static function dmOn(array $agent): bool
    {
        return \Relay\Core\Kv::get('vk.dm.on.' . $agent['id'], '') !== '';
    }

    private static function via(int $peer, callable $fn): mixed
    {
        $prev = self::$to;
        self::$to = $peer;
        try {
            return $fn();
        } finally {
            self::$to = $prev;
        }
    }

    /** A follow-up went to the agent's dialog: the card shows it without a new message in the conversation. */
    private static function bump(array $ticket): void
    {
        $k = 'vk.bump.' . $ticket['id'];
        if ((int) \Relay\Core\Kv::get($k, '0') > time() - 20) {
            return; // edit the card at most every 20 s
        }
        \Relay\Core\Kv::set($k, (string) time());
        self::sync($ticket);
    }

    /** First time a ticket lands on an agent with a linked VK: send them the context and put them "inside" it. */
    private static function handover(array $ticket, ?array $contact): void
    {
        $dm = self::dmPeer($ticket);
        $k = 'vk.dm.t.' . $ticket['id'];
        if (!$dm || !$contact || \Relay\Core\Kv::get($k, '') === (string) $ticket['assignee_id']) {
            return;
        }
        \Relay\Core\Kv::set($k, (string) $ticket['assignee_id']);
        $agent = Agents::find((int) $ticket['assignee_id']);
        self::setFocus($agent, $ticket);
        $last = DB::all("SELECT author, body FROM messages WHERE ticket_id = ? AND is_internal = 0 ORDER BY id DESC LIMIT 6", [$ticket['id']]);
        $lines = array_map(static fn($m) => ($m['author'] === 'contact' ? '👤 ' : '💬 ') . mb_substr(trim((string) $m['body']), 0, 300), array_reverse($last));
        self::via($dm, static function () use ($ticket, $contact, $lines) {
            $cmid = self::send("📥 Тикет #{$ticket['public_id']} теперь ваш · " . Contacts::displayName($contact)
                . (!empty($ticket['ai_summary']) ? "\n🧠 " . $ticket['ai_summary'] : '')
                . "\n\n" . implode("\n", $lines)
                . "\n\nПишите сюда — ответ уйдёт клиенту. Новые сообщения клиента будут приходить здесь, а не в общую беседу.\n// заметка · ! шаблоны · /t ID другой тикет · /next следующий · /client писать боту как клиент");
            $cmid && self::link($cmid, (int) $ticket['id']);
        });
    }

    /** message_new in a private dialog from a linked agent. Returns true if it was handled as desk work. */
    public static function fromAgentDm(array $msg): bool
    {
        $from = (int) ($msg['from_id'] ?? 0);
        $agent = $from > 0 && self::peer() !== null ? Agents::byVk($from) : null;
        if (!$agent || Settings::get('vk.dm', '1') !== '1') {
            return false;
        }
        $text = trim((string) ($msg['text'] ?? ''));
        $on = 'vk.dm.on.' . $agent['id'];
        if (preg_match('~^/(desk|пульт)$~iu', $text)) {
            \Relay\Core\Kv::set($on, '1');
            self::via($from, static fn() => self::send("🎛 Личный пульт включён.\nВзятые вами тикеты будут приходить сюда, ответ — просто сообщением.\n/next — взять тикет · /tickets — очередь · /client — выключить"));
            return true;
        }
        if (!self::dmOn($agent)) {
            return false; // by default an agent talks to the bot like any customer
        }
        if (preg_match('~^/(client|клиент)$~iu', $text)) {
            \Relay\Core\Kv::delete($on);
            self::via($from, static fn() => self::send('Личный пульт выключен — вы пишете боту как клиент. /desk — включить снова.'));
            return true;
        }
        $ticket = self::ticketFor($msg) ?? self::focus($agent);
        if ($ticket && self::isSelf($ticket, $from)) {
            $ticket = null; // his own request as a customer: never echo it back as a reply
        }
        if (!$ticket && !preg_match('~^[/!#]~u', $text)) {
            $mine = DB::all("SELECT id, public_id, subject, ai_summary FROM tickets WHERE status <> 'closed' AND assignee_id = ? ORDER BY last_message_at DESC LIMIT 5", [$agent['id']]);
            if (count($mine) === 1) {
                $ticket = Tickets::find((int) $mine[0]['id']);
            } else {
                self::via($from, static fn() => self::send($mine
                    ? "Это личный пульт. У вас несколько тикетов — выберите: /t ID или ответьте на сообщение тикета.\n" . implode("\n", array_map(static fn($r) => '#' . $r['public_id'] . ' · ' . mb_substr($r['ai_summary'] ?: $r['subject'], 0, 60), $mine))
                    : "Это личный пульт: активных тикетов нет.\n/next — взять самый старый свободный · /tickets — очередь · /client — написать боту как клиент"));
                return true;
            }
        }
        if ($ticket) {
            self::setFocus($agent, $ticket);
        }
        self::via($from, static fn() => self::handle($from, $msg, $agent, $text, (int) ($msg['conversation_message_id'] ?? 0), $ticket));
        return true;
    }

    private static function handle(int $peer, array $msg, array $agent, string $text, int $cmid, ?array $ticket = null): void
    {
        if (preg_match('~^/(help|stats|tickets|clean|cleanall|next|t|focus|toai|ai)\b\s*(.*)$~isu', $text, $mm)) {
            Cleanup::track($peer, $cmid);
            self::command($peer, $cmid, strtolower($mm[1]), $agent, trim($mm[2]), $msg);
            return;
        }
        $ticket ??= self::ticketFor($msg);
        if (!$ticket && preg_match('~^#([A-Z0-9]{4,10})\s+(.+)$~su', $text, $mm)) {
            $ticket = Tickets::findByPublicId($mm[1]);
            $text = trim($mm[2]);
        }
        if (!$ticket && ($ticket = self::focus($agent))) {
            self::setFocus($agent, $ticket); // every message extends the focus
        }
        $media = self::media($msg);
        if (!$ticket || ($text === '' && !$media)) {
            return;
        }
        $internal = str_starts_with($text, '//');
        if (!$internal && $text !== '!' && ($deny = Desk::deny($ticket, $agent, 'vk'))) {
            self::reply($peer, $cmid, $deny, true);
            return;
        }
        Cleanup::track($peer, $cmid, (int) $ticket['id'], Cleanup::TICKET);
        if (preg_match('~^!([\wа-яё\-]*)$~u', $text, $mm)) {
            $macro = $mm[1] !== '' ? Macros::byShortcut($mm[1]) : null;
            if (!$macro) {
                $list = array_map(static fn($x) => '!' . $x['shortcut'] . ' — ' . $x['title'], array_filter(array_merge(...array_values(Macros::grouped() ?: [[]])), static fn($x) => !empty($x['shortcut'])));
                self::reply($peer, $cmid, $list ? "Шаблоны:\n" . implode("\n", array_slice($list, 0, 40)) : 'Шаблонов пока нет: Панель → Шаблоны.', true);
                DB::q('UPDATE chat_trail SET kind = 0 WHERE chat_id = ? AND message_id = ?', [$peer, $cmid]);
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
        if (!preg_match('/^(take|close|draft|focus):(\d+)$/', $cmd, $mm)) {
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
                if ($deny = Desk::deny($ticket, $agent, 'vk')) {
                    return $deny;
                }
                Tickets::close($ticket, $agent);
                return 'Закрыт';
            case 'draft':
                Jobs::push('draft', ['ticket_id' => (int) $ticket['id'], 'desk' => 'vk']);
                return 'Пишу черновик…';
            case 'focus':
                if ($deny = Desk::deny($ticket, $agent, 'vk')) {
                    return $deny;
                }
                if (empty($ticket['assignee_id'])) {
                    \Relay\Bot\TelegramBot::take($ticket, $agent, 'staff_vk');
                    $ticket = Tickets::find((int) $ticket['id']);
                }
                self::setFocus($agent, $ticket);
                $mid = self::send(Agents::publicName($agent) . ' · ' . self::focusText($ticket));
                $mid && Cleanup::ephemeral((int) self::peer(), [$mid]);
                return self::dmPeer($ticket) ? '📥 #' . $ticket['public_id'] . ' у вас в личке с сообществом' : '🎯 Пишите в беседу — ответ уйдёт в #' . $ticket['public_id'];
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

    private static function command(int $peer, int $cmid, string $cmd, array $agent, string $args = '', array $msg = []): void
    {
        switch ($cmd) {
            case 'help':
                self::reply($peer, $cmid, "Пульт поддержки VK\n"
                    . "🎯 Самый удобный способ: кнопка «Вести здесь» на карточке или /t ID — дальше пишите просто текстом, всё уходит клиенту. /t — выйти.\n"
                    . "• ответ на карточку или сообщение тикета → тоже уходит клиенту\n• #ID текст — ответ по номеру\n• //текст — заметка, клиент не видит\n• !шаблон — отправить шаблон, ! — список\n"
                    . "/next — взять самый старый свободный тикет\n/ai [ID] — передать диалог ИИ-помощнику\n/tickets — открытые с кнопками\n/stats — сводка\n"
                    . "/clean — убрать служебные сообщения · ответом на тикет: /clean all — всё по тикету · /clean 30 — последние 30\n/cleanall [12h|3d] — закрытые тикеты и весь шум (админ)\n"
                    . "📥 Личный пульт: взятый тикет переезжает к вам в личку с сообществом — новые сообщения клиента приходят туда, беседа не засоряется. /client — писать боту как клиент, /desk — вернуть.\n"
                    . "Служебные ответы бота исчезают сами через пару минут. ВК даёт удалять сообщения только за последние 24 часа.", true);
                return;
            case 'stats':
                $s = Stats::overview(7);
                self::reply($peer, $cmid, sprintf("Сводка за 7 дней\nОткрыто: %d · ждут клиента: %d · без исполнителя: %d\nСегодня новых: %d · закрыто: %d · оценка: %s", $s['open'], $s['pending'], $s['unassigned'], $s['today'], $s['closed_period'], $s['rating'] ?? '—'), true);
                return;
            case 't':
            case 'focus':
                if ($args === '') {
                    self::setFocus($agent, null);
                    self::reply($peer, $cmid, 'Режим тикета выключен. Отвечайте на карточки или /t ID.', true);
                    return;
                }
                $t = Tickets::findByPublicId(strtoupper(ltrim($args, '#')));
                if (!$t || $t['status'] === 'closed') {
                    self::reply($peer, $cmid, 'Открытый тикет #' . ltrim($args, '#') . ' не найден.', true);
                    return;
                }
                if ($deny = Desk::deny($t, $agent, 'vk')) {
                    self::reply($peer, $cmid, $deny, true);
                    return;
                }
                empty($t['assignee_id']) && \Relay\Bot\TelegramBot::take($t, $agent, 'staff_vk');
                self::setFocus($agent, $t);
                self::reply($peer, $cmid, self::focusText($t), true);
                return;
            case 'next':
                $t = Tickets::nextFree($agent, 'vk');
                if (!$t) {
                    self::reply($peer, $cmid, '✨ Свободных тикетов нет.', true);
                    return;
                }
                \Relay\Bot\TelegramBot::take($t, $agent, 'staff_vk');
                self::setFocus($agent, $t = Tickets::find((int) $t['id']));
                $first = (string) DB::val("SELECT body FROM messages WHERE ticket_id = ? AND author = 'contact' ORDER BY id DESC LIMIT 1", [$t['id']]);
                self::send(self::focusText($t) . "\n\nПоследнее от клиента:\n" . mb_substr($first, 0, 600), null, $t['vk_staff_cmid'] && self::$to === null ? (int) $t['vk_staff_cmid'] : $cmid);
                return;
            case 'toai':
            case 'ai':
                $t = self::ticketFor($msg) ?? ($args !== '' ? Tickets::findByPublicId(strtoupper(ltrim($args, '#'))) : self::focus($agent));
                if (!$t) {
                    self::reply($peer, $cmid, 'Ответьте /ai на сообщение тикета, /ai ID или войдите в тикет (/t ID).', true);
                    return;
                }
                if ($deny = Desk::deny($t, $agent, 'vk')) {
                    self::reply($peer, $cmid, $deny, true);
                    return;
                }
                $err = Tickets::handToAi($t, $agent, 'staff_vk');
                $err === '' && self::setFocus($agent, null);
                self::reply($peer, $cmid, $err !== '' ? $err : '🤖 #' . $t['public_id'] . ' передан ИИ-помощнику. Позовёт человека — придёт новый тикет.');
                return;
            case 'clean':
            case 'cleanall':
                self::clean($peer, $cmid, $cmd, $agent, $args, $msg);
                return;
        }
        [$w, $p] = Desk::scopeSql($agent, 'vk');
        $rows = DB::all("SELECT t.id, t.public_id, t.subject, t.ai_summary, t.assignee_id, a.name AS who FROM tickets t JOIN contacts c ON c.id = t.contact_id LEFT JOIN agents a ON a.id = t.assignee_id WHERE t.status = 'open' AND $w ORDER BY t.assignee_id IS NOT NULL, t.priority DESC, t.id LIMIT 15", $p);
        $free = array_slice(array_values(array_filter($rows, static fn($r) => !$r['assignee_id'])), 0, 5);
        $kb = $free ? ['inline' => true, 'buttons' => array_map(static fn($r) => [['action' => ['type' => 'callback', 'label' => mb_substr('🎯 #' . $r['public_id'] . ' ' . ($r['ai_summary'] ?: $r['subject']), 0, 40), 'payload' => json_encode(['d' => 'focus:' . $r['id']])], 'color' => 'secondary']], $free)] : null;
        $mid = self::send($rows ? "Открытые:\n" . implode("\n", array_map(static fn($r) => '#' . $r['public_id'] . ' · ' . mb_substr($r['ai_summary'] ?: $r['subject'], 0, 60) . ($r['who'] ? ' → ' . $r['who'] : ' · свободен'), $rows)) . ($free ? "\n\nНажмите тикет, чтобы взять и вести его здесь:" : '') : 'Открытых тикетов нет', $kb, $cmid ?: null);
        $mid && Cleanup::ephemeral($peer, [$mid, $cmid]);
    }

    private static function clean(int $peer, int $cmid, string $cmd, array $agent, string $args, array $msg): void
    {
        if ($cmd === 'cleanall') {
            if (!Auth::can('admin', $agent)) {
                self::reply($peer, $cmid, 'Глобальная чистка — для админов и владельца.', true);
                return;
            }
            $mid = self::send('🧹 Чищу беседу в фоне…');
            Jobs::push('chat_clean', ['chat' => $peer, 'hours' => Cleanup::hours($args), 'agent' => (int) $agent['id'], 'report' => $mid], 1);
            Cleanup::ephemeral($peer, [$cmid]);
            return;
        }
        $ticket = self::ticketFor($msg);
        $arg = strtolower($args);
        if ($arg === 'all') {
            if (!$ticket || !(Auth::can('manager', $agent) || (int) ($ticket['assignee_id'] ?? 0) === (int) $agent['id'])) {
                self::reply($peer, $cmid, $ticket ? 'Полностью чистить тикет может его исполнитель или менеджер.' : 'Отправьте /clean all ответом на карточку тикета.', true);
                return;
            }
            $n = Cleanup::ticket($peer, $ticket);
        } elseif ($arg !== '' && ctype_digit($arg)) {
            if (!Auth::can('manager', $agent)) {
                self::reply($peer, $cmid, '/clean N — для менеджеров и выше.', true);
                return;
            }
            $n = Cleanup::last($peer, null, (int) $arg);
        } else {
            $n = Cleanup::noise($peer, null);
        }
        Cleanup::delete($peer, [$cmid]);
        $mid = self::send('🧹 Удалено: ' . $n . ($n === 0 ? ' (ВК удаляет только сообщения моложе 24 часов)' : ''));
        $mid && Cleanup::ephemeral($peer, [$mid]);
    }

    private static function reply(int $peer, int $cmid, string $text, bool $ephemeral = false): void
    {
        $mid = self::send($text, null, $cmid ?: null);
        $ephemeral && $mid && Cleanup::ephemeral($peer, [$mid, $cmid]);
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

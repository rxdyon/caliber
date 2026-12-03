<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\Channels\Telegram;
use Relay\Core\Audit;
use Relay\Core\Auth;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\Settings;
use Relay\Domain\Agents;
use Relay\Domain\Cleanup;
use Relay\Domain\Contacts;
use Relay\Domain\Desk;
use Relay\Core\Jobs;
use Relay\Domain\Invites;
use Relay\Domain\Macros;
use Relay\Domain\Moderation;
use Relay\Domain\StaffDesk;
use Relay\Domain\Stats;
use Relay\Domain\Tickets;

/** Routes Telegram updates: customers in private chats, the team in the staff group, moderation elsewhere. */
final class TelegramBot
{
    public static function handle(array $update): void
    {
        if (isset($update['callback_query'])) {
            self::callback($update['callback_query']);
            return;
        }
        if (isset($update['my_chat_member'])) {
            self::membership($update['my_chat_member']);
            return;
        }
        if (isset($update['edited_message'])) {
            self::edited($update['edited_message']);
            return;
        }
        $message = $update['message'] ?? null;
        if (!$message || !isset($message['from']) || ($message['from']['is_bot'] ?? false)) {
            return;
        }
        $chatType = $message['chat']['type'] ?? '';
        if ($chatType === 'private') {
            self::privateMessage($message);
            return;
        }
        if (in_array($chatType, ['group', 'supergroup'], true)) {
            self::groupMessage($message);
        }
    }

    private static function privateMessage(array $m): void
    {
        $from = $m['from'];
        $text = (string) ($m['text'] ?? $m['caption'] ?? '');

        // Team invite: t.me/<bot>?start=join_<token>
        if (preg_match('~^/start join_([a-f0-9]{32})$~', $text, $mm)) {
            self::acceptInvite($from, $mm[1]);
            return;
        }
        // Panel account linking: t.me/<bot>?start=link_<token>
        if (preg_match('~^/start link_([a-f0-9]{32})$~', $text, $mm)) {
            self::linkAccount($from, $mm[1]);
            return;
        }
        $agent = Agents::byTelegram((int) $from['id']);
        if ($agent && preg_match('~^/(panel|me|stats|help)\b~', $text)) {
            self::agentPrivateCommand($agent, $text);
            return;
        }

        $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
        // Website sign-in: t.me/<bot>?start=login_<token>
        if (preg_match('~^/start login_([a-f0-9]{32})$~', $text, $mm)) {
            \Relay\Domain\CustomerAuth::ask($contact, $mm[1]);
            return;
        }
        $attachments = self::attachments($m);
        if ($text === '' && !$attachments) {
            Telegram::send($from['id'], Texts::get('unsupported', [], $contact['lang']));
            return;
        }
        CustomerBot::handle($contact, $text, null, $attachments);
    }

    /** Customers fixing a typo: the team sees the corrected text in the same ticket. */
    private static function edited(array $m): void
    {
        if (($m['chat']['type'] ?? '') !== 'private' || ($m['from']['is_bot'] ?? false)) {
            return;
        }
        $text = trim((string) ($m['text'] ?? $m['caption'] ?? ''));
        $contact = DB::row("SELECT * FROM contacts WHERE channel = 'telegram' AND external_id = ?", [(string) $m['from']['id']]);
        $ticket = $contact ? Tickets::activeFor((int) $contact['id']) : null;
        if ($ticket && $text !== '' && \Relay\Domain\Consent::has($contact)) {
            Tickets::addCustomerMessage($ticket, $contact, Texts::get('edited', ['text' => $text], 'ru'), 'telegram');
        }
    }

    /** The bot was blocked/unblocked by a customer, or its rights in the staff group changed. */
    private static function membership(array $u): void
    {
        $chat = $u['chat'] ?? [];
        $status = $u['new_chat_member']['status'] ?? '';
        if (($chat['type'] ?? '') === 'private') {
            DB::q("UPDATE contacts SET is_blocked = ? WHERE channel = 'telegram' AND external_id = ?", [$status === 'kicked' ? 1 : 0, (string) $chat['id']]);
            return;
        }
        if ((int) ($chat['id'] ?? 0) === StaffDesk::chatId()) {
            StaffDesk::refresh();
        }
    }

    private static function groupMessage(array $m): void
    {
        $chatId = (int) $m['chat']['id'];
        $text = trim((string) ($m['text'] ?? $m['caption'] ?? ''));
        $agent = Agents::byTelegram((int) $m['from']['id']);
        $staffChat = StaffDesk::chatId();

        if (str_starts_with($text, '/') && !str_starts_with($text, '//')) {
            [$cmd] = explode(' ', $text, 2);
            $cmd = strtolower(explode('@', substr($cmd, 1))[0]);
            if ($cmd === 'bind' && $agent && Auth::can('admin', $agent)) {
                Settings::set('telegram.staff_chat', (string) $chatId);
                Settings::set('telegram.can_topics', '1');
                $st = StaffDesk::refresh();
                Audit::log((int) $agent['id'], 'staff_chat_bound', (string) $chatId);
                self::replyTo($m, '✅ Эта группа теперь — пульт поддержки: ' . Telegram::escape($st['text']) . '.' . (empty($st['topics']) ? "\nОтвечайте реплаем на карточку тикета. Для отдельной темы на каждый тикет включите «Темы» и дайте боту право «Управление темами», затем снова /bind." : ''));
                return;
            }
            if (in_array($cmd, ['ask', 'ai'], true) && $agent && $staffChat !== null && $chatId === $staffChat) {
                self::staffAssistant($m, $agent, $text);
                return;
            }
            if ($agent) {
                self::groupCommand($m, $agent, $cmd, trim(substr($text, strlen(explode(' ', $text)[0]))));
            }
            return;
        }

        if ($staffChat === null || $chatId !== $staffChat || !$agent) {
            return;
        }
        // The system chat manager: mention, reply to it, "Релей, …".
        if (StaffAssistant::wants($m, $text)) {
            self::staffAssistant($m, $agent, $text);
            return;
        }
        // Staff chat: replies to ticket messages (or anything in a ticket topic) go to the customer.
        $ticket = StaffDesk::ticketFor($m);
        $media = self::attachments($m);
        if (!$ticket || ($text === '' && !$media)) {
            return;
        }
        $internal = str_starts_with($text, '//');
        // Ownership lock: a taken ticket is answered only by its assignee (seniors may step in). Notes are open to all.
        if (!$internal && !preg_match('~^!$~', $text) && ($deny = Desk::deny($ticket, $agent, 'tg'))) {
            self::react($m, '🙈');
            self::replyTo($m, Telegram::escape($deny), true);
            return;
        }
        // Templates: "!refund" sends the template, "!" lists them.
        if (preg_match('~^!([\wа-яё\-]*)$~u', $text, $mm)) {
            $macro = $mm[1] !== '' ? Macros::byShortcut($mm[1]) : null;
            if (!$macro) {
                self::replyTo($m, self::macroList($mm[1]), true);
                Cleanup::track((int) $m['chat']['id'], (int) $m['message_id'], null, Cleanup::NOISE, self::thread($m));
                return;
            }
            Tickets::replyWithMacro($ticket, $agent, $macro, 'staff_chat');
            Cleanup::track((int) $m['chat']['id'], (int) $m['message_id'], (int) $ticket['id'], Cleanup::TICKET, self::thread($m));
            self::react($m, '👌');
            return;
        }
        Cleanup::track((int) $m['chat']['id'], (int) $m['message_id'], (int) $ticket['id'], Cleanup::TICKET, self::thread($m));
        $body = $internal ? ltrim(substr($text, 2)) : $text;
        Tickets::reply($ticket, $agent, $body, 'staff_chat', $internal, $internal ? null : $media);
        if (!$internal) {
            self::react($m, '👌');
        }
    }

    private static function react(array $m, string $emoji): void
    {
        Telegram::call('setMessageReaction', ['chat_id' => $m['chat']['id'], 'message_id' => $m['message_id'], 'reaction' => [['type' => 'emoji', 'emoji' => $emoji]]], 5);
    }

    private static function staffAssistant(array $m, array $agent, string $text): void
    {
        $ticket = StaffDesk::ticketFor($m);
        Telegram::call('sendChatAction', ['chat_id' => $m['chat']['id'], 'action' => 'typing'] + (!empty($m['is_topic_message']) ? ['message_thread_id' => $m['message_thread_id']] : []), 5);
        Jobs::push('staff_ai', [
            'agent_id'   => (int) $agent['id'],
            'chat_id'    => (int) $m['chat']['id'],
            'thread_id'  => !empty($m['is_topic_message']) ? (int) $m['message_thread_id'] : null,
            'message_id' => (int) $m['message_id'],
            'ticket_id'  => $ticket['id'] ?? null,
            'question'   => StaffAssistant::strip($text),
        ]);
    }

    private static function macroList(string $query): string
    {
        $lines = [];
        foreach (Macros::grouped() as $cat => $list) {
            $items = array_filter($list, static fn($x) => $x['shortcut'] && ($query === '' || str_contains($x['shortcut'], mb_strtolower($query)) || mb_stripos($x['title'], $query) !== false));
            if ($items) {
                $lines[] = '<b>' . Telegram::escape($cat) . '</b>';
                foreach ($items as $x) {
                    $lines[] = '<code>!' . Telegram::escape($x['shortcut']) . '</code> — ' . Telegram::escape($x['title']);
                }
            }
        }
        return $lines ? ($query !== '' ? "Шаблона <code>!" . Telegram::escape($query) . "</code> нет. Похожие:\n" : "<b>Шаблоны</b> — отправьте команду в теме тикета:\n") . implode("\n", $lines) : 'Шаблонов пока нет: Панель → Шаблоны.';
    }

    private static function groupCommand(array $m, array $agent, string $cmd, string $args): void
    {
        $chatId = (int) $m['chat']['id'];
        if ($chatId === StaffDesk::chatId()) {
            Cleanup::track($chatId, (int) $m['message_id'], null, Cleanup::NOISE, self::thread($m));
        }
        switch ($cmd) {
            case 'clean':
            case 'cleanall':
                self::clean($m, $agent, $cmd, $args);
                return;
            case 'next':
                self::next($m, $agent);
                return;
            case 'help':
                self::replyTo($m, self::helpText(), true);
                return;
            case 'version':
                self::replyTo($m, 'Relay v' . APP_VERSION, true);
                return;
            case 'role':
                self::replyTo($m, '👤 ' . Telegram::escape($agent['name']) . ' · ' . Agents::ROLE_LABELS[$agent['role']], true);
                return;
            case 'stats':
                $s = Stats::overview(7);
                self::replyTo($m, sprintf(
                    "<b>Сводка за 7 дней</b>\nОткрыто: %d · ждут клиента: %d · без исполнителя: %d\nСегодня новых: %d · закрыто за неделю: %d\nПервый ответ (медиана): %s · оценка: %s",
                    $s['open'], $s['pending'], $s['unassigned'], $s['today'], $s['closed_period'],
                    human_minutes($s['median_first_reply_min']), $s['rating'] ?? '—'
                ), true);
                return;
            case 'agents':
                $list = array_map(static fn($a) => ($a['is_active'] ? '•' : '◦') . ' ' . Telegram::escape($a['name']) . ' — ' . Agents::ROLE_LABELS[$a['role']] . " · {$a['replies']} отв.", Agents::all());
                self::replyTo($m, "<b>Команда</b>\n" . implode("\n", $list), true);
                return;
            case 'toai':
            case 'bot':
                $ticket = StaffDesk::ticketFor($m) ?? ($args !== '' ? Tickets::findByPublicId(strtoupper(ltrim($args, '#'))) : null);
                if (!$ticket) {
                    self::replyTo($m, 'Отправьте /toai в теме тикета (или /toai ABC123) — диалог перейдёт к ИИ-помощнику.', true);
                    return;
                }
                if ($deny = Desk::deny($ticket, $agent, 'tg')) {
                    self::replyTo($m, Telegram::escape($deny), true);
                    return;
                }
                $err = Tickets::handToAi($ticket, $agent, 'staff_chat');
                self::replyTo($m, $err !== '' ? Telegram::escape($err) : '🤖 #' . $ticket['public_id'] . ' передан ИИ-помощнику. Если клиент позовёт человека — придёт новый тикет.');
                return;
            case 'close':
                $ticket = StaffDesk::ticketFor($m) ?? ($args !== '' ? Tickets::findByPublicId(ltrim($args, '#')) : null);
                if (!$ticket) {
                    self::replyTo($m, 'Укажите тикет: /close ABC123 или ответьте этой командой в теме тикета.');
                    return;
                }
                if ($deny = Desk::deny($ticket, $agent, 'tg')) {
                    self::replyTo($m, Telegram::escape($deny), true);
                    return;
                }
                Tickets::close($ticket, $agent);
                return;
            case 'invite':
                if (!Auth::can('manager', $agent)) {
                    return;
                }
                [$role, $hours] = array_pad(preg_split('/\s+/', $args ?: 'agent'), 2, '24');
                $role = in_array($role, ['agent', 'manager', 'admin'], true) ? $role : 'agent';
                if (!Agents::canGrant($agent, $role)) {
                    self::replyTo($m, 'Нельзя выдать роль выше или равную своей.');
                    return;
                }
                $token = Invites::create('invite', $role, null, (int) $agent['id'], max(1, min(168, (int) $hours)));
                self::replyTo($m, "Приглашение (" . Agents::ROLE_LABELS[$role] . ", " . (int) $hours . " ч):\n" . self::inviteLink($token));
                return;
            case 'warn':
            case 'mute':
            case 'kick':
            case 'ban':
            case 'unban':
                self::moderate($m, $agent, $cmd, $args);
                return;
        }
    }

    private static function moderate(array $m, array $agent, string $action, string $args): void
    {
        if (!Auth::can('manager', $agent)) {
            self::replyTo($m, 'Модерация доступна менеджерам и выше.');
            return;
        }
        $parts = $args === '' ? [] : preg_split('/\s+/', $args);
        $target = $m['reply_to_message']['from'] ?? null;
        if (!$target && isset($parts[0]) && ctype_digit($parts[0])) {
            $target = ['id' => (int) array_shift($parts), 'first_name' => $parts[0] ?? 'user'];
        }
        if (!$target || ($target['is_bot'] ?? false)) {
            self::replyTo($m, "Ответьте командой на сообщение нарушителя или укажите ID:\n/{$action} 123456789 [30m|2h|1d] [причина]");
            return;
        }
        if (Agents::byTelegram((int) $target['id'])) {
            self::replyTo($m, 'Сотрудников модерировать нельзя.');
            return;
        }
        $default = ['mute' => 60, 'ban' => 0, 'warn' => 0, 'kick' => 0, 'unban' => 0][$action];
        $minutes = null;
        if (isset($parts[0]) && preg_match('/^\d+[mhd]$/i', $parts[0])) {
            $minutes = Moderation::parseDuration(array_shift($parts), $default);
        } elseif ($default) {
            $minutes = $default;
        }
        $name = trim(($target['first_name'] ?? '') . ' ' . ($target['last_name'] ?? '')) ?: (string) $target['id'];
        self::replyTo($m, Moderation::apply((int) $m['chat']['id'], (int) $target['id'], $name, $action, implode(' ', $parts), $minutes ?: null, $agent));
    }

    private static function callback(array $q): void
    {
        $data = (string) ($q['data'] ?? '');
        $from = $q['from'];
        $answer = static fn(string $text = '', bool $alert = false) => Telegram::call('answerCallbackQuery', ['callback_query_id' => $q['id'], 'text' => $text, 'show_alert' => $alert]);

        if (preg_match('/^rate:(\d+):([1-5])$/', $data, $mm)) {
            $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
            CustomerBot::rate($contact, (int) $mm[1], (int) $mm[2]);
            $answer(str_repeat('★', (int) $mm[2]));
            if (isset($q['message'])) {
                Telegram::call('editMessageReplyMarkup', ['chat_id' => $q['message']['chat']['id'], 'message_id' => $q['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
            }
            return;
        }

        if ($data === 'consent:yes' || preg_match('/^voice:(\d+)$/', $data, $vm)) {
            $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
            if ($data === 'consent:yes') {
                $answer('✓');
                if (isset($q['message'])) {
                    Telegram::call('editMessageReplyMarkup', ['chat_id' => $q['message']['chat']['id'], 'message_id' => $q['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
                }
                if (!\Relay\Domain\Consent::has($contact)) {
                    CustomerBot::accept($contact, 'telegram inline button «' . Texts::get('btn.consent', [], $contact['lang']) . '»');
                }
                return;
            }
            $answer('🔊');
            Jobs::push('voice', ['contact_id' => (int) $contact['id'], 'turn_id' => (int) $vm[1]]);
            return;
        }

        if (preg_match('/^login:([a-f0-9]{32}):([01])$/', $data, $lm)) {
            $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
            if (isset($q['message'])) {
                Telegram::call('editMessageReplyMarkup', ['chat_id' => $q['message']['chat']['id'], 'message_id' => $q['message']['message_id'], 'reply_markup' => ['inline_keyboard' => []]]);
            }
            $answer(mb_substr(\Relay\Domain\CustomerAuth::decide($contact, $lm[1], $lm[2] === '1'), 0, 190));
            return;
        }
        if (str_starts_with($data, 'f:')) {
            $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
            $answer(Screens::press($contact, $data, isset($q['message']) ? (int) $q['message']['message_id'] : null));
            return;
        }
        if (preg_match('/^info:(\d+)$/', $data)) {
            $answer('Тикет закрыт');
            return;
        }
        if (!preg_match('/^(take|grab|close|draft):(\d+)$/', $data, $mm)) {
            $answer();
            return;
        }
        $agent = Agents::byTelegram((int) $from['id']);
        $ticket = Tickets::find((int) $mm[2]);
        if (!$agent || !$ticket) {
            $answer('Только для сотрудников', true);
            return;
        }
        switch ($mm[1]) {
            case 'take':
            case 'grab':
                $answer(self::take($ticket, $agent, 'telegram'), true);
                return;
            case 'close':
                if ($deny = Desk::deny($ticket, $agent, 'tg')) {
                    $answer($deny, true);
                    return;
                }
                Tickets::close($ticket, $agent);
                $answer('Закрыт');
                return;
            case 'draft':
                $answer('Пишу черновик…');
                Jobs::push('draft', ['ticket_id' => (int) $ticket['id'], 'desk' => 'tg']);
                return;
        }
    }

    /** «Взять»: free → yours; yours → nothing; someone else's → refused for operators, taken over by seniors. */
    public static function take(array $ticket, array $agent, string $via): string
    {
        $desk = $via === 'panel' ? 'panel' : (str_contains($via, 'vk') ? 'vk' : 'tg');
        if (!Desk::allowed($ticket, $agent, $desk)) {
            return Desk::foreignText($ticket);
        }
        $cur = (int) ($ticket['assignee_id'] ?? 0);
        if ($cur === (int) $agent['id']) {
            return 'Тикет уже ваш';
        }
        if ($cur && !Agents::isSenior($agent)) {
            $owner = Agents::find($cur);
            return $owner ? Tickets::lockText($ticket, $owner) : 'Тикет уже в работе';
        }
        $prev = $cur ? Agents::find($cur) : null;
        Tickets::assign($ticket, $agent);
        Desk::mirror($ticket, $prev
            ? '🛡 <b>' . Telegram::escape(Agents::publicName($agent)) . '</b> перехватил(а) тикет у ' . Telegram::escape(Agents::publicName($prev))
            : '🙋 <b>' . Telegram::escape(Agents::publicName($agent)) . '</b> взял(а) тикет', false, 'all');
        return $prev ? 'Перехвачено у ' . $prev['name'] : 'Тикет ваш — другие не смогут ответить';
    }

    private static function acceptInvite(array $from, string $token): void
    {
        $invite = Invites::valid($token, 'invite');
        if (!$invite) {
            Telegram::send($from['id'], 'Ссылка-приглашение недействительна или устарела.');
            return;
        }
        $agent = Agents::byTelegram((int) $from['id']);
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) ?: ($from['username'] ?? 'Agent');
        if ($agent) {
            DB::q('UPDATE agents SET role = ? WHERE id = ? AND role <> \'owner\'', [$invite['role'], $agent['id']]);
        } else {
            $agent = Agents::create($name, $invite['role'], null, null, (int) $from['id']);
        }
        Invites::consume($token, (int) $agent['id']);
        Audit::log((int) $agent['id'], 'invite_accepted', $invite['role']);
        $setup = Invites::create('setup', null, (int) $agent['id'], (int) $agent['id'], 48);
        Telegram::send($from['id'], sprintf(
            "🎉 Добро пожаловать в команду, <b>%s</b>! Роль: %s.\n\nЗадайте логин и пароль для веб-панели (ссылка действует 48 ч):\n%s\n\nОтвечать клиентам можно и прямо в группе поддержки — реплаем на сообщение тикета.",
            Telegram::escape($name), Agents::ROLE_LABELS[$invite['role']], Config::url('panel/setup/' . $setup)
        ));
    }

    private static function linkAccount(array $from, string $token): void
    {
        $invite = Invites::valid($token, 'link');
        if (!$invite || !$invite['agent_id']) {
            Telegram::send($from['id'], 'Ссылка для привязки недействительна или устарела. Создайте новую в панели → Профиль.');
            return;
        }
        $other = Agents::byTelegram((int) $from['id']);
        if ($other && (int) $other['id'] !== (int) $invite['agent_id']) {
            Telegram::send($from['id'], 'Этот Telegram уже привязан к сотруднику ' . Telegram::escape(Agents::publicName($other)) . '.');
            return;
        }
        DB::q('UPDATE agents SET telegram_id = ? WHERE id = ?', [(int) $from['id'], (int) $invite['agent_id']]);
        Invites::consume($token, (int) $invite['agent_id']);
        $agent = Agents::find((int) $invite['agent_id']);
        Audit::log((int) $agent['id'], 'telegram_linked', (string) $from['id']);
        Telegram::send($from['id'], sprintf(
            "✅ Telegram привязан к аккаунту <b>%s</b> (%s).\nТеперь вы можете отвечать клиентам прямо в группе поддержки, а команды /stats и /panel работают здесь.",
            Telegram::escape(Agents::publicName($agent)), Agents::ROLE_LABELS[$agent['role']]
        ));
    }

    public static function linkUrl(string $token): string
    {
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        return "https://t.me/{$bot}?start=link_{$token}";
    }

    private static function agentPrivateCommand(array $agent, string $text): void
    {
        if (str_starts_with($text, '/stats')) {
            $s = Stats::overview(7);
            Telegram::send($agent['telegram_id'], sprintf("Открыто: %d · без исполнителя: %d · сегодня: %d", $s['open'], $s['unassigned'], $s['today']));
            return;
        }
        Telegram::send($agent['telegram_id'], "Панель: " . Config::url('panel') . "\n\n" . self::helpText());
    }

    public static function inviteLink(string $token): string
    {
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        return $bot !== '' ? "https://t.me/{$bot}?start=join_{$token}" : Config::url('panel/join/' . $token);
    }

    private static function helpText(): string
    {
        return "<b>Команды команды</b>\n"
            . "Ответ клиенту — реплай на сообщение тикета (или любое сообщение в теме тикета).\n"
            . "Фото, файлы и голосовые реплаем тоже уходят клиенту.\n"
            . "<code>//текст</code> — внутренняя заметка, клиент её не увидит.\n"
            . "<code>!refund</code> — отправить шаблон, <code>!</code> — список шаблонов.\n"
            . "@бот или «Релей, …» — системный менеджер: очередь, сводка, черновик, какой шаблон подходит.\n"
            . "/next — взять самый старый свободный тикет\n"
            . "/clean — убрать служебные сообщения здесь (в теме закрытого тикета — всю тему)\n"
            . "/clean all — всё по тикету, кроме карточки · /clean 30 — последние 30\n"
            . "/cleanall [12h|3d] — глобально: закрытые тикеты и весь служебный шум (админ)\n"
            . "/close [ID] — закрыть тикет\n/toai [ID] — передать диалог ИИ-помощнику (клиент может вернуть человека)\n/stats — сводка\n/agents — команда\n/invite [agent|manager] [часы] — пригласить\n"
            . "/warn /mute /kick /ban /unban — модерация (реплаем или ID, время 30m/2h/1d)\n/bind — сделать группу пультом поддержки\n/role · /version";
    }

    /** Replies in the same topic. In the staff chat the reply is tracked; $ephemeral ones vanish with the command. */
    private static function replyTo(array $m, string $html, bool $ephemeral = false): ?int
    {
        $extra = ['reply_parameters' => ['message_id' => $m['message_id'], 'allow_sending_without_reply' => true]];
        $thread = !empty($m['message_thread_id']) && !empty($m['is_topic_message']) ? (int) $m['message_thread_id'] : null;
        if ($thread) {
            $extra['message_thread_id'] = $thread;
        }
        $mid = Telegram::send($m['chat']['id'], $html, $extra);
        $chat = (int) $m['chat']['id'];
        if ($mid && $chat === StaffDesk::chatId()) {
            Cleanup::track($chat, $mid, null, Cleanup::NOISE, $thread);
            $ephemeral && Cleanup::ephemeral($chat, [$mid, (int) $m['message_id']]);
        }
        return $mid;
    }

    private static function thread(array $m): ?int
    {
        return !empty($m['message_thread_id']) && !empty($m['is_topic_message']) ? (int) $m['message_thread_id'] : null;
    }

    /**
     * /clean — local cleanup where the command is sent:
     *   in a closed ticket's topic → the whole topic; elsewhere → service messages here;
     *   /clean all (in a ticket topic or as a reply to its card) → everything of that ticket except the card;
     *   /clean 30 → the last 30 desk messages here; reply + /clean in an ordinary group → everything below.
     * /cleanall [12h|3d] — global: closed tickets (older than…) and all service noise, in the background.
     */
    private static function clean(array $m, array $agent, string $cmd, string $args): void
    {
        $chat = (int) $m['chat']['id'];
        $thread = self::thread($m);
        $self = (int) $m['message_id'];
        if ($chat !== StaffDesk::chatId()) {
            self::replyTo($m, 'Чистка работает в группе команды (после /bind).');
            return;
        }
        if ($cmd === 'cleanall') {
            if (!Auth::can('admin', $agent)) {
                self::replyTo($m, 'Глобальная чистка — для админов и владельца.', true);
                return;
            }
            $mid = self::replyTo($m, '🧹 Чищу группу в фоне…');
            Jobs::push('chat_clean', ['chat' => $chat, 'hours' => Cleanup::hours($args), 'agent' => (int) $agent['id'], 'report' => $mid, 'thread' => $thread], 1);
            Cleanup::ephemeral($chat, [$self]);
            return;
        }
        $ticket = StaffDesk::ticketFor($m);
        $arg = strtolower(trim($args));
        $n = 0;
        if ($arg === 'all') {
            if (!$ticket || !(Auth::can('manager', $agent) || (int) ($ticket['assignee_id'] ?? 0) === (int) $agent['id'])) {
                self::replyTo($m, $ticket ? 'Полностью чистить тикет может его исполнитель или менеджер.' : 'Отправьте /clean all в теме тикета или ответом на его карточку.', true);
                return;
            }
            $n = Cleanup::ticket($chat, $ticket, $ticket['status'] === 'closed');
        } elseif (ctype_digit($arg) && $arg !== '') {
            if (!Auth::can('manager', $agent)) {
                self::replyTo($m, '/clean N — для менеджеров и выше.', true);
                return;
            }
            $n = Cleanup::last($chat, $thread, (int) $arg);
        } elseif (!empty($m['reply_to_message']['message_id']) && !$ticket && !StaffDesk::isForum() && Auth::can('manager', $agent)) {
            $n = Cleanup::range($chat, (int) $m['reply_to_message']['message_id'], $self);
        } elseif ($ticket && $thread && $ticket['status'] === 'closed') {
            $n = Cleanup::ticket($chat, $ticket, true);
            return; // the topic is gone together with the command
        } else {
            $n = Cleanup::noise($chat, $thread);
        }
        Cleanup::delete($chat, [$self]);
        $mid = Telegram::send($chat, '🧹 Удалено: ' . $n, $thread ? ['message_thread_id' => $thread] : []);
        if ($mid) {
            Cleanup::track($chat, $mid, null, Cleanup::NOISE, $thread);
            Cleanup::ephemeral($chat, [$mid]);
        }
    }

    /** /next — takes the oldest free ticket and points to it. */
    private static function next(array $m, array $agent): void
    {
        $t = Tickets::nextFree($agent, 'tg');
        if (!$t) {
            self::replyTo($m, '✨ Свободных тикетов нет.', true);
            return;
        }
        $msg = self::take($t, $agent, 'staff_chat');
        $chat = (int) $m['chat']['id'];
        $where = !empty($t['staff_topic_id']) ? 'https://t.me/c/' . substr((string) $chat, 4) . '/' . (int) $t['staff_topic_id'] : null;
        self::replyTo($m, '🎯 <b>#' . Telegram::escape($t['public_id']) . '</b> · ' . Telegram::escape($t['ai_summary'] ?: $t['subject']) . "\n" . Telegram::escape($msg) . ($where ? "\n<a href=\"$where\">Открыть тему →</a>" : ''), true);
    }

    /** Media of a message; from_chat/message_id let the staff desk copy it as-is (copyMessage keeps quality). */
    private static function attachments(array $m): ?array
    {
        $ref = ['from_chat' => $m['chat']['id'], 'message_id' => $m['message_id']];
        if (!empty($m['photo'])) {
            return [['type' => 'photo', 'file_id' => end($m['photo'])['file_id']] + $ref];
        }
        foreach (['animation', 'document', 'video', 'voice', 'audio', 'video_note', 'sticker'] as $type) {
            if (!empty($m[$type])) {
                return [['type' => $type, 'file_id' => $m[$type]['file_id'], 'name' => $m[$type]['file_name'] ?? null] + $ref];
            }
        }
        return null;
    }
}

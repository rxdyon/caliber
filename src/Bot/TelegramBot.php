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
use Relay\Domain\Contacts;
use Relay\Domain\Invites;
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
        $agent = Agents::byTelegram((int) $from['id']);
        if ($agent && preg_match('~^/(panel|me|stats|help)\b~', $text)) {
            self::agentPrivateCommand($agent, $text);
            return;
        }

        $contact = Contacts::resolve('telegram', (string) $from['id'], trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), $from['username'] ?? null, $from['language_code'] ?? null);
        $attachments = self::attachments($m);
        if ($text === '' && !$attachments) {
            Telegram::send($from['id'], Texts::get('unsupported', [], $contact['lang']));
            return;
        }
        CustomerBot::handle($contact, $text, null, $attachments);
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
                Settings::set('telegram.staff_forum', !empty($m['chat']['is_forum']) ? '1' : '0');
                Audit::log((int) $agent['id'], 'staff_chat_bound', (string) $chatId);
                self::replyTo($m, '✅ Эта группа теперь — пульт поддержки. ' . (!empty($m['chat']['is_forum']) ? 'Каждый тикет получит свою тему.' : 'Отвечайте реплаем на карточку тикета. Совет: включите «Темы» в настройках группы и снова отправьте /bind.'));
                return;
            }
            if ($agent) {
                self::groupCommand($m, $agent, $cmd, trim(substr($text, strlen(explode(' ', $text)[0]))));
            }
            return;
        }

        // Staff chat: replies to ticket messages go to the customer.
        if ($staffChat !== null && $chatId === $staffChat && $agent) {
            $ticket = StaffDesk::ticketFor($m);
            if (!$ticket || $text === '') {
                return;
            }
            $internal = str_starts_with($text, '//');
            $body = $internal ? ltrim(substr($text, 2)) : $text;
            Tickets::reply($ticket, $agent, $body, 'staff_chat', $internal);
            if (!$internal) {
                Telegram::call('setMessageReaction', ['chat_id' => $chatId, 'message_id' => $m['message_id'], 'reaction' => [['type' => 'emoji', 'emoji' => '👌']]]);
            }
        }
    }

    private static function groupCommand(array $m, array $agent, string $cmd, string $args): void
    {
        $chatId = (int) $m['chat']['id'];
        switch ($cmd) {
            case 'help':
                self::replyTo($m, self::helpText());
                return;
            case 'version':
                self::replyTo($m, 'Relay v' . APP_VERSION);
                return;
            case 'role':
                self::replyTo($m, '👤 ' . Telegram::escape($agent['name']) . ' · ' . Agents::ROLE_LABELS[$agent['role']]);
                return;
            case 'stats':
                $s = Stats::overview(7);
                self::replyTo($m, sprintf(
                    "<b>Сводка за 7 дней</b>\nОткрыто: %d · ждут клиента: %d · без исполнителя: %d\nСегодня новых: %d · закрыто за неделю: %d\nПервый ответ (медиана): %s · оценка: %s",
                    $s['open'], $s['pending'], $s['unassigned'], $s['today'], $s['closed_period'],
                    human_minutes($s['median_first_reply_min']), $s['rating'] ?? '—'
                ));
                return;
            case 'agents':
                $list = array_map(static fn($a) => ($a['is_active'] ? '•' : '◦') . ' ' . Telegram::escape($a['name']) . ' — ' . Agents::ROLE_LABELS[$a['role']] . " · {$a['replies']} отв.", Agents::all());
                self::replyTo($m, "<b>Команда</b>\n" . implode("\n", $list));
                return;
            case 'close':
                $ticket = StaffDesk::ticketFor($m) ?? ($args !== '' ? Tickets::findByPublicId(ltrim($args, '#')) : null);
                if (!$ticket) {
                    self::replyTo($m, 'Укажите тикет: /close ABC123 или ответьте этой командой в теме тикета.');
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

        if (!preg_match('/^(take|close|draft):(\d+)$/', $data, $mm)) {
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
                Tickets::assign($ticket, $agent);
                StaffDesk::mirror($ticket, '🙋 <b>' . Telegram::escape($agent['name']) . '</b> взял(а) тикет');
                $answer('Тикет ваш');
                return;
            case 'close':
                Tickets::close($ticket, $agent);
                $answer('Закрыт');
                return;
            case 'draft':
                $answer('Пишу черновик…');
                $history = array_map(
                    static fn($r) => ['role' => $r['author'] === 'contact' ? 'user' : 'assistant', 'content' => $r['body']],
                    array_filter(Tickets::messages((int) $ticket['id']), static fn($r) => !$r['is_internal'] && $r['author'] !== 'system')
                );
                $draft = Assistant::answer(array_values($history), 'draft');
                StaffDesk::mirror($ticket, $draft
                    ? "✨ <b>Черновик ИИ</b> — скопируйте, поправьте и отправьте реплаем:\n<code>" . Telegram::escape($draft) . '</code>'
                    : '✨ ИИ недоступен: включите его в панели → Настройки.');
                return;
        }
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
            . "<code>//текст</code> — внутренняя заметка, клиент её не увидит.\n"
            . "/close [ID] — закрыть тикет\n/stats — сводка\n/agents — команда\n/invite [agent|manager] [часы] — пригласить\n"
            . "/warn /mute /kick /ban /unban — модерация (реплаем или ID, время 30m/2h/1d)\n/bind — сделать группу пультом поддержки\n/role · /version";
    }

    private static function replyTo(array $m, string $html): void
    {
        $extra = ['reply_parameters' => ['message_id' => $m['message_id'], 'allow_sending_without_reply' => true]];
        if (!empty($m['message_thread_id']) && !empty($m['is_topic_message'])) {
            $extra['message_thread_id'] = $m['message_thread_id'];
        }
        Telegram::send($m['chat']['id'], $html, $extra);
    }

    private static function attachments(array $m): ?array
    {
        if (!empty($m['photo'])) {
            return [['type' => 'photo', 'file_id' => end($m['photo'])['file_id']]];
        }
        foreach (['document', 'video', 'voice', 'audio', 'sticker'] as $type) {
            if (!empty($m[$type])) {
                return [['type' => $type, 'file_id' => $m[$type]['file_id'], 'name' => $m[$type]['file_name'] ?? null]];
            }
        }
        return null;
    }
}

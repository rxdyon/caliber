<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\AI\Gemini;
use Relay\Channels\Telegram;
use Relay\Core\DB;
use Relay\Core\Settings;
use Relay\Domain\Agents;
use Relay\Domain\Contacts;
use Relay\Domain\Macros;
use Relay\Domain\Stats;
use Relay\Domain\Tickets;

/**
 * System chat manager — an AI teammate that lives only in the staff group.
 *
 * Wakes up when an agent mentions the bot, replies to it, or writes "/ask …" / "Релей, …".
 * Inside a ticket topic it knows that ticket (summary, next step, which template fits, a draft);
 * in the general chat it knows the queue, the team, the templates and the knowledge base.
 * Customers never reach it: TelegramBot routes only staff-group messages from active agents here.
 */
final class StaffAssistant
{
    public static function wants(array $m, string $text): bool
    {
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        if ($bot !== '' && stripos($text, '@' . $bot) !== false) {
            return true;
        }
        if (preg_match('~^(/ask\b|/ai\b|релей[,!:\s]|relay[,!:\s]|менеджер[,!:\s])~iu', $text)) {
            return true;
        }
        $replyFrom = $m['reply_to_message']['from'] ?? null;
        return $replyFrom && ($replyFrom['is_bot'] ?? false) && $bot !== '' && strcasecmp((string) ($replyFrom['username'] ?? ''), $bot) === 0
            && str_starts_with((string) ($m['reply_to_message']['text'] ?? ''), '🧭');
    }

    public static function strip(string $text): string
    {
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        $text = preg_replace('~^(/ask|/ai)(@\w+)?\s*~iu', '', $text);
        $text = preg_replace('~^(релей|relay|менеджер)[,!:\s]+~iu', '', (string) $text);
        if ($bot !== '') {
            $text = str_ireplace('@' . $bot, '', (string) $text);
        }
        return trim((string) $text);
    }

    /** Background job: build context, ask the model, answer in the same thread. */
    public static function run(array $p): void
    {
        $agent = Agents::find((int) $p['agent_id']);
        if (!$agent) {
            return;
        }
        $ticket = !empty($p['ticket_id']) ? Tickets::find((int) $p['ticket_id']) : null;
        $question = trim((string) $p['question']);
        $answer = self::quick($question, $ticket, $agent);
        if ($answer === null) {
            if (!Assistant::configured()) {
                $answer = 'ИИ не подключён: Панель → Настройки → ИИ (ключ Gemini или OpenAI-совместимый). Пока могу: «сводка», «очередь», «шаблоны», «кто в команде».';
            } else {
                $text = Assistant::answerWith(self::system($ticket, $agent), [['role' => 'user', 'content' => $question !== '' ? $question : 'Что мне сейчас сделать?']]);
                $answer = $text ?? 'Не получилось ответить: ' . (Assistant::$lastError ?? 'ИИ недоступен') . '. Попробуйте ещё раз через минуту.';
            }
        }
        $extra = ['reply_parameters' => ['message_id' => (int) $p['message_id'], 'allow_sending_without_reply' => true]];
        if (!empty($p['thread_id'])) {
            $extra['message_thread_id'] = (int) $p['thread_id'];
        }
        Telegram::send((int) $p['chat_id'], '🧭 ' . self::format($answer), $extra);
    }

    /** Instant answers that need no model: queue, summary, templates, team. */
    private static function quick(string $q, ?array $ticket, array $agent): ?string
    {
        $l = mb_strtolower($q);
        if ($q === '' && !$ticket) {
            return self::help();
        }
        if (preg_match('~^(помощь|help|что умеешь)~u', $l)) {
            return self::help();
        }
        if (preg_match('~^(очередь|queue|что в работе|открытые)~u', $l)) {
            return self::queue();
        }
        if (preg_match('~^(шаблоны|макросы|templates)~u', $l)) {
            $lines = [];
            foreach (Macros::grouped() as $cat => $list) {
                $lines[] = "\n" . $cat . ':';
                foreach ($list as $m) {
                    $lines[] = ($m['shortcut'] ? '!' . $m['shortcut'] : '—') . ' — ' . $m['title'];
                }
            }
            return 'Шаблоны (напишите !команду в теме тикета, чтобы отправить клиенту):' . implode("\n", $lines);
        }
        if (preg_match('~^(команда|кто в команде|сотрудники|team)~u', $l)) {
            return implode("\n", array_map(static fn($a) => Agents::tag($a) . ' ' . $a['name'] . ' — ' . Agents::ROLE_LABELS[$a['role']] . ", открытых: {$a['open_tickets']}", array_filter(Agents::all(), static fn($a) => $a['is_active'])));
        }
        if (preg_match('~^(сводка|статистика|stats)~u', $l)) {
            $s = Stats::overview(7);
            return sprintf("За 7 дней: открыто %d, ждут клиента %d, без исполнителя %d, сегодня новых %d, закрыто %d. Медиана первого ответа — %s, оценка — %s.",
                $s['open'], $s['pending'], $s['unassigned'], $s['today'], $s['closed_period'], human_minutes($s['median_first_reply_min']), $s['rating'] ?? '—');
        }
        if (preg_match('~#?([A-HJ-NP-Z2-9]{6})\b~u', $q, $mm) && preg_match('~^(найди|покажи|тикет|find)~u', $l)) {
            $t = Tickets::findByPublicId($mm[1]);
            return $t ? self::ticketCard($t) : 'Тикет #' . $mm[1] . ' не найден.';
        }
        return null;
    }

    private static function help(): string
    {
        return "Я — системный менеджер поддержки, работаю только в этой группе.\n"
            . "В общем чате: «очередь», «сводка», «шаблоны», «команда», «найди #ABC123» или любой вопрос по базе знаний.\n"
            . "В теме тикета: «кратко», «что ответить», «какой шаблон», «переведи», «проверь мой ответ: …».\n"
            . 'Зовите: @' . ltrim((string) Settings::get('telegram.bot_username', 'bot'), '@') . ', /ask или «Релей, …».';
    }

    private static function queue(): string
    {
        $rows = DB::all("SELECT t.*, a.name AS assignee FROM tickets t LEFT JOIN agents a ON a.id = t.assignee_id WHERE t.status = 'open' ORDER BY t.priority DESC, t.last_customer_at LIMIT 12");
        if (!$rows) {
            return 'Очередь пуста — все клиенты получили ответ.';
        }
        return "Ждут ответа команды:\n" . implode("\n", array_map(static fn($t) => sprintf(
            '#%s · %s · ждёт %s · %s',
            $t['public_id'], mb_substr($t['subject'], 0, 40),
            human_minutes((int) round((time() - strtotime($t['last_customer_at'] ?? $t['created_at'])) / 60)),
            $t['assignee'] ?: 'никто не взял'
        ), $rows));
    }

    private static function ticketCard(array $t): string
    {
        $c = Contacts::find((int) $t['contact_id']);
        return sprintf('#%s · %s · %s · %s · %s', $t['public_id'], Texts::get('status.' . $t['status']), Texts::get('category.' . $t['category']), $c ? $c['name'] . ' (' . $c['channel'] . ')' : '—', mb_substr($t['subject'], 0, 80));
    }

    private static function system(?array $ticket, array $agent): string
    {
        $brand = (string) Settings::get('brand.name', 'Relay');
        $s = Stats::overview(7);
        $macros = implode("\n", array_map(static fn($m) => '!' . $m['shortcut'] . ' — ' . $m['title'] . ($m['description'] ? ' (' . $m['description'] . ')' : ''), array_filter(Macros::all(), static fn($m) => $m['shortcut'])));
        $sys = "Ты — системный менеджер поддержки {$brand}, работаешь только во внутреннем чате команды. Собеседник — сотрудник {$agent['name']} " . Agents::tag($agent) . ', роль: ' . Agents::ROLE_LABELS[$agent['role']] . ".\n"
            . "Помогай работать быстрее: кратко, по делу, по-русски, без markdown (можно нумерованные строки «1) …»). Не придумывай факты о клиентах, оплатах и сроках — если данных нет, так и скажи.\n"
            . "Если подходит готовый шаблон — назови его команду (например !refund), сотрудник отправит её в теме тикета.\n"
            . "Правила: не проси у клиентов пароли, коды и данные карт; возвраты и блокировки согласует менеджер; запросы по персональным данным — шаблоны !pd_info / !pd_delete.\n"
            . "Очередь сейчас: открыто {$s['open']}, ждут клиента {$s['pending']}, без исполнителя {$s['unassigned']}.\n\nШаблоны:\n{$macros}";
        $kb = trim((string) Settings::get('ai.knowledge', ''));
        if ($kb !== '') {
            $sys .= "\n\nБаза знаний:\n" . mb_substr($kb, 0, 8000);
        }
        if ($ticket) {
            $c = Contacts::find((int) $ticket['contact_id']);
            $msgs = array_slice(array_filter(Tickets::messages((int) $ticket['id']), static fn($r) => $r['author'] !== 'system'), -30);
            $log = implode("\n", array_map(static fn($r) => ($r['author'] === 'contact' ? 'Клиент' : ($r['is_internal'] ? 'Заметка ' : 'Оператор ') . ($r['agent_name'] ?? '')) . ': ' . mb_substr($r['body'], 0, 600), $msgs));
            $sys .= "\n\nСейчас вопрос задан в теме тикета " . self::ticketCard($ticket) . ($c ? ", язык клиента: {$c['lang']}" : '') . ".\nПереписка:\n" . $log;
        }
        return $sys;
    }

    private static function format(string $answer): string
    {
        $t = Telegram::escape($answer);
        return (string) preg_replace('~(?<![\w/])!([a-z0-9_]+)~u', '<code>!$1</code>', $t);
    }
}

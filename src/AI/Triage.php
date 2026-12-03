<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Channels\Telegram;
use Relay\Core\DB;
use Relay\Core\Settings;
use Relay\Domain\Desk;
use Relay\Domain\Tickets;

/**
 * AI triage of a new ticket, in the background right after it is created: one-line summary for the team,
 * customer mood (-2 angry … +2 happy), up to three tags and an urgency flag that raises the priority.
 * GigaChat answers in ~0.3 s, so the summary lands in the staff topic a moment after the ticket itself.
 * Without AI a keyword fallback still catches obviously angry / urgent messages.
 */
final class Triage
{
    public const MOODS = [-2 => '😡', -1 => '😕', 0 => '😐', 1 => '🙂', 2 => '😊'];

    private const PROMPT = <<<TXT
Ты — диспетчер службы поддержки. Прочитай обращение клиента и верни ТОЛЬКО JSON без пояснений:
{"summary":"суть в 6–14 словах, по-русски, без имени клиента","mood":-2..2,"urgent":true|false,"tags":["до 3 коротких тегов в нижнем регистре"]}
mood: -2 злится/угрожает, -1 недоволен, 0 нейтрально, 1 вежливо, 2 доволен. urgent: деньги списаны без доступа, утечка данных, всё сломалось у многих, угрозы, сроки «сегодня».
TXT;

    public static function enabled(): bool
    {
        return Settings::bool('ai.triage', true);
    }

    /** Runs triage for a ticket and stores the result. Returns the stored fields or null. */
    public static function run(int $ticketId): ?array
    {
        $ticket = Tickets::find($ticketId);
        if (!$ticket || $ticket['ai_summary'] !== null) {
            return null;
        }
        $text = (string) DB::val("SELECT GROUP_CONCAT(body ORDER BY id SEPARATOR '\n') FROM messages WHERE ticket_id = ? AND author = 'contact'", [$ticketId]);
        $text = mb_substr(trim($text), 0, 1500);
        if ($text === '') {
            return null;
        }
        $res = Assistant::configured() && Assistant::enabled() ? self::ask($text) : null;
        $res ??= self::heuristic($text);
        $fields = [
            'ai_summary' => mb_substr($res['summary'], 0, 300),
            'sentiment'  => $res['mood'],
            'ai_tags'    => $res['tags'] ? mb_substr(implode(',', $res['tags']), 0, 160) : null,
        ];
        if ($res['urgent'] || $res['mood'] <= -2) {
            $fields['priority'] = max((int) $ticket['priority'], 1);
        }
        DB::update('tickets', $fields, 'id = ?', [$ticketId]);
        $ticket = array_merge($ticket, $fields);
        $line = '🧠 <b>Суть:</b> ' . Telegram::escape($fields['ai_summary']) . ' · ' . self::MOODS[$res['mood']]
            . ($res['tags'] ? ' · ' . implode(' ', array_map(static fn($t) => '#' . preg_replace('/\s+/u', '_', $t), $res['tags'])) : '')
            . ($res['urgent'] ? ' · <b>🔥 срочно</b>' : '');
        Desk::mirror($ticket, $line, false, 'system');
        return $fields;
    }

    private static function ask(string $text): ?array
    {
        $raw = Assistant::answerWith(self::PROMPT, [['role' => 'user', 'content' => $text]]);
        if ($raw === null || !preg_match('/\{.*\}/su', $raw, $m)) {
            return null;
        }
        $j = json_decode($m[0], true);
        if (!is_array($j) || !is_string($j['summary'] ?? null) || trim($j['summary']) === '') {
            return null;
        }
        $tags = array_values(array_filter(array_map(static fn($t) => mb_strtolower(trim((string) $t, " #\t")), (array) ($j['tags'] ?? []))));
        return [
            'summary' => trim(strip_tags($j['summary'])),
            'mood'    => max(-2, min(2, (int) ($j['mood'] ?? 0))),
            'urgent'  => (bool) ($j['urgent'] ?? false),
            'tags'    => array_slice(array_map(static fn($t) => mb_substr($t, 0, 24), $tags), 0, 3),
        ];
    }

    /** Keyword fallback when no AI provider is available. */
    public static function heuristic(string $text): array
    {
        $low = mb_strtolower($text);
        $angry = preg_match('/(верните|мошенни|обман|суд|роспотреб|ужас|позор|кошмар|!!!|безобраз)/u', $low);
        $urgent = preg_match('/(списал|списали|двойн|не приш|срочно|утечк|взлом|не работает вообще|всё упало|все упало)/u', $low);
        $polite = preg_match('/(спасибо|пожалуйста|добр(ый|ого)|здравствуйте)/u', $low);
        $first = preg_split('/(?<=[.!?])\s+/u', trim($text))[0] ?? $text;
        return [
            'summary' => mb_strimwidth(trim($first), 0, 110, '…'),
            'mood'    => $angry ? -2 : ($urgent ? -1 : ($polite ? 1 : 0)),
            'urgent'  => (bool) $urgent,
            'tags'    => [],
        ];
    }
}

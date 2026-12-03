<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\Core\DB;
use Relay\Core\RateLimit;
use Relay\Domain\Contacts;
use Relay\Domain\Delivery;
use Relay\Domain\Tickets;

/**
 * Customer conversation logic shared by Telegram, VK and the web widget.
 * The channel adapters only translate updates into handle() calls.
 */
final class CustomerBot
{
    private const CATEGORY_BY_BUTTON = ['support' => 'question', 'bug' => 'bug', 'complaint' => 'complaint'];

    /**
     * @param string|null $command button key (support, ai, bug, ...) or 'start'
     * @param array|null $attachments [['type' => 'photo', 'file_id' => ...], ...]
     */
    public static function handle(array $contact, string $text, ?string $command = null, ?array $attachments = null): void
    {
        $text = trim($text);
        $command ??= $text !== '' ? Texts::buttonKey($text) : null;
        if ($command === null && preg_match('~^/start\b~', $text)) {
            $command = 'start';
        }

        if (Contacts::isBanned($contact)) {
            self::say($contact, Texts::get('banned', ['until' => date('d.m H:i', strtotime($contact['banned_until']))], $contact['lang']));
            return;
        }
        if (!RateLimit::hit('contact:' . $contact['id'], 20, 60)) {
            if (RateLimit::hit('contact-warned:' . $contact['id'], 1, 60)) {
                self::say($contact, Texts::get('flood', ['sec' => RateLimit::retryIn('contact:' . $contact['id'])], $contact['lang']));
            }
            return;
        }

        switch ($command) {
            case 'start':
                Contacts::update((int) $contact['id'], ['awaiting' => null, 'mode' => 'human']);
                self::say($contact, Texts::get('welcome', ['name' => htmlspecialchars($contact['name'])], $contact['lang']), Keyboards::main($contact));
                return;
            case 'support':
            case 'bug':
            case 'complaint':
                Contacts::update((int) $contact['id'], ['awaiting' => self::CATEGORY_BY_BUTTON[$command], 'mode' => 'human']);
                $key = $command === 'support' ? 'ask.question' : 'ask.' . $command;
                self::say($contact, Texts::get($key, [], $contact['lang']), Keyboards::cancel($contact));
                return;
            case 'cancel':
                Contacts::update((int) $contact['id'], ['awaiting' => null]);
                self::say($contact, Texts::get('cancelled', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'lang':
                $contact['lang'] = $contact['lang'] === 'ru' ? 'en' : 'ru';
                Contacts::update((int) $contact['id'], ['lang' => $contact['lang']]);
                self::say($contact, Texts::get('lang.changed', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'tickets':
                self::listTickets($contact);
                return;
            case 'ai':
                if (Assistant::enabled()) {
                    Contacts::update((int) $contact['id'], ['mode' => 'ai', 'awaiting' => null]);
                    self::say($contact, Texts::get('ai.on', [], $contact['lang']), Keyboards::ai($contact));
                    return;
                }
                break;
            case 'exit':
                Contacts::update((int) $contact['id'], ['mode' => 'human']);
                self::say($contact, Texts::get('ai.off', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'human':
                self::escalate($contact);
                return;
        }

        if ($text === '' && !$attachments) {
            return;
        }
        $body = $text !== '' ? $text : Texts::get('attachment', ['type' => $attachments[0]['type'] ?? 'file'], 'ru');

        if ($contact['mode'] === 'ai' && Assistant::enabled() && !self::activeTicket($contact)) {
            self::answerWithAi($contact, $body);
            return;
        }

        $ticket = self::activeTicket($contact);
        if ($ticket) {
            Tickets::addCustomerMessage($ticket, $contact, $body, $contact['channel'], $attachments);
            return;
        }
        $category = $contact['awaiting'] ?: 'question';
        Contacts::update((int) $contact['id'], ['awaiting' => null]);
        $ticket = Tickets::create($contact, $category, $body, $contact['channel'], $attachments);
        self::say($contact, Texts::get('ticket.created', ['id' => $ticket['public_id']], $contact['lang']), Keyboards::main($contact));
    }

    public static function rate(array $contact, int $ticketId, int $score): void
    {
        $ticket = Tickets::find($ticketId);
        if ($ticket && (int) $ticket['contact_id'] === (int) $contact['id'] && Tickets::rate($ticket, $score)) {
            self::say($contact, Texts::get('rated', [], $contact['lang']));
        }
    }

    private static function activeTicket(array $contact): ?array
    {
        return Tickets::activeFor((int) $contact['id']);
    }

    private static function answerWithAi(array $contact, string $question): void
    {
        DB::insert('ai_turns', ['contact_id' => $contact['id'], 'role' => 'user', 'content' => $question]);
        $history = array_map(
            static fn($r) => ['role' => $r['role'], 'content' => $r['content']],
            array_reverse(DB::all('SELECT role, content FROM ai_turns WHERE contact_id = ? ORDER BY id DESC LIMIT 12', [$contact['id']]))
        );
        $answer = Assistant::answer($history);
        if ($answer === null) {
            self::say($contact, Texts::get('ai.unavailable', [], $contact['lang']));
            self::escalate($contact);
            return;
        }
        DB::insert('ai_turns', ['contact_id' => $contact['id'], 'role' => 'assistant', 'content' => $answer]);
        self::say($contact, htmlspecialchars($answer, ENT_NOQUOTES), Keyboards::ai($contact));
    }

    /** Hands the AI conversation over to a human: a new ticket with the transcript. */
    private static function escalate(array $contact): void
    {
        Contacts::update((int) $contact['id'], ['mode' => 'human', 'awaiting' => null]);
        $turns = DB::all('SELECT role, content FROM ai_turns WHERE contact_id = ? AND created_at > NOW() - INTERVAL 1 DAY ORDER BY id DESC LIMIT 10', [$contact['id']]);
        $transcript = implode("\n", array_map(
            static fn($r) => ($r['role'] === 'user' ? '👤 ' : '🤖 ') . mb_substr($r['content'], 0, 400),
            array_reverse($turns)
        ));
        $ticket = self::activeTicket($contact);
        $body = $transcript !== '' ? "Клиент просит оператора. Разговор с ИИ:\n" . $transcript : 'Клиент просит оператора.';
        if ($ticket) {
            Tickets::addCustomerMessage($ticket, $contact, $body, $contact['channel']);
        } else {
            $ticket = Tickets::create($contact, 'ai', $body, $contact['channel']);
        }
        DB::q('DELETE FROM ai_turns WHERE contact_id = ?', [$contact['id']]);
        self::say($contact, Texts::get('ai.escalated', ['id' => $ticket['public_id']], $contact['lang']), Keyboards::main($contact));
    }

    private static function listTickets(array $contact): void
    {
        $rows = DB::all('SELECT public_id, status, subject FROM tickets WHERE contact_id = ? ORDER BY id DESC LIMIT 5', [$contact['id']]);
        if (!$rows) {
            self::say($contact, Texts::get('ticket.none', [], $contact['lang']), Keyboards::main($contact));
            return;
        }
        $list = implode("\n", array_map(static fn($r) => sprintf(
            '%s <b>#%s</b> · %s — %s',
            ['open' => '🟢', 'pending' => '🟡', 'closed' => '⚪'][$r['status']],
            $r['public_id'],
            Texts::get('status.' . $r['status'], [], $contact['lang']),
            htmlspecialchars(mb_substr($r['subject'], 0, 60), ENT_NOQUOTES)
        ), $rows));
        self::say($contact, Texts::get('ticket.list', ['list' => $list], $contact['lang']), Keyboards::main($contact));
    }

    private static function say(array $contact, string $html, array $buttons = []): void
    {
        if ($contact['channel'] === 'web') {
            WebChat::systemNote($contact, $html);
            return;
        }
        Delivery::toContact($contact, $html, $buttons);
    }
}

<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\AI\Voice;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Jobs;
use Relay\Core\RateLimit;
use Relay\Domain\Consent;
use Relay\Domain\Contacts;
use Relay\Domain\Delivery;
use Relay\Domain\Tickets;

/**
 * Customer conversation logic shared by Telegram, VK and the web widget.
 * The channel adapters only translate updates into handle() calls.
 *
 * Speed: everything here is a few indexed queries plus at most one API call. Slow work — AI answers,
 * voice synthesis, transcription, file uploads — is pushed to background jobs.
 */
final class CustomerBot
{
    private const CATEGORY_BY_BUTTON = ['support' => 'question', 'bug' => 'bug', 'complaint' => 'complaint'];

    /**
     * @param string|null $command button key (support, ai, bug, ...) or 'start'
     * @param array|null $attachments see Delivery for the format
     */
    public static function handle(array $contact, string $text, ?string $command = null, ?array $attachments = null): void
    {
        $text = trim($text);
        $command ??= $text !== '' ? Texts::buttonKey($text) : null;
        if ($command === null && preg_match('~^/(start|terms|revoke|tickets|help|status|end|stop|close|ai|operator|human)\b~i', $text, $mm)) {
            $command = ['stop' => 'end', 'close' => 'end', 'operator' => 'human'][strtolower($mm[1])] ?? strtolower($mm[1]);
        }
        if ($command === null && in_array(mb_strtolower(rtrim($text, '.!')), ['завершить', 'завершить диалог', 'закрыть диалог', 'стоп', 'end'], true)) {
            $command = 'end';
        }
        if ($command === null && in_array(mb_strtolower($text), ['документы', 'согласие', 'политика', 'оферта'], true)) {
            $command = 'terms';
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
                if ($contact['channel'] !== 'web') {
                    Screens::show($contact);
                }
                return;
            case 'help':
                self::say($contact, Texts::get('help.user', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'end':
                if ($t = self::activeTicket($contact)) {
                    Tickets::endByCustomer($t, $contact);
                    return;
                }
                Contacts::update((int) $contact['id'], ['mode' => 'human', 'awaiting' => null]);
                self::say($contact, Texts::get($contact['mode'] === 'ai' ? 'ai.off' : 'dialog.none', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'status':
                self::status($contact);
                return;
            case 'menu':
                Contacts::update((int) $contact['id'], ['awaiting' => null, 'mode' => 'human']);
                $contact['channel'] !== 'web' ? Screens::show($contact) : self::say($contact, Texts::get('ask.question', [], $contact['lang']));
                return;
            case 'terms':
                self::terms($contact);
                return;
            case 'consent':
                self::accept($contact, 'button');
                return;
            case 'revoke':
                Consent::revoke($contact);
                self::say($contact, Texts::get('consent.revoked', [], $contact['lang']), Keyboards::main($contact));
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
                self::say($contact, Texts::get('ai.unavailable.short', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'exit':
                Contacts::update((int) $contact['id'], ['mode' => 'human']);
                self::say($contact, Texts::get('ai.off', [], $contact['lang']), Keyboards::main($contact));
                return;
            case 'human':
                if (!Consent::has($contact)) {
                    self::askConsent($contact, '', null);
                    return;
                }
                self::escalate($contact);
                return;
        }

        if ($text === '' && !$attachments) {
            return;
        }

        // 152-FZ: no ticket and no AI processing before the customer accepts the consent document.
        if (!Consent::has($contact)) {
            self::askConsent($contact, $text, $attachments);
            return;
        }

        $isVoice = !$text && $attachments && in_array($attachments[0]['type'] ?? '', ['voice', 'video_note'], true);
        $body = $text !== '' ? $text : Texts::get('attachment', ['type' => Texts::get('att.' . ($attachments[0]['type'] ?? 'file'), [], 'ru')], 'ru');

        if ($contact['mode'] === 'ai' && Assistant::enabled() && !self::activeTicket($contact)) {
            self::typing($contact);
            Jobs::push('ai_answer', ['contact_id' => (int) $contact['id'], 'text' => $isVoice ? null : $body, 'voice' => $isVoice ? $attachments[0] : null]);
            return;
        }

        $ticket = self::activeTicket($contact);
        if ($ticket) {
            $ticket = Tickets::addCustomerMessage($ticket, $contact, $body, $contact['channel'], $attachments);
        } else {
            $category = $contact['awaiting'] ?: 'question';
            Contacts::update((int) $contact['id'], ['awaiting' => null]);
            $ticket = Tickets::create($contact, $category, $body, $contact['channel'], $attachments);
            $html = Texts::get('ticket.created', ['id' => $ticket['public_id'], 'hours' => (string) \Relay\Core\Settings::get('support.hours', '')], $contact['lang']);
            if ($contact['channel'] !== 'web' && \Relay\Render\Cards::enabled()) {
                Jobs::push('card', ['contact_id' => (int) $contact['id'], 'kind' => 'ticket', 'ticket_id' => (int) $ticket['id'], 'html' => $html]);
            } else {
                self::say($contact, $html, Keyboards::main($contact));
            }
        }
        if ($isVoice) {
            Jobs::push('transcribe', ['ticket_id' => (int) $ticket['id'], 'media' => $attachments[0]]);
        }
    }

    public static function rate(array $contact, int $ticketId, int $score): void
    {
        $ticket = Tickets::find($ticketId);
        if ($ticket && (int) $ticket['contact_id'] === (int) $contact['id'] && Tickets::rate($ticket, $score)) {
            $fx = $contact['channel'] === 'telegram' ? ['telegram' => Telegram::effect($score >= 4 ? 'heart' : 'like', $contact['external_id'])] : [];
            self::say($contact, Texts::get('rated', [], $contact['lang']), $fx);
        }
    }

    /** The customer accepted the consent document: log it and continue with the held message. */
    public static function accept(array $contact, string $evidence, ?string $ip = null, ?string $ua = null): array
    {
        $contact = Consent::give($contact, $evidence, $ip, $ua);
        $pendingText = (string) ($contact['pending_text'] ?? '');
        $pendingAtt = $contact['pending_attachments'] ? json_decode((string) $contact['pending_attachments'], true) : null;
        Contacts::update((int) $contact['id'], ['pending_text' => null, 'pending_attachments' => null]);
        $contact['pending_text'] = $contact['pending_attachments'] = null;
        if ($pendingText === '' && !$pendingAtt) {
            self::say($contact, Texts::get('consent.thanks', [], $contact['lang']), Keyboards::main($contact));
            return $contact;
        }
        self::handle($contact, $pendingText, null, $pendingAtt);
        return $contact;
    }

    private static function askConsent(array $contact, string $text, ?array $attachments): void
    {
        if ($text !== '' || $attachments) {
            Contacts::update((int) $contact['id'], [
                'pending_text'        => mb_substr($text, 0, 8000) ?: null,
                'pending_attachments' => $attachments ? json_encode($attachments, JSON_UNESCAPED_UNICODE) : null,
            ]);
        }
        $l = Consent::links();
        self::say($contact, Texts::get('consent.ask', ['consent' => $l['consent'], 'privacy' => $l['privacy']], $contact['lang']), Keyboards::consent($contact));
    }

    private static function terms(array $contact): void
    {
        $l = Consent::links();
        $c = Consent::lastFor((int) $contact['id']);
        $state = Consent::has($contact) && $c
            ? Texts::get('consent.state.on', ['date' => date('d.m.Y H:i', strtotime($c['created_at']))], $contact['lang'])
            : Texts::get('consent.state.off', [], $contact['lang']);
        self::say($contact, Texts::get('terms', $l + ['state' => $state], $contact['lang']), Consent::has($contact) ? Keyboards::main($contact) : Keyboards::consent($contact));
    }

    private static function activeTicket(array $contact): ?array
    {
        return Tickets::activeFor((int) $contact['id']);
    }

    /** Background job: AI answer (optionally for a voice question) with an optional voice reply. */
    public static function aiJob(array $contact, ?string $question, ?array $voice): void
    {
        $spoken = false;
        if ($voice !== null) {
            $question = Background::transcribeMedia($voice);
            $spoken = true;
            if ($question === null) {
                self::say($contact, Texts::get('ai.voice_failed', [], $contact['lang']), Keyboards::ai($contact));
                return;
            }
        }
        DB::insert('ai_turns', ['contact_id' => $contact['id'], 'role' => 'user', 'content' => (string) $question]);
        $history = array_map(
            static fn($r) => ['role' => $r['role'], 'content' => $r['content']],
            array_reverse(DB::all('SELECT role, content FROM ai_turns WHERE contact_id = ? ORDER BY id DESC LIMIT 12', [$contact['id']]))
        );
        $answer = self::streamed($contact, $history);
        if ($answer === null) {
            self::say($contact, Texts::get('ai.unavailable', [], $contact['lang']));
            self::escalate($contact);
            return;
        }
        $turn = DB::insert('ai_turns', ['contact_id' => $contact['id'], 'role' => 'assistant', 'content' => $answer]);
        $html = htmlspecialchars($answer, ENT_NOQUOTES);
        $buttons = Keyboards::ai($contact);
        if (Voice::enabled() && $contact['channel'] === 'telegram') {
            // reply keyboard stays from the previous message; the inline button offers the voice version
            $buttons = ['telegram' => Telegram::inlineKeyboard([[['text' => Texts::get('btn.listen', [], $contact['lang']), 'callback_data' => 'voice:' . $turn]]])];
        }
        self::say($contact, $html, $buttons);
        if ($spoken && Voice::enabled() && \Relay\Core\Settings::bool('voice.auto', true)) {
            Voice::sendTo($contact, $answer); // asked by voice → answered by voice too
        }
    }

    /**
     * Telegram: the answer is typed live in a draft bubble (sendMessageDraft) while the model streams,
     * then the final message replaces it. Other channels get the whole answer at once.
     */
    private static function streamed(array $contact, array $history): ?string
    {
        if ($contact['channel'] !== 'telegram' || !\Relay\Core\Settings::bool('ai.stream', true)) {
            return Assistant::answer($history);
        }
        $draft = random_int(1, 2_000_000_000);
        $buf = '';
        $last = 0.0;
        Assistant::$onDelta = static function (string $delta) use ($contact, $draft, &$buf, &$last): void {
            $buf .= $delta;
            $now = microtime(true);
            if ($now - $last < 0.35 || mb_strlen($buf) < 12) {
                return;
            }
            $last = $now;
            Telegram::call('sendMessageDraft', ['chat_id' => $contact['external_id'], 'draft_id' => $draft, 'text' => mb_substr(Assistant::clean($buf), 0, 4000) . ' ▍'], 3);
        };
        try {
            return Assistant::answer($history);
        } finally {
            Assistant::$onDelta = null;
        }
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

    private static function status(array $contact): void
    {
        $t = self::activeTicket($contact);
        if (!$t) {
            self::say($contact, Texts::get('dialog.none', [], $contact['lang']), Keyboards::main($contact));
            return;
        }
        $l = $contact['lang'];
        $lead = $t['assignee_id'] ? \Relay\Domain\Agents::find((int) $t['assignee_id']) : null;
        $ahead = $lead ? 0 : (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open' AND assignee_id IS NULL AND id < ?", [$t['id']]);
        self::say($contact, Texts::get('dialog.status', [
            'id'     => $t['public_id'],
            'status' => Texts::get('status.' . $t['status'], [], $l),
            'who'    => $lead ? Texts::get('dialog.who', ['agent' => htmlspecialchars(\Relay\Domain\Agents::publicName($lead))], $l) : Texts::get('dialog.nobody', [], $l),
            'queue'  => $ahead > 0 ? Texts::get('dialog.queue', ['n' => $ahead], $l) : '',
        ], $l), Keyboards::main($contact));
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

    private static function typing(array $contact): void
    {
        if ($contact['channel'] === 'telegram') {
            Telegram::call('sendChatAction', ['chat_id' => $contact['external_id'], 'action' => 'typing'], 5);
        } elseif ($contact['channel'] === 'vk') {
            Vk::call('messages.setActivity', ['peer_id' => $contact['external_id'], 'type' => 'typing']);
        }
    }

    public static function say(array $contact, string $html, array $buttons = []): void
    {
        if ($contact['channel'] === 'web') {
            WebChat::systemNote($contact, $html);
            return;
        }
        Delivery::toContact($contact, $html, $buttons);
    }
}

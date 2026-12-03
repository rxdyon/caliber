<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\AI\Gemini;
use Relay\AI\Voice;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Http;
use Relay\Core\Jobs;
use Relay\Domain\Contacts;
use Relay\Domain\Desk;
use Relay\Domain\Tickets;

/** Handlers for background jobs (see Core\Jobs). Each one is idempotent enough to be retried. */
final class Background
{
    public static function register(): void
    {
        Jobs::on('ai_answer', static function (array $p): void {
            $contact = Contacts::find((int) $p['contact_id']);
            if ($contact) {
                CustomerBot::aiJob($contact, $p['text'] ?? null, $p['voice'] ?? null);
            }
        });

        Jobs::on('voice', static function (array $p): void {
            $contact = Contacts::find((int) $p['contact_id']);
            $turn = DB::row('SELECT * FROM ai_turns WHERE id = ? AND contact_id = ?', [(int) $p['turn_id'], (int) $p['contact_id']]);
            if ($contact && $turn && !Voice::sendTo($contact, $turn['content'])) {
                CustomerBot::say($contact, Texts::get('voice.failed', [], $contact['lang']));
            }
        });

        Jobs::on('chat_delete', static fn(array $p) => \Relay\Domain\Cleanup::delete((int) $p['chat'], (array) $p['ids']));
        Jobs::on('chat_clean', static function (array $p) {
            $chat = (int) $p['chat'];
            $res = \Relay\Domain\Cleanup::global($chat, (int) ($p['hours'] ?? 0), $p['agent'] ?? null);
            if (!empty($p['silent'])) {
                return;
            }
            $text = \Relay\Domain\Cleanup::report($res);
            if (\Relay\Domain\Cleanup::isVk($chat)) {
                $mid = \Relay\Domain\VkDesk::send($text);
            } else {
                $mid = \Relay\Channels\Telegram::send($chat, $text, !empty($p['thread']) && \Relay\Domain\StaffDesk::isForum() ? ['message_thread_id' => (int) $p['thread']] : []);
                $mid ??= \Relay\Channels\Telegram::send($chat, $text);
            }
            !empty($p['report']) && \Relay\Domain\Cleanup::delete($chat, [(int) $p['report']]);
            if ($mid) {
                \Relay\Domain\Cleanup::track($chat, $mid);
                \Relay\Domain\Cleanup::ephemeral($chat, [$mid]);
            }
        });

        Jobs::on('triage', static fn(array $p) => \Relay\AI\Triage::run((int) $p['ticket_id']));

        Jobs::on('vk_gif', static fn(array $p) => \Relay\Render\Cards::vkGif($p));

        Jobs::on('cards_warm', static fn() => \Relay\Render\Cards::warm());

        Jobs::on('card_anim', static function (array $p): void {
            \Relay\Render\Cards::renderAnim((array) $p['spec']);
        });

        Jobs::on('voice_text', static function (array $p): void {
            $contact = Contacts::find((int) $p['contact_id']);
            if ($contact && trim((string) $p['text']) !== '' && !Voice::sendTo($contact, (string) $p['text'])) {
                CustomerBot::say($contact, Texts::get('voice.failed', [], $contact['lang']));
            }
        });

        // Synthesises ready answers ahead of time so "Послушать" is instant. Runs in idle time, one phrase per job.
        Jobs::on('voice_warm', static function (array $p): void {
            if (!Voice::enabled()) {
                return;
            }
            $texts = [];
            foreach (\Relay\Core\DB::all("SELECT body, body_en FROM flow_nodes WHERE is_active = 1 AND kind = 'answer'") as $r) {
                $texts[] = (string) $r['body'];
                $r['body_en'] && $texts[] = (string) $r['body_en'];
            }
            foreach (array_filter($texts) as $t) {
                Voice::synth($t);
            }
        });

        Jobs::on('transcribe', static function (array $p): void {
            $ticket = Tickets::find((int) $p['ticket_id']);
            $text = $ticket ? self::transcribeMedia($p['media']) : null;
            if ($text === null) {
                return;
            }
            Tickets::insertMessage((int) $ticket['id'], 'system', '🎙 Расшифровка: ' . $text, 'system', null, null, true);
            Desk::mirror($ticket, '🎙 <b>Расшифровка голосового</b>' . "\n" . Telegram::escape($text));
        });

        Jobs::on('vk_media', static function (array $p): void {
            foreach ($p['media'] as $m) {
                $file = Telegram::download((string) $m['file_id']);
                if ($file === null) {
                    continue;
                }
                $name = $m['name'] ?? basename($file[1]);
                $att = Vk::uploadFor((int) $p['peer'], $m['type'] === 'photo' ? 'photo' : ($m['type'] === 'voice' ? 'voice' : 'doc'), $file[0], $name);
                if ($att) {
                    Vk::send((int) $p['peer'], '', null, $att);
                }
            }
        });

        // Picture cards for customers: rendered + uploaded here so the bot reply path stays instant.
        Jobs::on('card', static function (array $p): void {
            $contact = Contacts::find((int) $p['contact_id']);
            $ticket = isset($p['ticket_id']) ? Tickets::find((int) $p['ticket_id']) : null;
            if (!$contact || !$ticket) {
                return;
            }
            $l = $contact['lang'];
            $tone = ['payment' => 'amber', 'account' => 'sky', 'bug' => 'rose', 'complaint' => 'rose', 'idea' => 'mint', 'ai' => 'violet'][$ticket['category']] ?? 'green';
            $spec = [
                'kind' => 'ticket', 'tone' => $tone,
                'kicker' => Texts::get('card.ticket.kicker', [], $l),
                'big' => '#' . $ticket['public_id'],
                'title' => Texts::get('category.' . $ticket['category'], [], $l),
                'subtitle' => Texts::get('card.ticket.sub', [], $l),
                'chips' => array_values(array_filter([(string) \Relay\Core\Settings::get('support.hours', '') ?: null])),
            ];
            $kb = Keyboards::main($contact);
            $sent = false;
            if ($contact['channel'] === 'telegram') {
                $sent = \Relay\Render\Cards::sendTelegram($contact['external_id'], $spec, (string) $p['html'], ($kb['telegram'] ?? []) + Telegram::effect('like', $contact['external_id'])) !== null;
            } elseif ($contact['channel'] === 'vk') {
                $peer = (int) $contact['external_id'];
                $att = \Relay\Render\Cards::vkAttachment($peer, $spec, $swap);
                $mid = $att !== null ? Vk::send($peer, (string) $p['html'], $kb['vk'] ?? null, $att) : null;
                $sent = $mid !== null;
                $swap && $mid && \Relay\Render\Cards::vkSwapLater($peer, $mid, $spec, (string) $p['html'], $kb['vk'] ?? null);
            }
            if (!$sent) {
                CustomerBot::say($contact, (string) $p['html'], $kb);
            }
        });

        Jobs::on('staff_ai', static fn(array $p) => StaffAssistant::run($p));

        Jobs::on('draft', static function (array $p): void {
            $ticket = Tickets::find((int) $p['ticket_id']);
            if (!$ticket) {
                return;
            }
            $history = array_map(
                static fn($r) => ['role' => $r['author'] === 'contact' ? 'user' : 'assistant', 'content' => $r['body']],
                array_filter(Tickets::messages((int) $ticket['id']), static fn($r) => !$r['is_internal'] && $r['author'] !== 'system')
            );
            $draft = Assistant::answer(array_values($history), 'draft');
            $html = $draft
                ? "✨ <b>Черновик ИИ</b> — скопируйте, поправьте и отправьте реплаем:\n<code>" . Telegram::escape($draft) . '</code>'
                : '✨ ИИ недоступен: ' . Telegram::escape(Assistant::$lastError ?? 'включите его в панели → Настройки') . '.';
            match ($p['desk'] ?? '') {
                'vk'    => \Relay\Domain\VkDesk::mirror($ticket, $html),
                'tg'    => \Relay\Domain\StaffDesk::mirror($ticket, $html),
                default => Desk::mirror($ticket, $html),
            };
        });
    }

    /** Voice note (Telegram file_id or VK URL) → text. VK often provides its own transcript. */
    public static function transcribeMedia(array $m): ?string
    {
        if (!empty($m['text'])) {
            return (string) $m['text'];
        }
        if (!Gemini::enabled()) {
            return null;
        }
        $bytes = null;
        if (!empty($m['file_id'])) {
            $bytes = Telegram::download((string) $m['file_id'])[0] ?? null;
        } elseif (!empty($m['url'])) {
            $r = Http::get((string) $m['url'], 30);
            $bytes = $r['code'] === 200 ? $r['raw'] : null;
        }
        if ($bytes === null) {
            return null;
        }
        $mime = ($m['type'] ?? '') === 'video_note' ? 'video/mp4' : 'audio/ogg';
        return Gemini::transcribe($bytes, $mime);
    }
}

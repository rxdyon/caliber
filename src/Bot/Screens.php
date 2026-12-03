<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\AI\Assistant;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Settings;
use Relay\Domain\Contacts;
use Relay\Domain\Flow;
use Relay\Domain\Tickets;
use Relay\Render\Cards;

/**
 * Renders scenario screens. One screen = picture card + caption + buttons.
 * Telegram: the same message is edited (editMessageMedia) — screens change smoothly in place, the chat stays clean.
 * VK: callback buttons + messages.edit; falls back to a new message when editing is not possible.
 */
final class Screens
{
    /**
     * Shows a node. $edit = message to replace (Telegram message_id / VK conversation_message_id).
     */
    public static function show(array $contact, ?array $node = null, ?int $edit = null): void
    {
        $node ??= Flow::root();
        $lang = $contact['lang'];
        Flow::hit((int) $node['id'], 'views');
        Contacts::update((int) $contact['id'], ['flow_node' => (int) $node['id']]);
        $screen = self::build($contact, $node);
        self::deliver($contact, $screen, $edit);
    }

    /** Button presses: "f:<id>", "f:ok:<id>", "f:esc:<id>", "f:home". Returns a short toast text. */
    public static function press(array $contact, string $data, ?int $edit = null): string
    {
        $lang = $contact['lang'];
        if ($data === 'f:home') {
            Contacts::update((int) $contact['id'], ['awaiting' => null]);
            self::show($contact, null, $edit);
            return '';
        }
        if (preg_match('/^f:v:(\d+)$/', $data, $m)) {
            // usually pre-warmed, so the voice note goes out in one API call
            \Relay\Core\Jobs::push('voice_text', ['contact_id' => (int) $contact['id'], 'text' => Flow::body(Flow::find((int) $m[1]) ?? [], $lang)]);
            return '🔊';
        }
        if (preg_match('/^f:ok:(\d+)$/', $data, $m)) {
            Flow::hit((int) $m[1], 'helped');
            $node = Flow::find((int) $m[1]);
            $html = Texts::get('flow.helped', [], $lang);
            if ($contact['channel'] === 'telegram' && $edit) {
                // replace the buttons with a quiet "back to menu"
                Telegram::call('editMessageReplyMarkup', ['chat_id' => $contact['external_id'], 'message_id' => $edit, 'reply_markup' => ['inline_keyboard' => [[['text' => '🏠 ' . Texts::get('btn.menu', [], $lang), 'callback_data' => 'f:home']]]]]);
            }
            CustomerBot::say($contact, $html);
            return '👍';
        }
        if (preg_match('/^f:esc:(\d+)$/', $data, $m)) {
            $node = Flow::find((int) $m[1]);
            if (!$node) {
                return '';
            }
            Flow::hit((int) $node['id'], 'escalated');
            self::form($contact, $node, $edit, Texts::get('flow.escalate', [], $lang));
            return '';
        }
        if (!preg_match('/^f:(\d+)$/', $data, $m) || !($node = Flow::find((int) $m[1])) || !$node['is_active']) {
            self::show($contact, null, $edit);
            return '';
        }
        switch ($node['kind']) {
            case 'menu':
            case 'answer':
                Contacts::update((int) $contact['id'], ['awaiting' => null]);
                self::show($contact, $node, $edit);
                return '';
            case 'ticket':
                Flow::hit((int) $node['id'], 'views');
                self::form($contact, $node, $edit, Flow::body($node, $lang) ?: Texts::get('ask.question', [], $lang));
                return '';
            case 'ai':
                Flow::hit((int) $node['id'], 'views');
                CustomerBot::handle($contact, '', 'ai');
                return '🤖';
            case 'action':
                Flow::hit((int) $node['id'], 'views');
                $cmd = (string) $node['target'];
                CustomerBot::handle($contact, '', $cmd === 'human' ? 'support' : $cmd);
                return '';
        }
        return '';
    }

    /** Ticket form: remember the category and the scenario path; the next message becomes the ticket. */
    private static function form(array $contact, array $node, ?int $edit, string $prompt): void
    {
        $lang = $contact['lang'];
        $category = $node['category'] ?: 'question';
        Contacts::update((int) $contact['id'], [
            'awaiting'  => $category,
            'mode'      => 'human',
            'flow_node' => (int) $node['id'],
            'flow_path' => mb_substr(Flow::pathText($node, 'ru'), 0, 250),
        ]);
        $trail = self::crumbs($node, $lang);
        $html = $trail . '<b>' . Telegram::escape(Flow::label($node, $lang)) . "</b>\n\n" . self::html($prompt) . "\n\n" . Texts::get('flow.form_hint', [], $lang);
        $rows = [[['✖ ' . Texts::get('btn.cancel', [], $lang), 'f:' . ($node['parent_id'] ?: 'home'), 'negative']]];
        self::deliver($contact, [
            'html' => $html,
            'rows' => $rows,
            'card' => self::card($node, $lang, Texts::get('flow.card_form', [], $lang)),
        ], $edit);
    }

    private static function build(array $contact, array $node): array
    {
        $lang = $contact['lang'];
        $rows = [];
        $html = self::crumbs($node, $lang) . '<b>' . Telegram::escape(Flow::title($node, $lang)) . '</b>';
        $body = Flow::body($node, $lang);
        if ($body !== '') {
            $html .= "\n\n" . self::html($body);
        }
        if ($node['kind'] === 'menu') {
            if (!$node['parent_id'] && ($t = Tickets::activeFor((int) $contact['id']))) {
                $html .= "\n\n" . Texts::get('flow.active', ['id' => $t['public_id'], 'status' => Texts::get('status.' . $t['status'], [], $lang)], $lang);
            }
            $kids = array_values(array_filter(Flow::children((int) $node['id']), static fn($k) => $k['kind'] !== 'ai' || Assistant::enabled()));
            $pair = [];
            foreach ($kids as $k) {
                $label = Flow::label($k, $lang);
                $btn = $k['kind'] === 'link' && $k['target'] ? [$label, 'url:' . $k['target'], 'secondary'] : [$label, 'f:' . $k['id'], $k['kind'] === 'menu' ? 'primary' : 'secondary'];
                if (mb_strlen($label) > 20) {
                    if ($pair) {
                        $rows[] = $pair;
                        $pair = [];
                    }
                    $rows[] = [$btn];
                    continue;
                }
                $pair[] = $btn;
                if (count($pair) === 2) {
                    $rows[] = $pair;
                    $pair = [];
                }
            }
            if ($pair) {
                $rows[] = $pair;
            }
        } else {
            $rows[] = [['👍 ' . Texts::get('btn.helped', [], $lang), 'f:ok:' . $node['id'], 'positive'], ['💬 ' . Texts::get('btn.human', [], $lang), 'f:esc:' . $node['id'], 'primary']];
            if (\Relay\AI\Voice::enabled() && Flow::body($node, $lang) !== '') {
                $rows[] = [[Texts::get('btn.listen', [], $lang), 'f:v:' . $node['id'], 'secondary']];
            }
        }
        if ($node['parent_id']) {
            $nav = [['‹ ' . Texts::get('btn.back', [], $lang), 'f:' . $node['parent_id'], 'secondary']];
            $parent = Flow::find((int) $node['parent_id']);
            if ($parent && $parent['parent_id']) {
                $nav[] = ['🏠 ' . Texts::get('btn.menu', [], $lang), 'f:home', 'secondary'];
            }
            $rows[] = $nav;
        }
        return ['html' => $html, 'rows' => $rows, 'card' => self::card($node, $lang, self::subtitle($node, $lang))];
    }

    private static function subtitle(array $node, string $lang): string
    {
        return $node['kind'] === 'menu' && !$node['parent_id']
            ? Texts::get('flow.card_root', ['hours' => (string) Settings::get('support.hours', '')], $lang)
            : (string) strtok(strip_tags(str_replace("\n", ' ', Flow::body($node, $lang))), '.');
    }

    /** Every card the scenario can show — for warming the Telegram animations ahead of the first view. */
    public static function allCards(): array
    {
        $out = [];
        foreach (DB::all("SELECT * FROM flow_nodes WHERE is_active = 1 AND kind IN ('menu', 'answer', 'ticket') ORDER BY parent_id IS NOT NULL, sort") as $n) {
            foreach (array_filter(['ru', $n['title_en'] ? 'en' : null]) as $lang) {
                if ($n['kind'] !== 'ticket') {
                    $out[] = self::card($n, $lang, self::subtitle($n, $lang));
                }
                if ($n['kind'] !== 'menu') {
                    $out[] = self::card($n, $lang, Texts::get('flow.card_form', [], $lang));
                }
            }
        }
        return $out;
    }

    public static function card(array $node, string $lang, string $subtitle = ''): array
    {
        $trail = Flow::trail($node);
        $kicker = count($trail) > 1 ? Flow::title($trail[count($trail) - 2], $lang) : Texts::get('flow.kicker', [], $lang);
        $chips = [];
        if (!$node['parent_id']) {
            $chips = array_values(array_filter([Texts::get('flow.chip_humans', [], $lang), (string) Settings::get('support.hours', '') ?: null, Assistant::configured() ? Texts::get('flow.chip_ai', [], $lang) : null]));
        }
        return [
            'kind'     => 'screen',
            'tone'     => $node['tone'] ?: 'violet',
            'kicker'   => $kicker,
            'title'    => Flow::title($node, $lang),
            'subtitle' => mb_substr(trim($subtitle), 0, 120),
            'chips'    => $chips,
        ];
    }

    private static function crumbs(array $node, string $lang): string
    {
        $trail = Flow::trail($node);
        if (count($trail) < 3) { // one level deep: a lone «🏠» says nothing
            return '';
        }
        array_pop($trail);
        $names = array_map(static fn($n, $i) => $i === 0 ? '🏠' : Telegram::escape(Flow::title($n, $lang)), $trail, array_keys($trail));
        return '<i>' . implode(' › ', $names) . "</i>\n";
    }

    /** Body text from the editor: keeps b/i/u/s/a/code, escapes everything else. */
    public static function html(string $body): string
    {
        $safe = htmlspecialchars($body, ENT_NOQUOTES);
        return (string) preg_replace_callback('~&lt;(/?)(b|i|u|s|code)&gt;|&lt;a href="(https?://[^"\s]+)"&gt;|&lt;/a&gt;~i', static function ($m) {
            if (!empty($m[3])) {
                return '<a href="' . $m[3] . '">';
            }
            if (str_ends_with($m[0], '/a&gt;')) {
                return '</a>';
            }
            return '<' . $m[1] . strtolower($m[2]) . '>';
        }, $safe);
    }

    // ── channel delivery ────────────────────────────────────────────────

    private static function deliver(array $contact, array $screen, ?int $edit): void
    {
        match ($contact['channel']) {
            'telegram' => self::telegram($contact, $screen, $edit),
            'vk'       => self::vk($contact, $screen, $edit),
            default    => CustomerBot::say($contact, $screen['html']),
        };
    }

    public static function tgMarkup(array $rows): array
    {
        return ['inline_keyboard' => array_map(static fn($row) => array_map(static function ($b) {
            if (str_starts_with($b[1], 'url:')) {
                return ['text' => $b[0], 'url' => substr($b[1], 4)];
            }
            $btn = ['text' => $b[0], 'callback_data' => $b[1]];
            $style = ['positive' => 'success', 'negative' => 'danger', 'primary' => 'primary'][$b[2] ?? ''] ?? null;
            return $style ? $btn + ['style' => $style] : $btn;
        }, $row), $rows)];
    }

    private static function telegram(array $contact, array $screen, ?int $edit): void
    {
        $chat = $contact['external_id'];
        $markup = self::tgMarkup($screen['rows']);
        $cards = Cards::enabled();
        if ($edit) {
            $ok = $cards
                ? Cards::editTelegram($chat, $edit, $screen['card'], $screen['html'], $markup)
                : (Telegram::call('editMessageText', ['chat_id' => $chat, 'message_id' => $edit, 'text' => $screen['html'], 'parse_mode' => 'HTML', 'reply_markup' => $markup, 'link_preview_options' => ['is_disabled' => true]])['ok'] ?? false);
            if ($ok) {
                return;
            }
        }
        $mid = $cards ? Cards::sendTelegram($chat, $screen['card'], $screen['html'], ['reply_markup' => $markup]) : null;
        $mid ??= Telegram::send($chat, $screen['html'], ['reply_markup' => $markup]);
        if ($mid) {
            Contacts::update((int) $contact['id'], ['screen_msg_id' => $mid]);
        }
    }

    /** VK inline keyboard with callback buttons (max 10 buttons, 6 rows). */
    public static function vkKeyboard(array $rows): array
    {
        $out = [];
        $count = 0;
        foreach ($rows as $row) {
            $r = [];
            foreach ($row as $b) {
                if ($count >= 10) {
                    break 2;
                }
                $label = mb_substr((string) preg_replace('/^[‹✖]\s*/u', '', $b[0]), 0, 40);
                $r[] = str_starts_with($b[1], 'url:')
                    ? ['action' => ['type' => 'open_link', 'label' => $label, 'link' => substr($b[1], 4)]]
                    : ['action' => ['type' => 'callback', 'label' => $label, 'payload' => json_encode(['f' => $b[1]])], 'color' => $b[2] ?? 'secondary'];
                $count++;
            }
            if ($r) {
                $out[] = $r;
            }
            if (count($out) >= 6) {
                break;
            }
        }
        return ['inline' => true, 'buttons' => $out];
    }

    private static function vk(array $contact, array $screen, ?int $edit): void
    {
        $peer = (int) $contact['external_id'];
        $kb = self::vkKeyboard($screen['rows']);
        $swap = false;
        $att = Cards::enabled() ? Cards::vkAttachment($peer, $screen['card'], $swap) : null;
        if ($edit) {
            $res = Vk::call('messages.edit', array_filter([
                'peer_id' => $peer, 'conversation_message_id' => $edit, 'message' => Vk::plain($screen['html']),
                'keyboard' => json_encode($kb, JSON_UNESCAPED_UNICODE), 'attachment' => $att, 'dont_parse_links' => 1, 'keep_forward_messages' => 1,
            ], static fn($v) => $v !== null));
            if (isset($res['response'])) {
                $swap ? Cards::vkSwapLater($peer, $edit, $screen['card'], $screen['html'], $kb, true)
                      : \Relay\Core\Kv::set("vk.card.$peer.c$edit", Cards::hash($screen["card"]));
                return;
            }
        }
        $mid = Vk::send($peer, $screen['html'], $kb, $att);
        $swap && $mid && Cards::vkSwapLater($peer, $mid, $screen['card'], $screen['html'], $kb);
    }
}

<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Domain\Agents;
use Relay\Domain\Contacts;
use Relay\Domain\VkDesk;
use Relay\Domain\Tickets;

/** VK events (Bots Long Poll or Callback API): private messages from people to the community. */
final class VkBot
{
    public static function handle(array $event): void
    {
        $type = $event['type'] ?? '';
        if ($type === 'message_deny' || $type === 'message_allow') {
            $uid = (int) ($event['object']['user_id'] ?? 0);
            DB::q("UPDATE contacts SET is_blocked = ? WHERE channel = 'vk' AND external_id = ?", [$type === 'message_deny' ? 1 : 0, (string) $uid]);
            return;
        }
        if ($type === 'message_event') {
            self::event($event['object'] ?? []);
            return;
        }
        if ($type !== 'message_new') {
            return;
        }
        $msg = $event['object']['message'] ?? null;
        if ($msg && (int) ($msg['peer_id'] ?? 0) > 2000000000) {
            VkDesk::message($msg); // support conversation
            return;
        }
        if (!$msg || (int) ($msg['from_id'] ?? 0) <= 0 || (int) $msg['peer_id'] !== (int) $msg['from_id']) {
            return; // only private messages from people
        }
        $userId = (int) $msg['from_id'];
        $text0 = trim((string) ($msg['text'] ?? ''));
        $ref = (string) ($msg['ref'] ?? '');
        // Staff: link VK to a panel account — vk.me/club…?ref=alink_<token> or "/link <token>"
        if (preg_match('~^alink_([a-f0-9]{32})$~', $ref, $mm) || preg_match('~^/link\s+([a-f0-9]{32})$~', $text0, $mm)) {
            self::linkAgent($userId, $mm[1]);
            return;
        }
        if ($ref === '' && empty($msg['payload']) && !preg_match('~^/(link|login|start)\b~i', $text0) && VkDesk::fromAgentDm($msg)) {
            return; // a linked agent working from their personal dialog
        }
        $known = DB::row("SELECT * FROM contacts WHERE channel = 'vk' AND external_id = ?", [(string) $userId]);
        // users.get only for new people or once a day: saves a round trip on every message
        if ($known && strtotime((string) $known['last_seen_at']) > time() - 86400) {
            DB::q('UPDATE contacts SET last_seen_at = NOW(), is_blocked = 0 WHERE id = ?', [$known['id']]);
            $contact = DB::row('SELECT * FROM contacts WHERE id = ?', [$known['id']]);
        } else {
            [$name, $screen] = Vk::userName($userId);
            $lang = (int) ($event['object']['client_info']['lang_id'] ?? 0) === 3 ? 'en' : 'ru';
            $contact = Contacts::resolve('vk', (string) $userId, $name, $screen, $lang);
        }

        // Website sign-in through VK: vk.me/club…?ref=login_<token>
        if (preg_match('~^login_([a-f0-9]{32})$~', $ref, $mm) || preg_match('~^/login\s+([a-f0-9]{32})$~', $text0, $mm)) {
            \Relay\Domain\CustomerAuth::ask($contact, $mm[1]);
            return;
        }
        $payload = isset($msg['payload']) ? json_decode((string) $msg['payload'], true) : null;
        if (isset($payload['f']) && is_string($payload['f'])) { // old-style text button with a scenario payload
            Screens::press($contact, $payload['f']);
            return;
        }
        if (isset($payload['rate'], $payload['score'])) {
            CustomerBot::rate($contact, (int) $payload['rate'], (int) $payload['score']);
            return;
        }
        $command = null;
        if (($payload['command'] ?? null) === 'start') {
            $command = 'start';
        } elseif (isset($payload['cmd']) && is_string($payload['cmd'])) {
            $command = $payload['cmd'];
        }
        $attachments = Vk::attachments($msg);
        $text = (string) ($msg['text'] ?? '');
        if ($command === null && in_array(mb_strtolower(trim($text)), ['начать', 'start', 'привет', 'меню'], true) && !Tickets::activeFor((int) $contact['id'])) {
            $command = 'start';
        }
        if ($command === 'consent') {
            if (!\Relay\Domain\Consent::has($contact)) {
                CustomerBot::accept($contact, 'vk keyboard button «' . Texts::get('btn.consent', [], $contact['lang']) . '»');
            }
            return;
        }
        CustomerBot::handle($contact, $text, $command, $attachments);
    }

    /** Callback buttons: scenario screens for customers, ticket actions in the staff conversation. */
    private static function event(array $o): void
    {
        $payload = is_array($o['payload'] ?? null) ? $o['payload'] : (json_decode((string) ($o['payload'] ?? ''), true) ?: []);
        $peer = (int) ($o['peer_id'] ?? 0);
        $user = (int) ($o['user_id'] ?? 0);
        $toast = '';
        if (isset($payload['d']) && $peer > 2000000000) {
            $toast = VkDesk::button($o, (string) $payload['d']);
        } elseif ($peer === $user && $user > 0) {
            $contact = DB::row("SELECT * FROM contacts WHERE channel = 'vk' AND external_id = ?", [(string) $user]);
            if (!$contact) {
                [$name, $screen] = Vk::userName($user);
                $contact = Contacts::resolve('vk', (string) $user, $name, $screen, 'ru');
            }
            if (isset($payload['f'])) {
                $toast = Screens::press($contact, (string) $payload['f'], isset($o['conversation_message_id']) ? (int) $o['conversation_message_id'] : null);
            } elseif (isset($payload['login'], $payload['ok'])) {
                $toast = \Relay\Domain\CustomerAuth::decide($contact, (string) $payload['login'], (bool) $payload['ok']);
            } elseif (isset($payload['rate'], $payload['score'])) {
                CustomerBot::rate($contact, (int) $payload['rate'], (int) $payload['score']);
                $toast = '★ ' . (int) $payload['score'];
            }
        }
        Vk::call('messages.sendMessageEventAnswer', array_filter([
            'event_id' => $o['event_id'] ?? '', 'user_id' => $user, 'peer_id' => $peer,
            'event_data' => $toast !== '' ? json_encode(['type' => 'show_snackbar', 'text' => mb_substr($toast, 0, 90)], JSON_UNESCAPED_UNICODE) : null,
        ]));
    }

    private static function linkAgent(int $userId, string $token): void
    {
        $invite = \Relay\Domain\Invites::valid($token, 'vklink');
        if (!$invite || !$invite['agent_id']) {
            Vk::send($userId, 'Ссылка для привязки недействительна или устарела. Создайте новую: Панель → Профиль → «Привязать VK».');
            return;
        }
        $other = Agents::byVk($userId);
        if ($other && (int) $other['id'] !== (int) $invite['agent_id']) {
            Vk::send($userId, 'Этот VK уже привязан к сотруднику ' . Agents::publicName($other) . '.');
            return;
        }
        DB::q('UPDATE agents SET vk_id = ? WHERE id = ?', [$userId, (int) $invite['agent_id']]);
        \Relay\Domain\Invites::consume($token, (int) $invite['agent_id']);
        $agent = Agents::find((int) $invite['agent_id']);
        \Relay\Core\Audit::log((int) $agent['id'], 'vk_linked', (string) $userId);
        Vk::send($userId, '✅ VK привязан к аккаунту ' . Agents::publicName($agent) . ".\nТеперь можно отвечать клиентам в беседе поддержки VK — ответом на карточку тикета.");
    }
}

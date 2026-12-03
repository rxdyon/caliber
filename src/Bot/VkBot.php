<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Domain\Contacts;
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
        if ($type !== 'message_new') {
            return;
        }
        $msg = $event['object']['message'] ?? null;
        if (!$msg || (int) ($msg['from_id'] ?? 0) <= 0 || (int) $msg['peer_id'] !== (int) $msg['from_id']) {
            return; // only private messages from people
        }
        $userId = (int) $msg['from_id'];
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

        $payload = isset($msg['payload']) ? json_decode((string) $msg['payload'], true) : null;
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
}

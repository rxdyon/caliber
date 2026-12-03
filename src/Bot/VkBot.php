<?php
declare(strict_types=1);

namespace Relay\Bot;

use Relay\Channels\Vk;
use Relay\Domain\Contacts;

/** VK Callback API: message_new events from the community chat. */
final class VkBot
{
    public static function handle(array $event): void
    {
        if (($event['type'] ?? '') !== 'message_new') {
            return;
        }
        $msg = $event['object']['message'] ?? null;
        if (!$msg || (int) ($msg['from_id'] ?? 0) <= 0 || (int) $msg['peer_id'] !== (int) $msg['from_id']) {
            return; // only private messages from people
        }
        $userId = (int) $msg['from_id'];
        [$name, $screen] = Vk::userName($userId);
        $lang = (int) ($event['object']['client_info']['lang_id'] ?? 0) === 3 ? 'en' : 'ru';
        $contact = Contacts::resolve('vk', (string) $userId, $name, $screen, $lang);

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
        $attachments = array_map(static fn($a) => ['type' => $a['type'] ?? 'file'], $msg['attachments'] ?? []) ?: null;
        $text = (string) ($msg['text'] ?? '');
        if ($command === null && in_array(mb_strtolower(trim($text)), ['начать', 'start', 'привет'], true) && !\Relay\Domain\Tickets::activeFor((int) $contact['id'])) {
            $command = 'start';
        }
        CustomerBot::handle($contact, $text, $command, $attachments);
    }
}

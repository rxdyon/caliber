<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Jobs;
use Relay\Core\Log;

/**
 * Sends a message (text + optional media) to a contact on their own channel.
 * Failed sends go to the outbox and are retried with backoff.
 *
 * Media items: ['type' => photo|document|video|voice|audio|animation|sticker, 'file_id' => (Telegram) | 'url' => | 'vk' => (VK attachment)]
 */
final class Delivery
{
    /**
     * @param array $buttons ['telegram' => extra params, 'vk' => keyboard]
     */
    public static function toContact(array $contact, string $html, array $buttons = [], ?int $messageId = null, ?array $media = null): bool
    {
        if (!empty($contact['is_blocked']) && $contact['channel'] !== 'web') {
            return false;
        }
        $ok = match ($contact['channel']) {
            'telegram' => self::telegram($contact, $html, $buttons['telegram'] ?? [], $media),
            'vk'       => self::vk($contact, $html, $buttons['vk'] ?? null, $media),
            'web'      => true, // the web widget reads messages from the database
            default    => false,
        };
        if (!$ok && $contact['channel'] !== 'web') {
            if (Telegram::isBlockedError(Telegram::$last) && $contact['channel'] === 'telegram') {
                Contacts::update((int) $contact['id'], ['is_blocked' => 1]);
                return false;
            }
            self::enqueue($contact['channel'], (string) $contact['external_id'], $html, $messageId, 30, $media);
        }
        return $ok;
    }

    private static function telegram(array $contact, string $html, array $extra, ?array $media): bool
    {
        $peer = $contact['external_id'];
        if (!$media) {
            return Telegram::send($peer, $html, $extra) !== null;
        }
        $first = true;
        $ok = true;
        // A short text rides as the caption of the first file; a long one goes first as its own message.
        $captioned = mb_strlen(strip_tags($html)) <= 1000;
        if (!$captioned) {
            $ok = Telegram::send($peer, $html, $extra) !== null;
        }
        foreach ($media as $m) {
            $caption = $first && $captioned ? $html : '';
            if (!isset($m['file_id']) && !isset($m['url'])) {
                continue;
            }
            $sent = Telegram::sendMedia($peer, $m, $caption, $first && $captioned ? $extra : []);
            if ($sent === null && isset($m['url'])) {
                $sent = Telegram::send($peer, ($caption !== '' ? $caption . "\n" : '') . '📎 <a href="' . Telegram::escape($m['url']) . '">' . Telegram::escape($m['name'] ?? 'файл') . '</a>');
            }
            $ok = $ok && $sent !== null;
            $first = false;
        }
        return $ok;
    }

    private static function vk(array $contact, string $html, ?array $keyboard, ?array $media): bool
    {
        $atts = [];
        $needUpload = [];
        foreach ($media ?? [] as $m) {
            if (!empty($m['vk'])) {
                $atts[] = $m['vk'];
            } elseif (!empty($m['file_id'])) {
                $needUpload[] = $m;
            } elseif (!empty($m['url'])) {
                $html .= "\n📎 " . $m['url'];
            }
        }
        $ok = Vk::send($contact['external_id'], $html, $keyboard, $atts ? implode(',', array_slice($atts, 0, 10)) : null) !== null;
        if ($ok && $needUpload) {
            // Telegram file → VK upload takes a second or two: done in the background.
            Jobs::push('vk_media', ['peer' => (int) $contact['external_id'], 'media' => $needUpload]);
        }
        return $ok;
    }

    public static function enqueue(string $channel, string $peer, string $html, ?int $messageId = null, int $delaySeconds = 30, ?array $media = null): void
    {
        DB::insert('outbox', [
            'channel'    => $channel,
            'peer'       => $peer,
            'body'       => $html,
            'payload'    => $media ? json_encode(['media' => $media], JSON_UNESCAPED_UNICODE) : null,
            'message_id' => $messageId,
            'send_after' => date('Y-m-d H:i:s', time() + $delaySeconds),
        ]);
    }

    /** Called by the jobs daemon every few seconds (and bin/worker.php every minute). Returns the number of sent messages. */
    public static function flush(int $limit = 25): int
    {
        $sent = 0;
        foreach (DB::all('SELECT * FROM outbox WHERE sent_at IS NULL AND attempts < 6 AND send_after <= NOW() ORDER BY id LIMIT ' . $limit) as $row) {
            $media = $row['payload'] ? (json_decode($row['payload'], true)['media'] ?? null) : null;
            $contact = ['id' => 0, 'channel' => $row['channel'], 'external_id' => $row['peer'], 'is_blocked' => 0];
            $ok = $row['channel'] === 'telegram' ? self::telegram($contact, $row['body'], [], $media) : self::vk($contact, $row['body'], null, $media);
            if ($ok) {
                DB::q('UPDATE outbox SET sent_at = NOW(), attempts = attempts + 1 WHERE id = ?', [$row['id']]);
                if ($row['message_id']) {
                    DB::q('UPDATE messages SET delivered = 1 WHERE id = ?', [$row['message_id']]);
                }
                $sent++;
            } else {
                $backoff = 60 * (2 ** (int) $row['attempts']);
                DB::q('UPDATE outbox SET attempts = attempts + 1, send_after = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + $backoff), $row['id']]);
            }
            usleep(35_000); // stay well below Telegram's 30 msg/s limit
        }
        if ($sent) {
            Log::info("outbox: sent $sent");
        }
        return $sent;
    }
}

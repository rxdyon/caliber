<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Log;

/** Sends a message to a contact on their own channel; failed sends go to the outbox for retries. */
final class Delivery
{
    /**
     * @param array $buttons ['telegram' => extra params, 'vk' => keyboard]
     */
    public static function toContact(array $contact, string $html, array $buttons = [], ?int $messageId = null): bool
    {
        $ok = match ($contact['channel']) {
            'telegram' => Telegram::send($contact['external_id'], $html, $buttons['telegram'] ?? []) !== null,
            'vk'       => Vk::send($contact['external_id'], $html, $buttons['vk'] ?? null) !== null,
            'web'      => true, // the web widget reads messages from the database
            default    => false,
        };
        if (!$ok && $contact['channel'] !== 'web') {
            self::enqueue($contact['channel'], (string) $contact['external_id'], $html, $messageId);
        }
        return $ok;
    }

    public static function enqueue(string $channel, string $peer, string $html, ?int $messageId = null, int $delaySeconds = 30): void
    {
        DB::insert('outbox', [
            'channel'    => $channel,
            'peer'       => $peer,
            'body'       => $html,
            'message_id' => $messageId,
            'send_after' => date('Y-m-d H:i:s', time() + $delaySeconds),
        ]);
    }

    /** Called by bin/worker.php every minute. Returns the number of sent messages. */
    public static function flush(int $limit = 25): int
    {
        $sent = 0;
        foreach (DB::all('SELECT * FROM outbox WHERE sent_at IS NULL AND attempts < 5 AND send_after <= NOW() ORDER BY id LIMIT ' . $limit) as $row) {
            $ok = $row['channel'] === 'telegram'
                ? Telegram::send($row['peer'], $row['body']) !== null
                : Vk::send($row['peer'], $row['body']) !== null;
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
            usleep(40_000); // stay well below Telegram's 30 msg/s limit
        }
        if ($sent) {
            Log::info("outbox: sent $sent");
        }
        return $sent;
    }
}

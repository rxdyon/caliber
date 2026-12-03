<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Bot\Texts;
use Relay\Core\DB;
use Relay\Core\Settings;

/** Reminders for the team and housekeeping of stale tickets. Runs from the worker every minute. */
final class Sla
{
    /** Pings the staff topic when a customer has been waiting longer than sla.minutes. */
    public static function remind(): int
    {
        $minutes = max(5, (int) Settings::get('sla.minutes', 15));
        $rows = DB::all(
            "SELECT * FROM tickets
              WHERE status = 'open' AND last_customer_at IS NOT NULL
                AND last_customer_at < NOW() - INTERVAL $minutes MINUTE
                AND last_customer_at > NOW() - INTERVAL 2 DAY
                AND (sla_notified_at IS NULL OR sla_notified_at < last_customer_at)
              LIMIT 20"
        );
        foreach ($rows as $t) {
            DB::q('UPDATE tickets SET sla_notified_at = NOW() WHERE id = ?', [$t['id']]);
            $wait = (int) round((time() - strtotime($t['last_customer_at'])) / 60);
            $who = $t['assignee_id'] ? Agents::find((int) $t['assignee_id']) : null;
            StaffDesk::mirror($t, sprintf(
                '⏰ <b>#%s</b> — клиент ждёт ответа %s%s',
                $t['public_id'],
                human_minutes($wait),
                $who ? ' · ' . htmlspecialchars($who['name']) . ($who['telegram_id'] ? ' (<a href="tg://user?id=' . (int) $who['telegram_id'] . '">напомнить</a>)' : '') : ' · никто не взял'
            ), true);
        }
        return count($rows);
    }

    /** Closes tickets that wait for the customer for longer than sla.autoclose_hours (default 72). */
    public static function autoClose(): int
    {
        $hours = max(12, (int) Settings::get('sla.autoclose_hours', 72));
        $rows = DB::all("SELECT * FROM tickets WHERE status = 'pending' AND last_message_at < NOW() - INTERVAL $hours HOUR LIMIT 20");
        foreach ($rows as $t) {
            $contact = Contacts::find((int) $t['contact_id']);
            Tickets::close($t, null, false);
            if ($contact) {
                Delivery::toContact($contact, Texts::get('ticket.autoclosed', ['id' => $t['public_id']], $contact['lang']), Tickets::ratingButtons($t, $contact));
            }
        }
        return count($rows);
    }
}

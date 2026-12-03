<?php
declare(strict_types=1);

namespace Relay\Domain;

/**
 * Routes tickets to the support desks.
 *   Telegram customer → Telegram staff group   (VK conversation if Telegram desk is not bound)
 *   VK customer       → VK staff conversation  (Telegram group if VK desk is not bound)
 *   Website customer  → both desks; whoever answers first takes the ticket, the other desk sees it.
 * Activity from one desk (replies, notes, taking, closing) is mirrored into the other desks of the same ticket.
 */
final class Desk
{
    /** @return list<'tg'|'vk'> */
    public static function targets(array $ticket, ?array $contact = null): array
    {
        $contact ??= Contacts::find((int) $ticket['contact_id']);
        $tg = StaffDesk::chatId() !== null;
        $vk = VkDesk::peer() !== null;
        $want = match ($contact['channel'] ?? 'web') {
            'telegram' => $tg ? ['tg'] : ($vk ? ['vk'] : []),
            'vk'       => $vk ? ['vk'] : ($tg ? ['tg'] : []),
            default    => array_values(array_filter([$tg ? 'tg' : null, $vk ? 'vk' : null])),
        };
        // a ticket already shown in a desk keeps getting updates there
        if ($tg && !in_array('tg', $want, true) && (!empty($ticket['staff_card_id']) || !empty($ticket['staff_topic_id']))) {
            $want[] = 'tg';
        }
        if ($vk && !in_array('vk', $want, true) && !empty($ticket['vk_staff_cmid'])) {
            $want[] = 'vk';
        }
        return $want;
    }

    public static function announce(array $ticket, array $contact, string $text, bool $isNew, ?array $attachments = null): void
    {
        foreach (self::targets($ticket, $contact) as $d) {
            $d === 'tg'
                ? StaffDesk::announce($ticket, $contact, $text, $isNew, $attachments)
                : VkDesk::announce($ticket, $contact, $text, $isNew, $attachments);
        }
    }

    /** $from = channel the action came from ('staff_chat' (Telegram desk) | 'staff_vk' | 'panel' | 'all'): that desk already shows it. */
    public static function mirror(array $ticket, string $html, bool $loud = false, string $from = 'panel'): void
    {
        $ticket = Tickets::find((int) $ticket['id']) ?? $ticket;
        foreach (self::targets($ticket) as $d) {
            if (($d === 'tg' && $from === 'staff_chat') || ($d === 'vk' && $from === 'staff_vk')) {
                continue;
            }
            $d === 'tg' ? StaffDesk::mirror($ticket, $html, $loud) : VkDesk::mirror($ticket, $html, $loud);
        }
    }

    public static function closed(array $ticket, ?array $agent): void
    {
        $ticket = Tickets::find((int) $ticket['id']) ?? $ticket;
        foreach (self::targets($ticket) as $d) {
            $d === 'tg' ? StaffDesk::closed($ticket, $agent) : VkDesk::closed($ticket, $agent);
        }
    }

    /** Status / assignee changed: rename the Telegram topic, update the VK card. */
    public static function status(?array $ticket): void
    {
        if (!$ticket) {
            return;
        }
        foreach (self::targets($ticket) as $d) {
            $d === 'tg' ? StaffDesk::sync($ticket) : VkDesk::sync($ticket);
        }
    }
}

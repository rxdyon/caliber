<?php
declare(strict_types=1);

namespace Relay\Domain;

/**
 * Routes tickets to the support desks.
 *   Telegram customer → Telegram staff group   (VK conversation if Telegram desk is not bound)
 *   VK customer       → VK staff conversation  (Telegram group if VK desk is not bound)
 *   Website customer  → both desks; whoever answers first takes the ticket, the other desk sees it.
 * Activity from one desk (replies, notes, taking, closing) is mirrored into the other desks of the same ticket.
 *
 * Who may act from which desk: Telegram tickets — from the Telegram desk, VK tickets — from the VK desk,
 * website tickets — from both. The owner (and the web panel) works everywhere. If a ticket's home desk
 * is not bound, the other desk covers it so nothing is left unanswered.
 */
final class Desk
{
    /** @return list<'tg'|'vk'> desks whose staff may answer / take / close this ticket */
    public static function home(array $ticket): array
    {
        $ch = $ticket['contact_channel'] ?? (Contacts::find((int) $ticket['contact_id'])['channel'] ?? 'web');
        $tg = StaffDesk::chatId() !== null;
        $vk = VkDesk::peer() !== null;
        return match ($ch) {
            'telegram' => $tg || !$vk ? ['tg'] : ['vk'],
            'vk'       => $vk || !$tg ? ['vk'] : ['tg'],
            default    => ['tg', 'vk'],
        };
    }

    /** $desk = 'tg' | 'vk' | 'panel'. */
    public static function allowed(array $ticket, array $agent, string $desk): bool
    {
        return $desk === 'panel' || ($agent['role'] ?? '') === 'owner' || in_array($desk, self::home($ticket), true);
    }

    public static function foreignText(array $ticket): string
    {
        $home = self::home($ticket);
        $where = $home === ['vk'] ? 'беседе ВКонтакте' : ($home === ['tg'] ? 'группе Telegram' : 'любом чате');
        return '↪ #' . $ticket['public_id'] . ' — обращение из ' . ($home === ['vk'] ? 'ВК' : 'Telegram') . ', отвечают в ' . $where . ' или в панели. Отсюда — только заметки (//текст).';
    }

    /** Refusal text if the agent may not answer/close from this desk (wrong channel or someone else's ticket), else null. */
    public static function deny(array $ticket, array $agent, string $desk): ?string
    {
        if (!self::allowed($ticket, $agent, $desk)) {
            return self::foreignText($ticket);
        }
        $owner = Tickets::lockedBy($ticket, $agent);
        return $owner ? Tickets::lockText($ticket, $owner) : null;
    }

    /** SQL condition on contacts c for tickets this agent may handle from $desk: [sql, params]. */
    public static function scopeSql(array $agent, string $desk): array
    {
        if ($desk === 'panel' || ($agent['role'] ?? '') === 'owner') {
            return ['1', []];
        }
        $other = $desk === 'tg' ? 'vk' : 'telegram';
        $otherBound = $desk === 'tg' ? VkDesk::peer() !== null : StaffDesk::chatId() !== null;
        return $otherBound ? ['c.channel <> ?', [$other]] : ['1', []];
    }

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

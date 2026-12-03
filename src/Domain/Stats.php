<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\DB;

final class Stats
{
    public static function overview(int $days = 14): array
    {
        $since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $firstReply = DB::all(
            'SELECT TIMESTAMPDIFF(SECOND, created_at, first_reply_at) / 60 AS m FROM tickets
             WHERE first_reply_at IS NOT NULL AND created_at >= ? ORDER BY m',
            [$since]
        );
        $values = array_map(static fn($r) => (float) $r['m'], $firstReply);
        $median = $values ? $values[intdiv(count($values), 2)] : null;

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $series[date('Y-m-d', strtotime("-$i days"))] = ['created' => 0, 'closed' => 0];
        }
        foreach (DB::all('SELECT DATE(created_at) d, COUNT(*) n FROM tickets WHERE created_at >= ? GROUP BY d', [$since]) as $r) {
            $series[$r['d']]['created'] = (int) $r['n'];
        }
        foreach (DB::all('SELECT DATE(closed_at) d, COUNT(*) n FROM tickets WHERE closed_at >= ? GROUP BY d', [$since]) as $r) {
            if (isset($series[$r['d']])) {
                $series[$r['d']]['closed'] = (int) $r['n'];
            }
        }

        return [
            'open'          => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open'"),
            'pending'       => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'pending'"),
            'unassigned'    => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open' AND assignee_id IS NULL"),
            'today'         => (int) DB::val('SELECT COUNT(*) FROM tickets WHERE created_at >= CURDATE()'),
            'closed_period' => (int) DB::val('SELECT COUNT(*) FROM tickets WHERE closed_at >= ?', [$since]),
            'total'         => (int) DB::val('SELECT COUNT(*) FROM tickets'),
            'contacts'      => (int) DB::val('SELECT COUNT(*) FROM contacts'),
            'median_first_reply_min' => $median,
            'rating'        => ($r = DB::val('SELECT AVG(rating) FROM tickets WHERE rating IS NOT NULL AND closed_at >= ?', [$since])) !== null ? round((float) $r, 2) : null,
            'by_channel'    => array_column(DB::all('SELECT c.channel, COUNT(*) n FROM tickets t JOIN contacts c ON c.id = t.contact_id WHERE t.created_at >= ? GROUP BY c.channel', [$since]), 'n', 'channel'),
            'by_category'   => array_column(DB::all('SELECT category, COUNT(*) n FROM tickets WHERE created_at >= ? GROUP BY category', [$since]), 'n', 'category'),
            'series'        => $series,
            'leaders'       => DB::all(
                "SELECT a.id, a.name, COUNT(m.id) replies FROM messages m JOIN agents a ON a.id = m.agent_id
                 WHERE m.author = 'agent' AND m.is_internal = 0 AND m.created_at >= ? GROUP BY a.id, a.name ORDER BY replies DESC LIMIT 5",
                [$since]
            ),
        ];
    }

    /** Small public numbers for the landing page; cached for five minutes. */
    public static function public(): array
    {
        $file = APP_ROOT . '/storage/public_stats.json';
        if (is_file($file) && filemtime($file) > time() - 300) {
            return json_decode((string) file_get_contents($file), true) ?: [];
        }
        try {
            $o = self::overview(30);
            $data = ['solved' => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'closed'"), 'median' => $o['median_first_reply_min'], 'rating' => $o['rating']];
        } catch (\Throwable) {
            $data = ['solved' => 0, 'median' => null, 'rating' => null];
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
        return $data;
    }
}

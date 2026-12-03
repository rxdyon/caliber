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

    /** p-th percentile of a sorted list. */
    private static function pct(array $sorted, float $p): ?float
    {
        if (!$sorted) {
            return null;
        }
        return $sorted[(int) min(count($sorted) - 1, floor($p * (count($sorted) - 1) + .5))];
    }

    /**
     * Deeper analytics for the dashboard: load heatmap (weekday × hour, customer messages, 28 days),
     * first-reply percentiles and SLA hit rate, CSAT distribution, mood split from AI triage, per-agent table.
     */
    public static function insights(int $days = 28): array
    {
        $since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $heat = array_fill(0, 7, array_fill(0, 24, 0));
        foreach (DB::all("SELECT WEEKDAY(created_at) d, HOUR(created_at) h, COUNT(*) n FROM messages WHERE author = 'contact' AND created_at >= ? GROUP BY d, h", [$since]) as $r) {
            $heat[(int) $r['d']][(int) $r['h']] = (int) $r['n'];
        }
        $fr = array_map(static fn($r) => (float) $r['m'], DB::all(
            'SELECT TIMESTAMPDIFF(SECOND, created_at, first_reply_at) / 60 m FROM tickets WHERE first_reply_at IS NOT NULL AND created_at >= ? ORDER BY m', [$since]
        ));
        $slaMin = max(1, (int) \Relay\Core\Settings::get('sla.minutes', 15));
        $csat = array_fill(1, 5, 0);
        foreach (DB::all('SELECT rating, COUNT(*) n FROM tickets WHERE rating IS NOT NULL AND closed_at >= ? GROUP BY rating', [$since]) as $r) {
            $csat[(int) $r['rating']] = (int) $r['n'];
        }
        $rated = array_sum($csat);
        $mood = array_fill(-2, 5, 0);
        foreach (DB::all('SELECT sentiment s, COUNT(*) n FROM tickets WHERE sentiment IS NOT NULL AND created_at >= ? GROUP BY s', [$since]) as $r) {
            $mood[(int) $r['s']] = (int) $r['n'];
        }
        $agents = DB::all(
            "SELECT a.id, a.name, a.number, a.avatar_seed seed,
                    (SELECT COUNT(*) FROM messages m WHERE m.agent_id = a.id AND m.author = 'agent' AND m.is_internal = 0 AND m.created_at >= ?) replies,
                    (SELECT COUNT(*) FROM tickets t WHERE t.assignee_id = a.id AND t.closed_at >= ?) closed,
                    (SELECT ROUND(AVG(t.rating), 2) FROM tickets t WHERE t.assignee_id = a.id AND t.rating IS NOT NULL AND t.closed_at >= ?) rating,
                    (SELECT COUNT(*) FROM tickets t WHERE t.assignee_id = a.id AND t.status = 'open') open_now,
                    a.last_seen_at
             FROM agents a WHERE a.is_active = 1 ORDER BY replies DESC, a.number LIMIT 12",
            [$since, $since, $since]
        );
        return [
            'heat'   => $heat,
            'p50'    => self::pct($fr, .5),
            'p90'    => self::pct($fr, .9),
            'sla'    => $fr ? round(100 * count(array_filter($fr, static fn($m) => $m <= $slaMin)) / count($fr)) : null,
            'sla_min' => $slaMin,
            'csat'   => $csat,
            'csat_pct' => $rated ? round(100 * ($csat[4] + $csat[5]) / $rated) : null,
            'mood'   => $mood,
            'agents' => $agents,
            'ai_solved' => (int) DB::val("SELECT COALESCE(SUM(helped), 0) FROM flow_nodes"),
        ];
    }

    /** Live counters and the latest events for the dashboard (polled every few seconds). */
    public static function pulse(): array
    {
        $events = DB::all(
            "SELECT m.id, m.author, m.via, m.created_at, LEFT(m.body, 90) body, t.public_id, t.id ticket_id, a.name agent, c.name contact
             FROM messages m JOIN tickets t ON t.id = m.ticket_id JOIN contacts c ON c.id = t.contact_id LEFT JOIN agents a ON a.id = m.agent_id
             WHERE m.is_internal = 0 ORDER BY m.id DESC LIMIT 8"
        );
        return [
            'open'       => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open'"),
            'unassigned' => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open' AND assignee_id IS NULL"),
            'waiting'    => (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open' AND (SELECT m.author FROM messages m WHERE m.ticket_id = tickets.id AND m.is_internal = 0 ORDER BY m.id DESC LIMIT 1) = 'contact'"),
            'today'      => (int) DB::val('SELECT COUNT(*) FROM tickets WHERE created_at >= CURDATE()'),
            'online'     => DB::all('SELECT id, name, number, avatar_seed seed FROM agents WHERE is_active = 1 AND last_seen_at > NOW() - INTERVAL 5 MINUTE ORDER BY number'),
            'events'     => array_map(static fn($e) => [
                'id' => (int) $e['id'], 'who' => $e['author'] === 'agent' ? (string) $e['agent'] : ($e['author'] === 'contact' ? (string) $e['contact'] : ($e['author'] === 'ai' ? 'ИИ' : 'Система')),
                'kind' => $e['author'], 'via' => $e['via'], 'ticket' => $e['public_id'], 'tid' => (int) $e['ticket_id'],
                'text' => (string) $e['body'], 'at' => strtotime((string) $e['created_at']),
            ], $events),
            'ts'         => time(),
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

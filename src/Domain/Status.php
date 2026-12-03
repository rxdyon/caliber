<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\AI\Assistant;
use Relay\AI\Voice;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * Public status page data. Current state is computed from daemon heartbeats (no external calls, ~1 ms);
 * the cron worker samples it once a minute into kv "status.<date>" so the page can draw 30-day uptime bars.
 */
final class Status
{
    public const COMPONENTS = [
        'web'      => 'Сайт и кабинет',
        'telegram' => 'Бот в Telegram',
        'vk'       => 'Бот ВКонтакте',
        'ai'       => 'ИИ-помощник',
        'jobs'     => 'Фоновые задачи',
    ];

    /** component => 'ok' | 'degraded' | 'down' | 'off' */
    public static function now(): array
    {
        $fresh = static fn(string $n, int $max) => ($a = Kv::age($n)) !== null && $a < $max;
        $webhook = Settings::get('telegram.mode', 'polling') === 'webhook';
        $s = ['web' => 'ok'];
        try {
            DB::val('SELECT 1');
        } catch (\Throwable) {
            $s['web'] = 'down';
        }
        $s['telegram'] = !Telegram::enabled() ? 'off' : ($webhook || $fresh('telegram', 90) ? 'ok' : 'down');
        $s['vk'] = !Vk::enabled() ? 'off' : ($fresh('vk', 90) ? 'ok' : 'down');
        $s['ai'] = !Settings::bool('ai.enabled') || !Assistant::configured() ? 'off' : ((int) Kv::get('ai.down_until', '0') > time() ? 'degraded' : 'ok');
        $s['jobs'] = $fresh('jobs', 30) ? 'ok' : ($fresh('worker', 180) ? 'degraded' : 'down');
        return $s;
    }

    /** Called by the cron worker every minute. */
    public static function sample(): void
    {
        $key = 'status.' . date('Y-m-d');
        $day = json_decode((string) Kv::get($key, '{}'), true) ?: [];
        foreach (self::now() as $c => $state) {
            if ($state === 'off') {
                continue;
            }
            $day[$c] ??= [0, 0];
            $day[$c][1]++;
            $state === 'down' || $day[$c][0]++;
        }
        Kv::set($key, json_encode($day));
        if (Kv::once('status_gc', 86400)) {
            DB::q("DELETE FROM kv WHERE k LIKE 'status.%' AND k < ?", ['status.' . date('Y-m-d', strtotime('-40 days'))]);
        }
    }

    /** component => [ ['date'=>…, 'pct'=>float|null], … 30 days ], plus overall uptime per component. */
    public static function history(int $days = 30): array
    {
        $rows = array_column(DB::all("SELECT k, v FROM kv WHERE k >= ?", ['status.' . date('Y-m-d', strtotime('-' . ($days - 1) . ' days'))]), 'v', 'k');
        $out = [];
        foreach (array_keys(self::COMPONENTS) as $c) {
            $okSum = $all = 0;
            $bars = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-$i days"));
                $v = json_decode((string) ($rows['status.' . $d] ?? ''), true)[$c] ?? null;
                $bars[] = ['date' => $d, 'pct' => $v && $v[1] ? round(100 * $v[0] / $v[1], 2) : null];
                if ($v) {
                    $okSum += $v[0];
                    $all += $v[1];
                }
            }
            $out[$c] = ['bars' => $bars, 'uptime' => $all ? round(100 * $okSum / $all, 2) : null];
        }
        return $out;
    }

    /** Prometheus text exposition. */
    public static function metrics(): string
    {
        $lines = [];
        $g = static function (string $name, string $help, array $series) use (&$lines) {
            $lines[] = "# HELP relay_$name $help";
            $lines[] = "# TYPE relay_$name gauge";
            foreach ($series as [$labels, $v]) {
                $l = $labels ? '{' . implode(',', array_map(static fn($k, $x) => $k . '="' . addcslashes((string) $x, "\"\\\n") . '"', array_keys($labels), $labels)) . '}' : '';
                $lines[] = "relay_$name$l " . (is_float($v) ? round($v, 4) : (int) $v);
            }
        };
        $g('tickets', 'Tickets by status', array_map(static fn($r) => [['status' => $r['status']], (int) $r['n']], DB::all('SELECT status, COUNT(*) n FROM tickets GROUP BY status')));
        $g('tickets_unassigned', 'Open tickets without an assignee', [[[], (int) DB::val("SELECT COUNT(*) FROM tickets WHERE status = 'open' AND assignee_id IS NULL")]]);
        $g('messages_24h', 'Messages in the last 24 hours by author', array_map(static fn($r) => [['author' => $r['author']], (int) $r['n']], DB::all('SELECT author, COUNT(*) n FROM messages WHERE created_at > NOW() - INTERVAL 1 DAY GROUP BY author')));
        $g('jobs_pending', 'Background jobs waiting', [[[], (int) DB::val('SELECT COUNT(*) FROM jobs WHERE done_at IS NULL')]]);
        $g('outbox_pending', 'Outgoing messages not yet delivered', [[[], (int) DB::val('SELECT COUNT(*) FROM outbox WHERE sent_at IS NULL')]]);
        $ins = Stats::insights(7);
        $g('first_reply_minutes', 'First reply time over 7 days', [[['q' => '0.5'], (float) ($ins['p50'] ?? 0)], [['q' => '0.9'], (float) ($ins['p90'] ?? 0)]]);
        $g('csat_percent', 'Share of 4-5 ratings over 7 days', [[[], (float) ($ins['csat_pct'] ?? 0)]]);
        $g('heartbeat_age_seconds', 'Seconds since a daemon last reported', array_map(static fn($n, $a) => [['daemon' => $n], $a ?? -1], array_keys(Health::summary()), Health::summary()));
        $g('component_up', 'Component state (1 ok, 0.5 degraded, 0 down)', array_map(static fn($c, $s) => [['component' => $c], $s === 'ok' ? 1.0 : ($s === 'degraded' ? .5 : 0.0)], array_keys(self::now()), array_filter(self::now(), static fn($s) => $s !== 'off')));
        $g('voice_enabled', 'Voice replies enabled', [[[], Voice::enabled() ? 1 : 0]]);
        return implode("\n", $lines) . "\n";
    }
}

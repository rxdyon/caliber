<?php
declare(strict_types=1);

namespace Relay\Core;

/**
 * Background jobs. Chat handlers push slow work (AI, voice, media upload) here and return at once;
 * the relay-poller@jobs daemon picks jobs up within ~100 ms. Without a running daemon (tests,
 * webhook-only hosting) jobs run inline, so nothing is ever lost.
 */
final class Jobs
{
    /** @var array<string, callable(array):void> */
    private static array $handlers = [];
    public static bool $inline = false;

    public static function on(string $kind, callable $fn): void
    {
        self::$handlers[$kind] = $fn;
    }

    public static function push(string $kind, array $payload, int $delaySeconds = 0): void
    {
        if (self::$inline || ($delaySeconds === 0 && !self::daemonAlive())) {
            self::run($kind, $payload);
            return;
        }
        DB::insert('jobs', [
            'kind'      => $kind,
            'payload'   => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'run_after' => date('Y-m-d H:i:s', time() + $delaySeconds),
        ]);
        @file_put_contents(self::wakeFile(), (string) hrtime(true)); // poke the daemon right away
    }

    public static function daemonAlive(): bool
    {
        static $cache = [0, false];
        if ($cache[0] > microtime(true) - 5) {
            return $cache[1];
        }
        $age = Kv::age('jobs');
        $cache = [microtime(true), $age !== null && $age < 30];
        return $cache[1];
    }

    public static function wakeFile(): string
    {
        return APP_ROOT . '/storage/jobs.wake';
    }

    /** Runs due jobs; returns how many were processed. */
    public static function work(int $limit = 20): int
    {
        $n = 0;
        foreach (DB::all('SELECT id FROM jobs WHERE done_at IS NULL AND run_after <= NOW() AND attempts < 4 AND (locked_at IS NULL OR locked_at < NOW() - INTERVAL 5 MINUTE) ORDER BY id LIMIT ' . $limit) as $r) {
            if (DB::q('UPDATE jobs SET locked_at = NOW(), attempts = attempts + 1 WHERE id = ? AND (locked_at IS NULL OR locked_at < NOW() - INTERVAL 5 MINUTE)', [$r['id']])->rowCount() !== 1) {
                continue;
            }
            $job = DB::row('SELECT * FROM jobs WHERE id = ?', [$r['id']]);
            try {
                self::run($job['kind'], json_decode($job['payload'], true) ?: []);
                DB::q('UPDATE jobs SET done_at = NOW(), locked_at = NULL, error = NULL WHERE id = ?', [$job['id']]);
            } catch (\Throwable $e) {
                $retry = 15 * (2 ** (int) $job['attempts']);
                DB::q('UPDATE jobs SET locked_at = NULL, error = ?, run_after = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 250), date('Y-m-d H:i:s', time() + $retry), $job['id']]);
                Log::error("job {$job['kind']}#{$job['id']}: " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            }
            $n++;
        }
        return $n;
    }

    public static function run(string $kind, array $payload): void
    {
        if (!self::$handlers) {
            \Relay\Bot\Background::register();
        }
        $fn = self::$handlers[$kind] ?? null;
        if ($fn === null) {
            throw new \RuntimeException("no handler for job $kind");
        }
        $fn($payload);
    }

    public static function cleanup(): void
    {
        DB::q('DELETE FROM jobs WHERE (done_at IS NOT NULL AND done_at < NOW() - INTERVAL 3 DAY) OR (attempts >= 4 AND run_after < NOW() - INTERVAL 7 DAY)');
    }
}

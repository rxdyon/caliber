<?php
declare(strict_types=1);
// Cron, every minute: retries the outbox for ~55 s, then cleans up short-lived tables.
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\DB;
use Relay\Domain\Delivery;

$lock = fopen(sys_get_temp_dir() . '/relay-worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // previous run is still going
}
$until = time() + 55;
$sent = 0;
do {
    $n = Delivery::flush(25);
    $sent += $n;
    if ($n === 0) {
        sleep(2);
    }
} while (time() < $until);

DB::q('DELETE FROM updates_seen WHERE created_at < NOW() - INTERVAL 2 DAY');
DB::q('DELETE FROM rate_limits WHERE reset_at < UNIX_TIMESTAMP()');
DB::q('DELETE FROM invites WHERE expires_at < NOW() - INTERVAL 30 DAY');
DB::q('DELETE FROM outbox WHERE sent_at < NOW() - INTERVAL 14 DAY');
// Ubuntu disables PHP's session GC, so expire old panel sessions here (14 days idle).
foreach (glob(APP_ROOT . '/storage/sessions/sess_*') ?: [] as $file) {
    if (filemtime($file) < time() - 14 * 86400) {
        @unlink($file);
    }
}
if ($sent && in_array('-v', $argv, true)) {
    echo "sent $sent\n";
}

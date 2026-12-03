<?php
declare(strict_types=1);
// Cron, every minute: SLA reminders, auto-close, staff-group health, consent purge, cleanup.
// When the jobs daemon is not running it also drives the outbox and background jobs (~55 s loop).
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Core\DB;
use Relay\Core\Jobs;
use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Domain\Consent;
use Relay\Domain\Delivery;
use Relay\Domain\Sla;
use Relay\Domain\StaffDesk;

$lock = fopen(sys_get_temp_dir() . '/relay-worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // previous run is still going
}
Kv::beat('worker');

$task = static function (string $name, callable $fn): void {
    try {
        $fn();
    } catch (\Throwable $e) {
        Log::error("worker.$name: " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }
};

$task('sla', static fn() => Sla::remind());
$task('status', static fn() => \Relay\Domain\Status::sample());
if (($h = (int) \Relay\Core\Settings::get('desk.autoclean_hours', '0')) > 0 && Kv::once('autoclean', 3600)) {
    foreach ([\Relay\Domain\StaffDesk::chatId(), \Relay\Domain\VkDesk::peer()] as $chat) {
        $chat !== null && Jobs::push('chat_clean', ['chat' => $chat, 'hours' => $h, 'silent' => 1], 1);
    }
}
$task('autoclose', static fn() => Sla::autoClose());
if (Kv::once('staff_refresh', 600)) {
    $task('staff', static fn() => StaffDesk::refresh());
}
if (Kv::once('cards_warm', 3600)) {
    \Relay\Core\Jobs::push('cards_warm', [], 1); // Telegram loops for every screen, rendered once
}
if (Kv::once('kv_gc', 3600)) {
    // VK card → GIF swap markers live a day (VK lets bots edit messages for 24 h only)
    \Relay\Core\DB::q("DELETE FROM kv WHERE k LIKE 'vk.card.%' AND updated_at < NOW() - INTERVAL 1 DAY");
}
if (Kv::once('consent_purge', 86400)) {
    $task('purge', static function () {
        $n = Consent::purge();
        $n && Log::info("consent: erased $n contacts 30 days after withdrawal");
    });
}

$sent = 0;
if (!Jobs::daemonAlive()) {
    $until = time() + 50;
    do {
        $n = Delivery::flush(25) + Jobs::work();
        $sent += $n;
        if ($n === 0) {
            sleep(2);
        }
    } while (time() < $until);
}

DB::q('DELETE FROM updates_seen WHERE created_at < NOW() - INTERVAL 2 DAY');
DB::q('DELETE FROM rate_limits WHERE reset_at < UNIX_TIMESTAMP()');
DB::q('DELETE FROM invites WHERE expires_at < NOW() - INTERVAL 30 DAY');
DB::q('DELETE FROM outbox WHERE sent_at < NOW() - INTERVAL 14 DAY');
Jobs::cleanup();
// Ubuntu disables PHP's session GC, so expire old panel sessions here (14 days idle).
foreach (glob(APP_ROOT . '/storage/sessions/sess_*') ?: [] as $file) {
    if (filemtime($file) < time() - 14 * 86400) {
        @unlink($file);
    }
}
if ($sent && in_array('-v', $argv, true)) {
    echo "processed $sent\n";
}

<?php
declare(strict_types=1);
/**
 * Relay daemons, one process per role (systemd template relay-poller@<role>.service):
 *
 *   php bin/poller.php telegram — Telegram long polling (getUpdates). Needs no inbound HTTPS, so it works
 *                                 even when Telegram cannot reach the server; updates arrive in ~50 ms.
 *   php bin/poller.php vk       — VK Bots Long Poll.
 *   php bin/poller.php jobs     — background jobs + outbox, woken instantly via a touch file.
 *
 * Each loop writes a heartbeat (kv beat.<role>) shown in Panel → Settings → Diagnostics.
 * Processes exit after ~6 h or 200 MB and systemd restarts them — no slow leaks, fresh code after deploys.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Bot\TelegramBot;
use Relay\Bot\VkBot;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Http;
use Relay\Core\Jobs;
use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Core\Settings;
use Relay\Domain\Delivery;
use Relay\Domain\StaffDesk;
use Relay\Http\Hooks;

$role = $argv[1] ?? '';
$started = time();
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop) { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop) { $stop = true; });
}
$alive = static fn() => !$stop && time() - $started < 6 * 3600 && memory_get_usage(true) < 200 * 1024 * 1024;

function safely(callable $fn): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        Log::error('poller: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        DB::reset();
        usleep(500_000);
    }
}

switch ($role) {
    case 'telegram':
        $token = '';
        while ($alive()) {
            Settings::flush();
            Kv::beat('telegram');
            if ((string) Settings::get('telegram.mode', 'polling') !== 'polling' || !Telegram::enabled()) {
                sleep(10);
                continue;
            }
            if ($token !== Settings::get('telegram.token')) { // first run or token changed in the panel
                $token = (string) Settings::get('telegram.token');
                Telegram::call('deleteWebhook', ['drop_pending_updates' => false]);
                $me = Telegram::call('getMe');
                if ($me['ok'] ?? false) {
                    Settings::set('telegram.bot_username', (string) $me['result']['username']);
                    Telegram::setCommands();
                    safely(static fn() => StaffDesk::refresh());
                }
                echo 'telegram: polling as @' . ($me['result']['username'] ?? '?') . PHP_EOL;
            }
            $offset = (int) Kv::get('telegram.offset', '0');
            $res = Telegram::call('getUpdates', ['offset' => $offset, 'timeout' => 25, 'limit' => 100, 'allowed_updates' => Telegram::UPDATES], 35);
            if (!($res['ok'] ?? false)) {
                if (($res['error_code'] ?? 0) === 409) { // a webhook is set again: polling wins
                    Telegram::call('deleteWebhook', ['drop_pending_updates' => false]);
                }
                sleep(3);
                continue;
            }
            foreach ($res['result'] as $update) {
                $id = (int) $update['update_id'];
                Kv::set('telegram.offset', $id + 1); // commit first: a poison update is never retried forever
                safely(static function () use ($update, $id) {
                    if (Hooks::firstTime('tg:' . $id)) {
                        TelegramBot::handle($update);
                    }
                });
            }
        }
        break;

    case 'vk':
        $server = null;
        while ($alive()) {
            Settings::flush();
            Kv::beat('vk');
            $gid = (int) Settings::get('vk.group_id', 0);
            if (!Vk::enabled() || !$gid || (string) Settings::get('vk.mode', 'longpoll') !== 'longpoll') {
                sleep(10);
                continue;
            }
            if ($server === null) {
                $r = Vk::call('groups.getLongPollServer', ['group_id' => $gid]);
                $server = $r['response'] ?? null;
                if ($server === null) {
                    sleep(15);
                    continue;
                }
                $server['ts'] = Kv::get('vk.ts', (string) $server['ts']);
                echo "vk: long poll for club$gid\n";
            }
            $res = Http::get($server['server'] . '?' . http_build_query(['act' => 'a_check', 'key' => $server['key'], 'ts' => $server['ts'], 'wait' => 25]), 35);
            $j = $res['json'];
            if (!is_array($j)) {
                sleep(2);
                continue;
            }
            if (isset($j['failed'])) {
                if ((int) $j['failed'] === 1) {
                    $server['ts'] = (string) $j['ts'];
                } else {
                    $server = null; // key expired or info lost
                    Kv::delete('vk.ts');
                }
                continue;
            }
            $server['ts'] = (string) $j['ts'];
            Kv::set('vk.ts', $server['ts']);
            foreach ($j['updates'] ?? [] as $event) {
                safely(static function () use ($event) {
                    if (!isset($event['event_id']) || Hooks::firstTime('vk:' . $event['event_id'])) {
                        VkBot::handle($event);
                    }
                });
            }
        }
        break;

    case 'jobs':
        $wake = Jobs::wakeFile();
        $lastFlush = 0;
        $seen = (string) @file_get_contents($wake);
        while ($alive()) {
            Kv::beat('jobs');
            Settings::flush();
            $n = 0;
            safely(static function () use (&$n) {
                $n = Jobs::work();
            });
            if (time() - $lastFlush >= 5) {
                safely(static fn() => Delivery::flush());
                $lastFlush = time();
            }
            if ($n > 0) {
                continue;
            }
            // idle: wait for a poke (new job) for up to 1 s, checking every 20 ms — a job starts within ~20 ms
            for ($i = 0; $i < 50 && $alive(); $i++) {
                $m = (string) @file_get_contents($wake);
                if ($m !== $seen) {
                    $seen = $m;
                    break;
                }
                usleep(20_000);
            }
        }
        break;

    default:
        fwrite(STDERR, "usage: php bin/poller.php telegram|vk|jobs\n");
        exit(2);
}
echo "$role: exit\n";

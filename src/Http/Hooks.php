<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\Bot\TelegramBot;
use Relay\Bot\VkBot;
use Relay\Core\DB;
use Relay\Core\Log;
use Relay\Core\Request;
use Relay\Core\Response;
use Relay\Core\Settings;

/** Incoming webhooks. Both always answer fast; errors are logged, never shown. */
final class Hooks
{
    public static function telegram(): void
    {
        $secret = (string) Settings::get('telegram.secret', '');
        if ($secret === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
            Response::json(['ok' => false], 403);
            return;
        }
        $update = Request::json();
        if (!isset($update['update_id']) || !self::firstTime('tg:' . $update['update_id'])) {
            Response::json(['ok' => true]);
            return;
        }
        try {
            TelegramBot::handle($update);
        } catch (\Throwable $e) {
            Log::error('telegram update ' . $update['update_id'] . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }
        Response::json(['ok' => true]);
    }

    public static function vk(): void
    {
        $event = Request::json();
        if ((int) ($event['group_id'] ?? 0) !== (int) Settings::get('vk.group_id', 0)) {
            Response::html('forbidden', 403);
            return;
        }
        if (($event['type'] ?? '') === 'confirmation') {
            Response::html((string) Settings::get('vk.confirmation', ''));
            return;
        }
        $secret = (string) Settings::get('vk.secret', '');
        if ($secret !== '' && !hash_equals($secret, (string) ($event['secret'] ?? ''))) {
            Response::html('forbidden', 403);
            return;
        }
        // VK expects a plain "ok" quickly, otherwise it retries the event.
        if (isset($event['event_id']) && !self::firstTime('vk:' . $event['event_id'])) {
            Response::html('ok');
            return;
        }
        try {
            VkBot::handle($event);
        } catch (\Throwable $e) {
            Log::error('vk event: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }
        Response::html('ok');
    }

    private static function firstTime(string $key): bool
    {
        return DB::q('INSERT IGNORE INTO updates_seen (k) VALUES (?)', [$key])->rowCount() === 1;
    }
}

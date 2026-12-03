<?php
declare(strict_types=1);

namespace Relay\Http;

use Relay\AI\Assistant;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\DB;
use Relay\Core\Response;
use Relay\Core\Settings;
use Relay\Core\View;
use Relay\Domain\Stats;

final class Landing
{
    public static function home(): void
    {
        header('Cache-Control: public, max-age=60');
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        $vkGroup = (string) Settings::get('vk.group_id', '');
        Response::html(View::render('landing/home', [
            'brand'    => (string) Settings::get('brand.name', 'Relay'),
            'partner'  => (string) Settings::get('brand.partner', 'Halcyon'),
            'tgLink'   => $bot !== '' ? "https://t.me/{$bot}" : null,
            'vkLink'   => $vkGroup !== '' ? "https://vk.me/club{$vkGroup}" : null,
            'stats'    => Stats::public(),
            'hours'    => (string) Settings::get('support.hours', 'Ежедневно, 9:00–23:00 МСК'),
            'aiReady'  => Assistant::enabled(),
        ]));
    }

    public static function health(): void
    {
        $db = false;
        try {
            $db = (int) DB::val('SELECT 1') === 1;
        } catch (\Throwable) {
        }
        $storage = is_writable(APP_ROOT . '/storage');
        Response::json([
            'ok'       => $db && $storage,
            'version'  => APP_VERSION,
            'checks'   => [
                'database' => $db,
                'storage'  => $storage,
                'telegram' => Telegram::enabled(),
                'vk'       => Vk::enabled(),
                'ai'       => Assistant::enabled(),
            ],
            'revision' => is_file(APP_ROOT . '/REVISION') ? trim((string) file_get_contents(APP_ROOT . '/REVISION')) : null,
        ], $db && $storage ? 200 : 503);
    }
}

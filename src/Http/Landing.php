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
use Relay\Domain\Avatar;
use Relay\Domain\Consent;
use Relay\Domain\Health;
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
            'legal'    => Consent::links(),
            'operator' => Consent::operator(),
            'voice'    => (string) Settings::get('voice.name', 'Kore'),
        ]));
    }

    /** Generated teammate avatar: /a/<seed>.svg — deterministic, so cached forever. */
    public static function avatar(string $seed): void
    {
        $seed = preg_replace('~\.svg$~', '', $seed);
        if (!preg_match('~^[a-zA-Z0-9_-]{1,64}$~', $seed)) {
            Response::error(404);
            return;
        }
        $etag = '"' . md5($seed) . '"';
        header('Cache-Control: public, max-age=31536000, immutable');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Type: image/svg+xml; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        echo Avatar::svg($seed, 96);
    }

    /** Public status page: live component state + 30-day uptime bars. */
    public static function status(): void
    {
        header('Cache-Control: public, max-age=30');
        if (str_ends_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '.json')) {
            Response::json(['now' => \Relay\Domain\Status::now(), 'ts' => time()]);
            return;
        }
        Response::html(View::render('landing/status', [
            'brand'   => (string) Settings::get('brand.name', 'Relay'),
            'now'     => \Relay\Domain\Status::now(),
            'history' => \Relay\Domain\Status::history(30),
            'stats'   => Stats::public(),
        ]));
    }

    /** Prometheus metrics; disabled unless settings metrics.token is set, then Bearer or ?token= is required. */
    public static function metrics(): void
    {
        $token = (string) Settings::get('metrics.token', '');
        $given = (string) ($_GET['token'] ?? preg_replace('/^Bearer\s+/i', '', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '')));
        if ($token === '' || !hash_equals($token, $given)) {
            Response::error(404);
            return;
        }
        header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
        header('Cache-Control: no-store');
        echo \Relay\Domain\Status::metrics();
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
            'daemons'  => Health::summary(),
            'revision' => is_file(APP_ROOT . '/REVISION') ? trim((string) file_get_contents(APP_ROOT . '/REVISION')) : null,
        ], $db && $storage ? 200 : 503);
    }
}

<?php
declare(strict_types=1);
// Re-registers the Telegram webhook (same as the button in Settings).
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Relay\Channels\Telegram;
use Relay\Core\Config;
use Relay\Core\Settings;

if (!Telegram::enabled()) {
    exit("telegram: no token\n");
}
$secret = (string) Settings::get('telegram.secret', '');
if ($secret === '') {
    Settings::set('telegram.secret', $secret = bin2hex(random_bytes(24)));
}
$res = Telegram::setWebhook(Config::url('hooks/telegram'), $secret);
echo ($res['ok'] ?? false) ? "telegram: webhook set\n" : 'telegram: ' . ($res['description'] ?? 'error') . "\n";

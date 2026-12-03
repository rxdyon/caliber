<?php
declare(strict_types=1);

/**
 * Relay — shared bootstrap for the web app, webhooks and CLI scripts.
 * No framework, no composer: PHP 8.2+, PDO MySQL, curl, mbstring.
 */

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '1.0.0');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Relay\\')) {
        return;
    }
    $file = APP_ROOT . '/src/' . str_replace('\\', '/', substr($class, 6)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_ROOT . '/src/Core/helpers.php';

date_default_timezone_set(Relay\Core\Config::get('timezone', 'Europe/Moscow'));
mb_internal_encoding('UTF-8');

set_exception_handler(static function (Throwable $e): void {
    Relay\Core\Log::error($e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $debug = Relay\Core\Config::get('debug', false);
    echo $debug ? '<pre>' . htmlspecialchars((string) $e) . '</pre>' : 'Internal error. We are on it.';
});

<?php
declare(strict_types=1);

namespace Relay\Core;

final class Response
{
    public static function html(string $html, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
    }

    public static function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function redirect(string $path, ?string $flash = null): void
    {
        if ($flash !== null) {
            Auth::start();
            $_SESSION['flash'] = $flash;
        }
        header('Location: ' . (str_starts_with($path, 'http') ? $path : Config::path($path)), true, 303);
    }

    public static function flash(): ?string
    {
        Auth::start();
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }

    public static function error(int $code): void
    {
        $titles = [403 => 'Нет доступа', 404 => 'Страница не найдена', 405 => 'Метод не поддерживается', 419 => 'Сессия устарела', 429 => 'Слишком много запросов'];
        if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            self::json(['error' => $titles[$code] ?? 'Error'], $code);
            return;
        }
        self::html(View::render('error', ['code' => $code, 'title' => $titles[$code] ?? 'Ошибка']), $code);
    }
}

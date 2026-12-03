<?php
declare(strict_types=1);

namespace Relay\Core;

final class Request
{
    public static function input(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    public static function json(): array
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 1_048_576);
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }
}

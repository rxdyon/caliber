<?php
declare(strict_types=1);

namespace Relay\Core;

/** Tiny curl client. Tests swap it out with Http::fake(). */
final class Http
{
    /** @var null|callable(string,string,array):array */
    private static $fake = null;
    public static array $sent = [];

    public static function fake(?callable $fn): void
    {
        self::$fake = $fn;
        self::$sent = [];
    }

    public static function postJson(string $url, array $data, array $headers = [], int $timeout = 15): array
    {
        return self::send('POST', $url, json_encode($data, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', ...$headers], $timeout);
    }

    public static function postForm(string $url, array $data, int $timeout = 15): array
    {
        return self::send('POST', $url, http_build_query($data), ['Content-Type: application/x-www-form-urlencoded'], $timeout);
    }

    public static function send(string $method, string $url, ?string $body, array $headers = [], int $timeout = 15): array
    {
        if (self::$fake) {
            self::$sent[] = ['url' => $url, 'body' => $body];
            return (self::$fake)($method, $url, ['body' => $body, 'headers' => $headers]);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'relay/' . APP_VERSION,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        return ['code' => $code, 'json' => is_array($json) ? $json : null, 'raw' => is_string($raw) ? $raw : '', 'error' => $err];
    }
}

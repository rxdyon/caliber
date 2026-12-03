<?php
declare(strict_types=1);

namespace Relay\Core;

/**
 * Tiny curl client. Tests swap it out with Http::fake().
 *
 * Speed: one curl handle per host is kept alive between calls, so long-running pollers reuse the
 * TCP+TLS connection (HTTP/2 where available) and an API call costs one round trip instead of three.
 */
final class Http
{
    /** @var null|callable(string,string,array):array */
    private static $fake = null;
    public static array $sent = [];
    /** @var array<string, \CurlHandle> */
    private static array $pool = [];

    public static function fake(?callable $fn): void
    {
        self::$fake = $fn;
        self::$sent = [];
    }

    public static function faked(): bool
    {
        return self::$fake !== null;
    }

    public static function postJson(string $url, array $data, array $headers = [], int $timeout = 15, array $opt = []): array
    {
        return self::send('POST', $url, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ['Content-Type: application/json', ...$headers], $timeout, $opt);
    }

    public static function postForm(string $url, array $data, int $timeout = 15, array $opt = []): array
    {
        return self::send('POST', $url, http_build_query($data), ['Content-Type: application/x-www-form-urlencoded'], $timeout, $opt);
    }

    public static function get(string $url, int $timeout = 15, array $headers = [], array $opt = []): array
    {
        return self::send('GET', $url, null, $headers, $timeout, $opt);
    }

    /** multipart/form-data upload; $fields may contain \CURLFile or ['bytes' => ..., 'name' => ..., 'mime' => ...]. */
    public static function upload(string $url, array $fields, int $timeout = 60, array $opt = []): array
    {
        foreach ($fields as $k => $v) {
            if (is_array($v) && isset($v['bytes'])) {
                $fields[$k] = new \CURLStringFile($v['bytes'], $v['name'] ?? 'file', $v['mime'] ?? 'application/octet-stream');
            }
        }
        return self::send('POST', $url, $fields, [], $timeout, $opt);
    }

    /**
     * @param string|array|null $body
     * @param array{proxy?: string, connect?: int, insecure?: bool, write?: callable, stall?: int} $opt
     */
    public static function send(string $method, string $url, string|array|null $body, array $headers = [], int $timeout = 15, array $opt = []): array
    {
        if (self::$fake) {
            self::$sent[] = ['url' => $url, 'body' => is_array($body) ? json_encode(array_map(static fn($v) => is_object($v) ? '[file]' : $v, $body)) : $body];
            return (self::$fake)($method, $url, ['body' => $body, 'headers' => $headers]) + ['code' => 200, 'json' => null, 'raw' => '', 'error' => ''];
        }
        $host = (string) parse_url($url, PHP_URL_HOST) . '|' . ($opt['proxy'] ?? '');
        $ch = self::$pool[$host] ?? null;
        if ($ch === null) {
            $ch = curl_init();
            if (count(self::$pool) > 16) {
                self::$pool = [];
            }
            self::$pool[$host] = $ch;
        } else {
            curl_reset($ch);
        }
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $opt['connect'] ?? 5,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'relay/' . APP_VERSION,
            CURLOPT_TCP_KEEPALIVE  => 1,
            CURLOPT_TCP_NODELAY    => 1,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2TLS,
            CURLOPT_ENCODING       => '',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_DNS_CACHE_TIMEOUT => 600,
        ]);
        if (!empty($opt['proxy'])) {
            curl_setopt($ch, CURLOPT_PROXY, $opt['proxy']);
        }
        if (!empty($opt['insecure'])) { // GigaChat uses the Russian Ministry CA, which is not in the default bundle
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        }
        if (isset($opt['write']) && is_callable($opt['write'])) {
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, $opt['write']);
        }
        if (!empty($opt['stall'])) { // give up when no byte arrived for N seconds
            curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
            curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, (int) $opt['stall']);
        }
        if ($method === 'GET') {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        if ($err !== '') {
            unset(self::$pool[$host]); // broken connection: start fresh next time
        }
        $json = is_string($raw) && $raw !== '' && ($raw[0] === '{' || $raw[0] === '[') ? json_decode($raw, true) : null;
        return ['code' => $code, 'json' => is_array($json) ? $json : null, 'raw' => is_string($raw) ? $raw : '', 'error' => $err];
    }
}

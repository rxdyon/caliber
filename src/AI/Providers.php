<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Core\Http;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * OpenAI-style chat providers: GigaChat, Cloudflare Workers AI, DeepSeek/OpenAI, OpenRouter.
 * Ported from the Polina bot: keep-alive connections, fast give-up (6 s to connect, 25 s without a byte),
 * optional streaming (SSE) so Telegram can show the answer while it is being written.
 */
final class Providers
{
    public const GIGA_OAUTH = 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth';
    public const GIGA_API = 'https://gigachat.devices.sberbank.ru/api/v1';
    public const MODELS = [
        'giga'   => ['GigaChat-2' => 'Lite · быстрая', 'GigaChat-2-Pro' => 'Pro', 'GigaChat-2-Max' => 'Max'],
        'cf'     => ['@cf/openai/gpt-oss-120b' => 'GPT-OSS 120B', '@cf/google/gemma-4-26b-a4b-it' => 'Gemma 4', '@cf/zai-org/glm-4.7-flash' => 'GLM Flash'],
        'or'     => ['openrouter/free' => 'Авто (free)'],
        'openai' => ['deepseek-chat' => 'DeepSeek Chat'],
    ];

    public static ?string $lastError = null;

    public static function model(string $p): string
    {
        $m = (string) Settings::get("ai.{$p}_model", '');
        if ($p === 'openai') {
            $m = (string) Settings::get('ai.model', '');
        }
        return $m !== '' ? $m : (string) array_key_first(self::MODELS[$p]);
    }

    /** @param callable|null $onDelta receives the accumulated text while streaming */
    public static function chat(string $p, string $system, array $history, ?callable $onDelta = null): ?string
    {
        self::$lastError = null;
        $messages = [['role' => 'system', 'content' => $system], ...$history];
        [$url, $headers, $opt] = match ($p) {
            'giga' => [self::GIGA_API . '/chat/completions', ['Authorization: Bearer ' . (self::gigaToken() ?? '')], ['insecure' => true]],
            'cf'   => ['https://api.cloudflare.com/client/v4/accounts/' . Settings::get('ai.cf_account', '') . '/ai/v1/chat/completions', ['Authorization: Bearer ' . Settings::get('ai.cf_token', '')], self::proxied()],
            'or'   => ['https://openrouter.ai/api/v1/chat/completions', ['Authorization: Bearer ' . Settings::get('ai.or_key', ''), 'X-Title: Relay'], self::proxied()],
            default => [rtrim((string) Settings::get('ai.base_url', 'https://api.deepseek.com/v1'), '/') . '/chat/completions', ['Authorization: Bearer ' . Settings::get('ai.key', '')], Settings::bool('ai.proxy_openai') ? self::proxied() : []],
        };
        if ($p === 'giga' && self::$lastError !== null) {
            return null; // oauth failed
        }
        $body = ['model' => self::model($p), 'messages' => $messages, 'temperature' => 0.3, 'max_tokens' => 900];
        $opt += ['connect' => 6, 'stall' => 25];

        if ($onDelta !== null && !Http::faked()) {
            $text = self::stream($url, $body, $headers, $opt, $onDelta);
        } else {
            $res = Http::postJson($url, $body, $headers, 60, $opt);
            $text = $res['json']['choices'][0]['message']['content'] ?? null;
            if (!is_string($text) || trim($text) === '') {
                $msg = (string) ($res['json']['error']['message'] ?? $res['json']['message'] ?? $res['json']['errors'][0]['message'] ?? ($res['error'] ?: ''));
                self::$lastError = 'HTTP ' . (int) $res['code'] . ($msg !== '' ? ': ' . $msg : '');
                $text = null;
            }
            if ($p === 'giga' && ($res['code'] ?? 0) === 401) {
                Kv::delete('ai.giga_token');
            }
        }
        return $text === null ? null : trim((string) preg_replace('~^\s*<think>.*?</think>\s*~s', '', $text));
    }

    private static function proxied(): array
    {
        $px = (string) Settings::get('ai.proxy', '');
        return $px !== '' && Settings::bool('ai.proxy_all', false) ? ['proxy' => $px] : [];
    }

    /** SSE: "data: {...}" lines with choices[0].delta.content. */
    private static function stream(string $url, array $body, array $headers, array $opt, callable $onDelta): ?string
    {
        $body['stream'] = true;
        $buf = $acc = $err = '';
        $last = 0.0;
        $opt['write'] = static function ($ch, string $chunk) use (&$buf, &$acc, &$err, &$last, $onDelta): int {
            $buf .= $chunk;
            while (($nl = strpos($buf, "\n")) !== false) {
                $line = trim(substr($buf, 0, $nl));
                $buf = substr($buf, $nl + 1);
                if (!str_starts_with($line, 'data:')) {
                    $err .= $line;
                    continue;
                }
                $j = json_decode(trim(substr($line, 5)), true);
                $d = $j['choices'][0]['delta']['content'] ?? null;
                if (is_string($d) && $d !== '') {
                    $acc .= $d;
                    if (microtime(true) - $last > 0.35) { // ~3 updates a second: smooth, and far below Telegram limits
                        $last = microtime(true);
                        if ($onDelta($acc) === false) {
                            return 0;
                        }
                    }
                }
            }
            if ($buf !== '' && $buf[0] === '{') {
                $err .= $buf;
                $buf = '';
            }
            return strlen($chunk);
        };
        $res = Http::postJson($url, $body, $headers, 90, $opt);
        if (trim($acc) !== '') {
            return $acc;
        }
        $j = json_decode($err, true);
        self::$lastError = (string) ($j['error']['message'] ?? $j['message'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
        return null;
    }

    /** GigaChat access token: lives 30 minutes, cached in kv. */
    public static function gigaToken(): ?string
    {
        $cached = (string) Kv::get('ai.giga_token', '');
        if ($cached !== '') {
            [$token, $exp] = explode('|', $cached, 2) + [1 => '0'];
            if ((int) $exp > time() + 60) {
                return $token;
            }
        }
        $res = Http::send('POST', self::GIGA_OAUTH, 'scope=' . rawurlencode((string) Settings::get('ai.giga_scope', 'GIGACHAT_API_PERS')), [
            'Authorization: Basic ' . Settings::get('ai.giga_key', ''),
            'RqUID: ' . self::uuid(),
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], 15, ['insecure' => true, 'connect' => 6]);
        $token = $res['json']['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            self::$lastError = 'GigaChat oauth: ' . (string) ($res['json']['message'] ?? $res['json']['error'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
            return null;
        }
        $exp = (int) ($res['json']['expires_at'] ?? 0);
        $exp = $exp > 10_000_000_000 ? intdiv($exp, 1000) : ($exp ?: time() + 1700);
        Kv::set('ai.giga_token', $token . '|' . $exp);
        return $token;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

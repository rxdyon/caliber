<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Core\Http;
use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Core\Settings;

/**
 * Support assistant. Providers: Gemini (native API) or any OpenAI-compatible endpoint (DeepSeek, OpenAI, local).
 * ai.provider = gemini | openai; when the primary fails, the other configured provider is tried.
 * After repeated failures the assistant pauses itself for a few minutes so customers are not kept waiting.
 */
final class Assistant
{
    public static ?string $lastError = null;

    public static function providers(): array
    {
        $list = [];
        if (Gemini::enabled()) {
            $list[] = 'gemini';
        }
        if ((string) Settings::get('ai.key', '') !== '') {
            $list[] = 'openai';
        }
        $pref = (string) Settings::get('ai.provider', '');
        if (in_array($pref, $list, true)) {
            $list = array_values(array_unique([$pref, ...$list]));
        }
        return $list;
    }

    public static function enabled(): bool
    {
        return Settings::bool('ai.enabled') && self::providers() !== [] && (int) Kv::get('ai.down_until', '0') < time();
    }

    public static function configured(): bool
    {
        return Settings::bool('ai.enabled') && self::providers() !== [];
    }

    public static function system(string $mode): string
    {
        $brand = (string) Settings::get('brand.name', 'Relay');
        $knowledge = trim((string) Settings::get('ai.knowledge', ''));
        $system = match ($mode) {
            'draft' => "Ты помогаешь оператору поддержки {$brand}. Напиши вежливый, конкретный черновик ответа клиенту на его языке, 2–5 предложений. "
                . 'Без приветствия-шаблона, без подписи, без markdown. Если нужен шаг-за-шагом — нумерованный список строками «1) …».',
            'summary' => 'Сожми переписку поддержки в 1–2 предложения для оператора: суть проблемы и что уже сделано. Без markdown.',
            default => "Ты — ИИ-помощник поддержки {$brand}. Отвечай коротко (до 6 предложений), по делу, дружелюбно, на языке клиента, без markdown. "
                . 'Если не уверен или вопрос про оплату, возврат, аккаунт, персональные данные или жалобу — честно скажи и предложи нажать «Позвать оператора». Не выдумывай факты, цены и сроки.',
        };
        if ($knowledge !== '') {
            $system .= "\n\nБаза знаний:\n" . mb_substr($knowledge, 0, 12000);
        }
        return $system;
    }

    /**
     * @param array<int, array{role: string, content: string}> $history
     */
    public static function answer(array $history, string $mode = 'customer'): ?string
    {
        return self::answerWith(self::system($mode), $history);
    }

    /** Same as answer() with a custom system prompt (the staff chat manager builds its own context). */
    public static function answerWith(string $system, array $history): ?string
    {
        if (!self::configured()) {
            return null;
        }
        $history = array_slice($history, -14);
        foreach (self::providers() as $p) {
            $text = $p === 'gemini' ? Gemini::chat($system, $history) : self::openai($system, $history);
            self::$lastError = $p === 'gemini' ? Gemini::$lastError : self::$lastError;
            if ($text !== null) {
                Kv::delete('ai.fails');
                Kv::set('ai.last_ok', time() . '|' . $p);
                return trim((string) preg_replace(['/\*\*(.+?)\*\*/u', '/^#+\s*/mu'], ['$1', ''], $text));
            }
        }
        $fails = (int) Kv::get('ai.fails', '0') + 1;
        Kv::set('ai.fails', $fails);
        Kv::set('ai.last_error', time() . '|' . (self::$lastError ?? 'unknown'));
        if ($fails >= 3) {
            Kv::set('ai.down_until', time() + 300); // pause 5 min, the health check shows why
            Kv::set('ai.fails', 0);
        }
        return null;
    }

    private static function openai(string $system, array $history): ?string
    {
        $px = (string) Settings::get('ai.proxy', '');
        $res = Http::postJson(
            rtrim((string) Settings::get('ai.base_url', 'https://api.deepseek.com/v1'), '/') . '/chat/completions',
            [
                'model'       => (string) Settings::get('ai.model', 'deepseek-chat'),
                'temperature' => 0.3,
                'max_tokens'  => 700,
                'messages'    => [['role' => 'system', 'content' => $system], ...$history],
            ],
            ['Authorization: Bearer ' . Settings::get('ai.key', '')],
            30,
            ['connect' => 4] + (Settings::bool('ai.proxy_openai') && $px !== '' ? ['proxy' => $px] : [])
        );
        $text = $res['json']['choices'][0]['message']['content'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            self::$lastError = (string) ($res['json']['error']['message'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
            Log::error('ai: ' . self::$lastError);
            return null;
        }
        return $text;
    }
}

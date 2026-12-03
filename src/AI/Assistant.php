<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Core\Http;
use Relay\Core\Log;
use Relay\Core\Settings;

/** OpenAI-compatible chat client (DeepSeek, OpenAI, local models). */
final class Assistant
{
    public static function enabled(): bool
    {
        return Settings::bool('ai.enabled') && (string) Settings::get('ai.key', '') !== '';
    }

    /**
     * @param array<int, array{role: string, content: string}> $history
     */
    public static function answer(array $history, string $mode = 'customer'): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $brand = (string) Settings::get('brand.name', 'Relay');
        $knowledge = trim((string) Settings::get('ai.knowledge', ''));
        $system = $mode === 'draft'
            ? "Ты помогаешь оператору поддержки {$brand}. Напиши вежливый, конкретный черновик ответа клиенту на его языке, 2–5 предложений. Без приветствия-шаблона, без подписи, без markdown."
            : "Ты — ИИ-помощник поддержки {$brand}. Отвечай коротко, по делу, дружелюбно, на языке клиента, без markdown. "
              . 'Если не уверен, вопрос про оплату, возврат, аккаунт или жалобу — честно скажи и предложи нажать «Позвать оператора». Не выдумывай факты.';
        if ($knowledge !== '') {
            $system .= "\n\nБаза знаний:\n" . mb_substr($knowledge, 0, 6000);
        }
        $res = Http::postJson(
            rtrim((string) Settings::get('ai.base_url', 'https://api.deepseek.com/v1'), '/') . '/chat/completions',
            [
                'model'       => (string) Settings::get('ai.model', 'deepseek-chat'),
                'temperature' => 0.3,
                'max_tokens'  => 600,
                'messages'    => [['role' => 'system', 'content' => $system], ...array_slice($history, -12)],
            ],
            ['Authorization: Bearer ' . Settings::get('ai.key', '')],
            30
        );
        $text = $res['json']['choices'][0]['message']['content'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            Log::error('ai: ' . ($res['json']['error']['message'] ?? $res['error'] ?? 'HTTP ' . $res['code']));
            return null;
        }
        return trim(preg_replace('/\*\*(.+?)\*\*/u', '$1', $text));
    }
}

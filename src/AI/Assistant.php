<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Core\Settings;

/**
 * Support assistant with a failover chain of providers (ported from the Polina bot):
 *   giga   — GigaChat (Sber), free for individuals, works from Russia without a proxy
 *   cf     — Cloudflare Workers AI (gpt-oss-120b), free tier
 *   gemini — Google Gemini through the relay / proxy
 *   openai — DeepSeek or any OpenAI-compatible API
 *   or     — OpenRouter free models
 *
 * ai.order sets the order (default giga,cf,gemini,openai,or). A provider that just failed on the network
 * is skipped for 3 minutes, one with a rejected key for an hour — answers never wait on a dead provider.
 */
final class Assistant
{
    public const NAMES = ['giga' => 'GigaChat', 'cf' => 'Cloudflare AI', 'gemini' => 'Gemini', 'openai' => 'DeepSeek / OpenAI', 'or' => 'OpenRouter'];
    public const DEFAULT_ORDER = 'giga,cf,gemini,openai,or';

    public static ?string $lastError = null;
    public static ?string $used = null;
    /** @var null|callable(string): (bool|void) streaming callback: receives the accumulated text */
    public static $onDelta = null;

    /** Configured providers in the preferred order (dead ones are still listed). */
    public static function providers(): array
    {
        $order = array_filter(array_map('trim', explode(',', (string) Settings::get('ai.order', self::DEFAULT_ORDER))));
        $pref = (string) Settings::get('ai.provider', '');
        if ($pref !== '') {
            array_unshift($order, $pref);
        }
        $order = array_values(array_unique([...$order, ...array_keys(self::NAMES)]));
        return array_values(array_filter($order, [self::class, 'ready']));
    }

    public static function ready(string $p): bool
    {
        return match ($p) {
            'giga'   => (string) Settings::get('ai.giga_key', '') !== '',
            'cf'     => (string) Settings::get('ai.cf_account', '') !== '' && (string) Settings::get('ai.cf_token', '') !== '',
            'gemini' => Gemini::enabled(),
            'openai' => (string) Settings::get('ai.key', '') !== '',
            'or'     => (string) Settings::get('ai.or_key', '') !== '',
            default  => false,
        };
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
                . 'Один готовый ответ, а не варианты. Обычный связный текст, предложения не нумеруй. Без подписи и markdown. '
                . 'Список — только если это реальные шаги инструкции, каждый пункт с новой строки «1) …».',
            'summary' => 'Сожми переписку поддержки в 1–2 предложения для оператора: суть проблемы и что уже сделано. Без markdown.',
            default => "Ты — ИИ-помощник поддержки {$brand}. Отвечай коротко (до 6 предложений), по делу, дружелюбно, на языке клиента, без markdown. "
                . 'Если не уверен или вопрос про оплату, возврат, аккаунт, персональные данные или жалобу — честно скажи и предложи нажать «Позвать оператора». Не выдумывай факты, цены и сроки.',
        };
        $project = \Relay\Domain\Projects::knowledge();
        if ($project !== '') {
            $system .= "\n\nО проекте (факты, ссылки, правила — опирайся на них):\n" . mb_substr($project, 0, 8000);
        }
        if ($knowledge !== '') {
            $system .= "\n\nБаза знаний:\n" . mb_substr($knowledge, 0, 12000);
        }
        return $system;
    }

    /** @param array<int, array{role: string, content: string}> $history */
    public static function answer(array $history, string $mode = 'customer'): ?string
    {
        return self::answerWith(self::system($mode), $history);
    }

    public static function answerWith(string $system, array $history, ?string $only = null): ?string
    {
        if (!self::configured()) {
            return null;
        }
        $history = array_slice($history, -14);
        $chain = $only !== null ? [$only] : self::providers();
        if ($only === null && count($chain) > 1) {
            $alive = array_values(array_filter($chain, static fn($p) => (int) Kv::get('ai.skip.' . $p, '0') < time()));
            $chain = $alive ?: $chain;
        }
        $errors = [];
        foreach ($chain as $p) {
            $t0 = microtime(true);
            self::$lastError = null;
            try {
                $text = $p === 'gemini' ? Gemini::chat($system, $history) : Providers::chat($p, $system, $history, self::$onDelta);
                if ($p === 'gemini') {
                    self::$lastError = Gemini::$lastError;
                } else {
                    self::$lastError = Providers::$lastError;
                }
            } catch (\Throwable $e) {
                $text = null;
                self::$lastError = $e->getMessage();
            }
            if ($text !== null && trim($text) !== '') {
                self::$used = $p;
                Kv::delete('ai.fails');
                Kv::set('ai.last_ok', time() . '|' . $p . '|' . (int) round((microtime(true) - $t0) * 1000));
                return self::clean($text);
            }
            $err = (string) (self::$lastError ?? 'empty answer');
            $errors[] = self::NAMES[$p] . ': ' . $err;
            Log::error("ai.$p: $err");
            if (preg_match('/timed? ?out|HTTP 5\d\d|HTTP 0|resolve|connect|network|нет связи/iu', $err) || microtime(true) - $t0 > 20) {
                Kv::set('ai.skip.' . $p, time() + 180);
            } elseif (preg_match('/401|403|unauthori[sz]ed|invalid.*key|api key|authentication/iu', $err)) {
                Kv::set('ai.skip.' . $p, time() + 3600);
            }
        }
        self::$lastError = implode(' · ', $errors) ?: 'нет провайдеров';
        if ($only !== null) {
            return null;
        }
        $fails = (int) Kv::get('ai.fails', '0') + 1;
        Kv::set('ai.fails', $fails);
        Kv::set('ai.last_error', time() . '|' . self::$lastError);
        if ($fails >= 3) {
            Kv::set('ai.down_until', time() + 120); // short pause, the health check shows why
            Kv::set('ai.fails', 0);
        }
        return null;
    }

    /** Strips reasoning blocks and markdown the chat clients would show literally. */
    public static function clean(string $text): string
    {
        $text = (string) preg_replace('~<think>.*?</think>\s*~s', '', $text);
        $text = (string) preg_replace(['/\*\*(.+?)\*\*/u', '/^#+\s*/mu', '/^\s*[\*\-]\s+/mu'], ['$1', '', '• '], $text);
        // models sometimes number plain sentences in one line: "1) Привет! 2) Уточните… 3) …" — that is prose, not steps
        if (preg_match('~^\s*1[.)]\s~u', $text) && !str_contains(trim($text), "\n") && preg_match('~\s2[.)]\s~u', $text)) {
            $text = (string) preg_replace('~(^|\s)\d{1,2}[.)]\s+~u', '$1', $text);
        } elseif (preg_match_all('~[^\n]\s+(\d{1,2})\)\s~u', $text) >= 2) {
            $text = (string) preg_replace('~([^\n])\s+(\d{1,2})\)\s~u', "$1\n$2) ", $text); // inline steps → one per line
        }
        return trim((string) preg_replace('~[ \t]{2,}~u', ' ', $text));
    }
}

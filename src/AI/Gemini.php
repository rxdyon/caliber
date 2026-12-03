<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Core\Http;
use Relay\Core\Kv;
use Relay\Core\Log;
use Relay\Core\Settings;

/**
 * Google Gemini client (ported from the Polina bot): text answers, Kore voice (TTS) and voice-note transcription.
 *
 * Google refuses Russian IPs ("User location is not supported"), so requests go through, in order:
 *   ai.gemini_base  — your relay (Vercel fra1 / Cloudflare worker, see deploy/gemini-relay), or
 *   ai.proxy        — socks5h://user:pass@host:port for direct calls,
 *   and finally generativelanguage.googleapis.com directly.
 * The first base that works is remembered, so later calls go straight there.
 */
final class Gemini
{
    public const GOOGLE = 'https://generativelanguage.googleapis.com';
    public const TEXT_MODEL = 'gemini-3.5-flash-lite';
    public const TTS_MODELS = ['gemini-3.8-flash-tts', 'gemini-3.8-flash-lite-tts', 'gemini-2.5-flash-preview-tts'];
    public const VOICES = ['Kore' => 'Kore · ровный, уверенный', 'Aoede' => 'Aoede · лёгкий', 'Leda' => 'Leda · молодой', 'Zephyr' => 'Zephyr · светлый', 'Charon' => 'Charon · низкий', 'Puck' => 'Puck · живой'];

    public static ?string $lastError = null;

    public static function key(): string
    {
        return (string) Settings::get('ai.gemini_key', '');
    }

    public static function enabled(): bool
    {
        return self::key() !== '';
    }

    /** @return list<string> */
    private static function bases(): array
    {
        return array_values(array_unique(array_filter([
            (string) Kv::get('gemini.base_ok', ''),
            rtrim((string) Settings::get('ai.gemini_base', ''), '/'),
            self::GOOGLE,
        ])));
    }

    /** POST {base}/v1beta/models/{model}:generateContent, trying each base. Returns decoded JSON or null. */
    private static function post(string $model, array $body, int $timeout): ?array
    {
        self::$lastError = null;
        foreach (self::bases() as $base) {
            $headers = ['x-goog-api-key: ' . self::key()];
            if (($rs = (string) Settings::get('ai.gemini_relay_secret', '')) !== '' && $base !== self::GOOGLE) {
                $headers[] = 'x-relay-secret: ' . $rs;
            }
            $opt = ['connect' => 4];
            if ($base === self::GOOGLE && ($px = (string) Settings::get('ai.proxy', '')) !== '') {
                $opt['proxy'] = $px;
            }
            $res = Http::postJson($base . '/v1beta/models/' . rawurlencode($model) . ':generateContent', $body, $headers, $timeout, $opt);
            $j = $res['json'];
            if (is_array($j) && isset($j['candidates'])) {
                if (Kv::get('gemini.base_ok') !== $base) {
                    Kv::set('gemini.base_ok', $base);
                }
                return $j;
            }
            $msg = (string) ($j['error']['message'] ?? ($res['error'] ?: 'HTTP ' . $res['code']));
            self::$lastError = mb_substr($msg, 0, 200);
            Log::error('gemini ' . parse_url($base, PHP_URL_HOST) . " $model: " . self::$lastError);
            if (Kv::get('gemini.base_ok') === $base) {
                Kv::delete('gemini.base_ok');
            }
            if (stripos($msg, 'API key') !== false || ($res['code'] >= 400 && $res['code'] < 500 && stripos($msg, 'location') === false && is_array($j))) {
                return $j; // bad key / bad request: another base will not help
            }
        }
        return null;
    }

    /** Speed first: the least thinking each model family allows. */
    private static function thinking(string $model): ?array
    {
        if (str_contains($model, '2.5')) {
            return str_contains($model, 'pro') ? null : ['thinkingBudget' => 0];
        }
        if (preg_match('~gemini-(3|4)~', $model)) {
            $minimal = str_contains($model, 'lite') || str_contains($model, '3.6') || str_contains($model, '3-flash');
            return ['thinkingLevel' => $minimal ? 'MINIMAL' : 'LOW'];
        }
        return null;
    }

    /**
     * @param array<int, array{role: string, content: string}> $history OpenAI-style turns
     */
    public static function chat(string $system, array $history, float $temperature = 0.3, int $maxTokens = 700): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $model = (string) Settings::get('ai.gemini_model', self::TEXT_MODEL) ?: self::TEXT_MODEL;
        $contents = [];
        foreach ($history as $turn) {
            $role = $turn['role'] === 'assistant' ? 'model' : 'user';
            if ($contents && end($contents)['role'] === $role) {
                $contents[array_key_last($contents)]['parts'][0]['text'] .= "\n\n" . $turn['content'];
                continue;
            }
            $contents[] = ['role' => $role, 'parts' => [['text' => $turn['content']]]];
        }
        if (!$contents || $contents[0]['role'] !== 'user') {
            array_unshift($contents, ['role' => 'user', 'parts' => [['text' => '…']]]);
        }
        $gen = ['temperature' => $temperature, 'maxOutputTokens' => $maxTokens];
        if ($t = self::thinking($model)) {
            $gen['thinkingConfig'] = $t;
        }
        $body = ['systemInstruction' => ['parts' => [['text' => $system]]], 'contents' => $contents, 'generationConfig' => $gen];
        $j = self::post($model, $body, 30);
        if ($j !== null && !isset($j['candidates']) && isset($gen['thinkingConfig']) && stripos((string) ($j['error']['message'] ?? ''), 'think') !== false) {
            unset($body['generationConfig']['thinkingConfig']); // model without thinking controls
            $j = self::post($model, $body, 30);
        }
        return self::text($j);
    }

    private static function text(?array $j): ?string
    {
        $parts = $j['candidates'][0]['content']['parts'] ?? [];
        $out = '';
        foreach ($parts as $p) {
            if (empty($p['thought']) && isset($p['text'])) {
                $out .= $p['text'];
            }
        }
        $out = trim($out);
        if ($out === '' && $j !== null) {
            self::$lastError ??= 'empty answer (' . ($j['candidates'][0]['finishReason'] ?? ($j['promptFeedback']['blockReason'] ?? 'unknown')) . ')';
        }
        return $out !== '' ? $out : null;
    }

    /**
     * Text → speech in the Kore voice. Returns WAV bytes (24 kHz mono PCM16) or null.
     * Callers convert to OGG/Opus once and cache by text hash, so a repeated phrase is never synthesised twice.
     */
    public static function speak(string $text, ?string $voice = null, string $style = ''): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $voice = $voice ?: ((string) Settings::get('voice.name', 'Kore') ?: 'Kore');
        $preferred = (string) Settings::get('voice.model', '');
        $models = array_values(array_unique(array_filter([$preferred, ...self::TTS_MODELS])));
        $prompt = $style !== '' ? $style . ': ' . $text : $text;
        foreach ($models as $model) {
            $vc = str_contains($model, '2.5') || str_contains($model, '3.1')
                ? ['prebuiltVoiceConfig' => ['voiceName' => $voice]]
                : ['voice' => $voice];
            $j = self::post($model, [
                'contents'         => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => $vc]],
            ], 40);
            $b64 = (string) ($j['candidates'][0]['content']['parts'][0]['inlineData']['data'] ?? '');
            if ($b64 === '') {
                if ($j === null || stripos((string) self::$lastError, 'API key') !== false) {
                    return null; // unreachable or bad key: other models will not help
                }
                continue;
            }
            $bytes = (string) base64_decode($b64);
            if (!str_starts_with($bytes, 'RIFF')) { // raw PCM 24 kHz → WAV
                $bytes = 'RIFF' . pack('V', 36 + strlen($bytes)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16) . 'data' . pack('V', strlen($bytes)) . $bytes;
            }
            if ($preferred !== $model) {
                Settings::set('voice.model', $model);
            }
            return $bytes;
        }
        return null;
    }

    /** Voice note → text (Gemini understands audio natively). */
    public static function transcribe(string $bytes, string $mime = 'audio/ogg'): ?string
    {
        if (!self::enabled() || $bytes === '' || strlen($bytes) > 15_000_000) {
            return null;
        }
        $model = (string) Settings::get('ai.gemini_model', self::TEXT_MODEL) ?: self::TEXT_MODEL;
        $gen = ['temperature' => 0];
        if ($t = self::thinking($model)) {
            $gen['thinkingConfig'] = $t;
        }
        $j = self::post($model, [
            'contents' => [['role' => 'user', 'parts' => [
                ['text' => 'Дословно расшифруй это голосовое сообщение. Только текст, без комментариев. Если речи нет — ответь «—».'],
                ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($bytes)]],
            ]]],
            'generationConfig' => $gen,
        ], 45);
        $t = self::text($j);
        return $t === null || $t === '—' ? null : $t;
    }
}

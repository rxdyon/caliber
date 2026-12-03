<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * Voice replies in the "Kore" voice, the same pipeline as the Polina bot:
 *   clone  — Yandex SpeechKit base speech (~1 s from Russia) → local OpenVoice timbre service (Kore) → studio FX;
 *   yandex — plain SpeechKit (Masha, friendly) when the clone service is down;
 *   gemini — Gemini TTS Kore when Google is reachable (relay/proxy).
 * Each engine that fails is skipped for 15 minutes, so a dead one never slows a reply down.
 *
 * Speed: nothing is synthesised on the chat path. Voice is generated in a background job, converted
 * once to OGG/Opus and cached by text hash; Telegram's file_id is cached too, so a repeated phrase is
 * re-sent in one API call with no upload at all.
 */
final class Voice
{
    /** Studio chain from Polina: clean lows, warm mids, presence 3–5 kHz, gentle compression, loudness −16 LUFS. */
    public const FX = 'highpass=f=80,lowpass=f=12500,equalizer=f=180:t=q:w=1:g=1.5,equalizer=f=350:t=q:w=1.2:g=-1.5,'
        . 'equalizer=f=3200:t=q:w=1.5:g=2.5,equalizer=f=7000:t=q:w=2:g=-2,acompressor=threshold=-21dB:ratio=2.6:attack=8:release=120:makeup=1.5,'
        . 'loudnorm=I=-16:TP=-1.5:LRA=7';

    public const FX_PROMO = 'silenceremove=start_periods=1:start_threshold=-50dB,aresample=48000:resampler=soxr,highpass=f=70,'
        . 'equalizer=f=200:t=q:w=1:g=1.5,equalizer=f=3500:t=q:w=1.2:g=2,equalizer=f=9000:t=h:w=1:g=1.5,'
        . 'acompressor=threshold=-20dB:ratio=2.5:attack=8:release=120:makeup=2,loudnorm=I=-16:TP=-1.5:LRA=7';

    public static ?string $lastError = null;
    public static ?string $used = null;

    public static function enabled(): bool
    {
        return Settings::bool('voice.enabled') && self::ffmpeg() !== null && self::engines() !== [];
    }

    /** Engines that are configured, in order of preference. */
    public static function engines(): array
    {
        $out = [];
        $yandex = (string) Settings::get('voice.yandex_key', '') !== '';
        if ($yandex && self::cloneUrl() !== '') {
            $out[] = 'clone';
        }
        if ($yandex) {
            $out[] = 'yandex';
        }
        if (Gemini::enabled()) {
            $out[] = 'gemini';
        }
        $pref = (string) Settings::get('voice.engine', '');
        if ($pref !== '' && in_array($pref, $out, true)) {
            $out = array_values(array_unique([$pref, ...$out]));
        }
        return $out;
    }

    public const ENGINES = ['clone' => 'Kore (клон тембра на сервере)', 'yandex' => 'Яндекс SpeechKit', 'gemini' => 'Gemini TTS'];

    private static function cloneUrl(): string
    {
        return rtrim((string) Settings::get('voice.clone_url', 'http://127.0.0.1:8790'), '/');
    }

    public static function ffmpeg(): ?string
    {
        static $bin = false;
        if ($bin === false) {
            $bin = null;
            foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $f) {
                if (is_executable($f)) {
                    $bin = $f;
                    break;
                }
            }
        }
        return $bin;
    }

    private static function dir(): string
    {
        $d = APP_ROOT . '/storage/voice';
        is_dir($d) || @mkdir($d, 0775, true);
        return $d;
    }

    /** Text without markup, links and emoji — what the voice should actually read. */
    public static function speakable(string $html): string
    {
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('~https?://\S+~u', '', $t);
        $t = preg_replace('~[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]~u', '', (string) $t);
        return trim((string) preg_replace('~\s+~u', ' ', (string) $t));
    }

    public static function hash(string $text): string
    {
        return md5(mb_strtolower($text) . '|' . Settings::get('voice.name', 'Kore') . '|' . Settings::get('voice.style', '') . '|' . (self::engines()[0] ?? ''));
    }

    /** Returns the path to a cached .ogg (Opus 48 kHz mono) or null. */
    public static function synth(string $text): ?string
    {
        $text = mb_substr(self::speakable($text), 0, 900);
        if ($text === '' || self::ffmpeg() === null) {
            return null;
        }
        $ogg = self::dir() . '/' . self::hash($text) . '.ogg';
        if (is_file($ogg) && filesize($ogg) > 500) {
            return $ogg;
        }
        self::$lastError = null;
        foreach (self::engines() as $engine) {
            if ((int) Kv::get('voice.down.' . $engine, '0') > time()) {
                continue;
            }
            $t0 = microtime(true);
            [$raw, $ext, $fx] = match ($engine) {
                'clone'  => [self::cloned($text), 'wav', self::FX_PROMO],
                'yandex' => [self::yandex($text), 'mp3', self::FX],
                'gemini' => [Gemini::speak($text, null, (string) Settings::get('voice.style', '')), 'wav', self::FX_PROMO],
            };
            if ($raw !== null && strlen($raw) > 1500 && self::encode($raw, $ext, $fx, $ogg)) {
                self::$used = $engine;
                Kv::set('voice.last_ok', time() . '|' . $engine . '|' . (int) round((microtime(true) - $t0) * 1000));
                self::prune();
                return $ogg;
            }
            self::$lastError = $engine . ': ' . (self::$lastError ?? ($engine === 'gemini' ? (Gemini::$lastError ?? 'нет ответа') : 'нет ответа'));
            // a slow clone (busy CPU) only steps aside for a minute; a dead engine for 15
            Kv::set('voice.down.' . $engine, (string) (time() + (str_contains((string) self::$lastError, 'нет связи') || $engine !== 'clone' ? 900 : 60)));
        }
        return null;
    }

    private static function encode(string $raw, string $ext, string $fx, string $ogg): bool
    {
        $tmp = $ogg . '.' . bin2hex(random_bytes(3)) . '.' . $ext;
        file_put_contents($tmp, $raw);
        $part = $ogg . '.part.ogg';
        $cmd = escapeshellarg((string) self::ffmpeg()) . ' -y -loglevel error -i ' . escapeshellarg($tmp)
            . ' -af ' . escapeshellarg($fx) . ' -c:a libopus -b:a 64k -ar 48000 -ac 1 -application audio ' . escapeshellarg($part) . ' 2>&1';
        exec($cmd, $out, $rc);
        @unlink($tmp);
        if ($rc !== 0 || !is_file($part)) {
            self::$lastError = 'ffmpeg: ' . mb_substr(implode(' ', $out), 0, 120);
            return false;
        }
        return rename($part, $ogg);
    }

    /** Yandex SpeechKit v3 → MP3 bytes. */
    public static function yandex(string $text): ?string
    {
        $body = [
            'text' => $text,
            'hints' => [['voice' => (string) Settings::get('voice.yandex_voice', 'masha')], ['role' => (string) Settings::get('voice.yandex_role', 'friendly')]],
            'outputAudioSpec' => ['containerAudio' => ['containerAudioType' => 'MP3']],
            'loudnessNormalizationType' => 'LUFS',
        ];
        $h = ['Content-Type: application/json', 'Authorization: Api-Key ' . Settings::get('voice.yandex_key', '')];
        if (preg_match('/^b1[a-z0-9]{15,22}$/i', $f = (string) Settings::get('voice.yandex_folder', ''))) {
            $h[] = 'x-folder-id: ' . $f;
        }
        $ch = curl_init('https://tts.api.cloud.yandex.net/tts/v3/utteranceSynthesis');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $h,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 3]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!is_string($raw) || $code >= 400) {
            self::$lastError = 'SpeechKit HTTP ' . $code . ' ' . mb_substr((string) (json_decode((string) $raw, true)['message'] ?? ''), 0, 100);
            return null;
        }
        $mp3 = '';
        // the answer is a stream of JSON objects with base64 audio chunks
        foreach (preg_split('/(?<=\})\s*(?=\{)/', trim($raw)) ?: [] as $chunk) {
            $j = json_decode($chunk, true);
            $d = $j['result']['audioChunk']['data'] ?? $j['audioChunk']['data'] ?? null;
            is_string($d) && $mp3 .= base64_decode($d);
        }
        return $mp3 !== '' ? $mp3 : null;
    }

    /** SpeechKit base speech → local OpenVoice service that moves it to the Kore timbre → WAV bytes. */
    private static function cloned(string $text): ?string
    {
        $base = self::yandex($text);
        if ($base === null) {
            return null;
        }
        $ch = curl_init(self::cloneUrl() . '/convert');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $base, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'], CURLOPT_TIMEOUT => (int) Settings::get('voice.clone_timeout', 8), CURLOPT_CONNECTTIMEOUT => 1]);
        $wav = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code !== 200 || !is_string($wav) || strlen($wav) < 2000) {
            self::$lastError = 'клон голоса: ' . ($code ?: 'нет связи');
            return null;
        }
        return $wav;
    }

    /** Sends a voice note to a contact. Returns true on success. */
    public static function sendTo(array $contact, string $text, array $extra = []): bool
    {
        $speak = self::speakable($text);
        $h = self::hash($speak);
        if ($contact['channel'] === 'telegram') {
            Telegram::call('sendChatAction', ['chat_id' => $contact['external_id'], 'action' => 'record_voice'], 5);
            if (($fid = Kv::get('voice.fid.' . $h)) !== null) {
                if (Telegram::sendMedia($contact['external_id'], ['type' => 'voice', 'file_id' => $fid], '', $extra) !== null) {
                    return true;
                }
            }
            $file = self::synth($speak);
            if ($file === null) {
                return false;
            }
            $res = Telegram::upload($contact['external_id'], 'voice', (string) file_get_contents($file), 'voice.ogg', 'audio/ogg', $extra);
            if (isset($res['voice']['file_id'])) {
                Kv::set('voice.fid.' . $h, $res['voice']['file_id']);
                return true;
            }
            return false;
        }
        if ($contact['channel'] === 'vk') {
            $file = self::synth($speak);
            $att = $file ? Vk::uploadFor((int) $contact['external_id'], 'voice', (string) file_get_contents($file), 'voice.ogg') : null;
            return $att !== null && Vk::send($contact['external_id'], '', null, $att) !== null;
        }
        return false;
    }

    /** Keeps the cache under ~300 files. */
    private static function prune(): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        $files = glob(self::dir() . '/*.ogg') ?: [];
        if (count($files) <= 300) {
            return;
        }
        usort($files, static fn($a, $b) => filemtime($a) <=> filemtime($b));
        foreach (array_slice($files, 0, count($files) - 300) as $f) {
            @unlink($f);
        }
    }
}

<?php
declare(strict_types=1);

namespace Relay\AI;

use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Kv;
use Relay\Core\Settings;

/**
 * Voice replies in the Gemini "Kore" voice (same voice and studio chain as the Polina bot).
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

    public static function enabled(): bool
    {
        return Settings::bool('voice.enabled') && Gemini::enabled() && self::ffmpeg() !== null;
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
        return md5(mb_strtolower($text) . '|' . Settings::get('voice.name', 'Kore') . '|' . Settings::get('voice.style', ''));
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
        $wav = Gemini::speak($text, null, (string) Settings::get('voice.style', ''));
        if ($wav === null) {
            return null;
        }
        $tmp = $ogg . '.' . bin2hex(random_bytes(3)) . '.wav';
        file_put_contents($tmp, $wav);
        $cmd = escapeshellarg((string) self::ffmpeg()) . ' -y -loglevel error -i ' . escapeshellarg($tmp)
            . ' -af ' . escapeshellarg(self::FX) . ' -c:a libopus -b:a 48k -ar 48000 -ac 1 -application voip ' . escapeshellarg($ogg . '.part.ogg') . ' 2>&1';
        exec($cmd, $out, $rc);
        @unlink($tmp);
        if ($rc !== 0 || !is_file($ogg . '.part.ogg')) {
            return null;
        }
        rename($ogg . '.part.ogg', $ogg);
        self::prune();
        return $ogg;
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

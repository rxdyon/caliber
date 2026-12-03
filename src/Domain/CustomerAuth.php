<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Bot\CustomerBot;
use Relay\Bot\Texts;
use Relay\Channels\Telegram;
use Relay\Channels\Vk;
use Relay\Core\Config;
use Relay\Core\DB;
use Relay\Core\Settings;

/**
 * Website sign-in for customers through the messenger they already use — no passwords.
 * 1. The page asks for a login: we create token + poll_key (10 minutes).
 * 2. The customer opens t.me/<bot>?start=login_<token> or vk.me/club<id>?ref=login_<token>.
 * 3. The bot asks «Это вы?» → «Да». 4. The page polls with poll_key and receives a session cookie.
 * The token alone is useless: only the browser holding poll_key gets the session.
 */
final class CustomerAuth
{
    public const COOKIE = 'relay_me';
    private const TTL = 600;

    public static function start(string $ip, string $ua): array
    {
        $token = bin2hex(random_bytes(16));
        $poll = bin2hex(random_bytes(16));
        DB::q('DELETE FROM customer_logins WHERE expires_at < NOW() - INTERVAL 1 DAY');
        DB::insert('customer_logins', [
            'token' => $token, 'poll_key' => $poll, 'ip' => mb_substr($ip, 0, 45), 'user_agent' => mb_substr($ua, 0, 255),
            'expires_at' => date('Y-m-d H:i:s', time() + self::TTL),
        ]);
        return ['poll' => $poll, 'links' => self::links($token), 'ttl' => self::TTL];
    }

    public static function links(string $token): array
    {
        $out = [];
        $bot = ltrim((string) Settings::get('telegram.bot_username', ''), '@');
        if ($bot !== '' && Telegram::enabled()) {
            $out['telegram'] = "https://t.me/{$bot}?start=login_{$token}";
        }
        $gid = (int) Settings::get('vk.group_id', '0');
        if ($gid && Vk::enabled()) {
            $out['vk'] = "https://vk.me/club{$gid}?ref=login_{$token}";
        }
        return $out;
    }

    /** The bot got the login link: ask the customer to confirm. */
    public static function ask(array $contact, string $token): void
    {
        $row = DB::row("SELECT * FROM customer_logins WHERE token = ? AND status = 'pending' AND expires_at > NOW()", [$token]);
        $l = $contact['lang'];
        if (!$row) {
            CustomerBot::say($contact, Texts::get('login.expired', [], $l));
            return;
        }
        DB::q('UPDATE customer_logins SET contact_id = ?, channel = ? WHERE token = ?', [$contact['id'], $contact['channel'], $token]);
        $html = Texts::get('login.ask', ['ua' => Telegram::escape(self::device((string) $row['user_agent']))], $l);
        $yes = Texts::get('btn.login_yes', [], $l);
        $no = Texts::get('btn.login_no', [], $l);
        CustomerBot::say($contact, $html, match ($contact['channel']) {
            'telegram' => ['telegram' => ['reply_markup' => ['inline_keyboard' => [[
                ['text' => $yes, 'callback_data' => "login:{$token}:1", 'style' => 'success'],
                ['text' => $no, 'callback_data' => "login:{$token}:0"],
            ]]]]],
            'vk' => ['vk' => ['inline' => true, 'buttons' => [[
                ['action' => ['type' => 'callback', 'label' => $yes, 'payload' => json_encode(['login' => $token, 'ok' => 1])], 'color' => 'positive'],
                ['action' => ['type' => 'callback', 'label' => $no, 'payload' => json_encode(['login' => $token, 'ok' => 0])], 'color' => 'secondary'],
            ]]]],
            default => [],
        });
    }

    /** «Да» / «Нет» in the bot. Returns a short toast. */
    public static function decide(array $contact, string $token, bool $ok): string
    {
        $n = DB::q(
            "UPDATE customer_logins SET status = ? WHERE token = ? AND contact_id = ? AND status = 'pending' AND expires_at > NOW()",
            [$ok ? 'confirmed' : 'denied', $token, $contact['id']]
        )->rowCount();
        $text = Texts::get($n ? ($ok ? 'login.ok' : 'login.denied') : 'login.expired', [], $contact['lang']);
        CustomerBot::say($contact, $text, $n && $ok && $contact['channel'] === 'telegram' ? ['telegram' => \Relay\Channels\Telegram::effect('fire', $contact['external_id'])] : []);
        return strip_tags($text);
    }

    /** Browser polling. Returns 'pending' | 'denied' | 'expired' | contact id on success. */
    public static function poll(string $pollKey): string|int
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $pollKey)) {
            return 'expired';
        }
        $row = DB::row('SELECT * FROM customer_logins WHERE poll_key = ?', [$pollKey]);
        if (!$row || strtotime((string) $row['expires_at']) < time() || $row['status'] === 'used') {
            return 'expired';
        }
        if ($row['status'] !== 'confirmed') {
            return $row['status'];
        }
        if (DB::q("UPDATE customer_logins SET status = 'used' WHERE token = ? AND status = 'confirmed'", [$row['token']])->rowCount() !== 1) {
            return 'expired';
        }
        return (int) $row['contact_id'];
    }

    public static function open(int $contactId, string $ip, string $ua): void
    {
        $raw = bin2hex(random_bytes(32));
        DB::insert('customer_sessions', ['id' => hash('sha256', $raw), 'contact_id' => $contactId, 'ip' => mb_substr($ip, 0, 45), 'user_agent' => mb_substr($ua, 0, 255)]);
        self::cookie($raw, time() + 86400 * 30);
    }

    public static function current(): ?array
    {
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
            return null;
        }
        $id = hash('sha256', $raw);
        $s = DB::row('SELECT * FROM customer_sessions WHERE id = ? AND last_seen_at > NOW() - INTERVAL 30 DAY', [$id]);
        if (!$s) {
            return null;
        }
        if (strtotime((string) $s['last_seen_at']) < time() - 300) {
            DB::q('UPDATE customer_sessions SET last_seen_at = NOW() WHERE id = ?', [$id]);
        }
        $c = Contacts::find((int) $s['contact_id']);
        return $c && !$c['is_blocked'] ? $c : null;
    }

    public static function logout(bool $everywhere = false): void
    {
        $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/', $raw)) {
            $id = hash('sha256', $raw);
            if ($everywhere && ($cid = DB::val('SELECT contact_id FROM customer_sessions WHERE id = ?', [$id]))) {
                DB::q('DELETE FROM customer_sessions WHERE contact_id = ?', [$cid]);
            }
            DB::q('DELETE FROM customer_sessions WHERE id = ?', [$id]);
        }
        self::cookie('', time() - 3600);
    }

    private static function cookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires' => $expires, 'path' => Config::path(''),
            'secure' => str_starts_with((string) Config::get('app.url', ''), 'https://'),
            'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    /** "Chrome · Windows" from a user agent — enough for «это вы?». */
    public static function device(string $ua): string
    {
        $b = match (true) {
            str_contains($ua, 'YaBrowser') => 'Яндекс Браузер', str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Firefox') => 'Firefox', str_contains($ua, 'Chrome') => 'Chrome', str_contains($ua, 'Safari') => 'Safari', default => 'браузер',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS', str_contains($ua, 'Android') => 'Android', str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux', default => '',
        };
        return trim($b . ($os ? ' · ' . $os : ''));
    }
}

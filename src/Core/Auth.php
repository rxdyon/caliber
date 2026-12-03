<?php
declare(strict_types=1);

namespace Relay\Core;

/** Panel sessions, CSRF protection and role checks. */
final class Auth
{
    public const RANK = ['agent' => 1, 'manager' => 2, 'admin' => 3, 'owner' => 4];
    private static ?array $agent = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
            return;
        }
        $secure = str_starts_with((string) Config::get('app.url', ''), 'https://');
        session_name('relay_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => Config::path(''),
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_save_path(APP_ROOT . '/storage/sessions');
        if (!is_dir(APP_ROOT . '/storage/sessions')) {
            @mkdir(APP_ROOT . '/storage/sessions', 0770, true);
        }
        session_start();
    }

    public static function agent(): ?array
    {
        if (self::$agent !== null) {
            return self::$agent;
        }
        self::start();
        $id = (int) ($_SESSION['agent_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $a = DB::row('SELECT * FROM agents WHERE id = ? AND is_active = 1', [$id]);
        if (!$a || ($_SESSION['pw'] ?? '') !== substr((string) $a['password_hash'], -12)) {
            unset($_SESSION['agent_id']); // password changed: invalidate older sessions
            return null;
        }
        if (empty($a['last_seen_at']) || strtotime($a['last_seen_at']) < time() - 60) {
            DB::q('UPDATE agents SET last_seen_at = NOW() WHERE id = ?', [$id]);
        }
        return self::$agent = $a;
    }

    public static function setAgent(?array $a): void
    {
        self::$agent = $a;
    }

    public static function attempt(string $login, string $password, string $ip): ?array
    {
        $a = DB::row('SELECT * FROM agents WHERE login = ? AND is_active = 1', [$login]);
        if (!$a || !$a['password_hash'] || !password_verify($password, $a['password_hash'])) {
            Audit::log(null, 'login_failed', $login, $ip);
            return null;
        }
        if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
            DB::q('UPDATE agents SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $a['id']]);
            $a = DB::row('SELECT * FROM agents WHERE id = ?', [$a['id']]);
        }
        self::login($a);
        Audit::log((int) $a['id'], 'login', '', $ip);
        return $a;
    }

    public static function login(array $a): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION['agent_id'] = (int) $a['id'];
        $_SESSION['pw'] = substr((string) $a['password_hash'], -12);
        self::$agent = $a;
    }

    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        session_destroy();
        self::$agent = null;
    }

    public static function can(string $role, ?array $a = null): bool
    {
        $a ??= self::agent();
        return $a !== null && (self::RANK[$a['role']] ?? 0) >= (self::RANK[$role] ?? 99);
    }

    public static function csrf(): string
    {
        self::start();
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }

    public static function checkCsrf(?string $token): bool
    {
        self::start();
        return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }
}

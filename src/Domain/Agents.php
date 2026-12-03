<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\Auth;
use Relay\Core\DB;

final class Agents
{
    public const ROLES = ['agent', 'manager', 'admin', 'owner'];
    public const ROLE_LABELS = ['agent' => 'Оператор', 'manager' => 'Менеджер', 'admin' => 'Администратор', 'owner' => 'Владелец'];

    public static function find(int $id): ?array
    {
        return DB::row('SELECT * FROM agents WHERE id = ?', [$id]);
    }

    public static function byTelegram(int $telegramId): ?array
    {
        return DB::row('SELECT * FROM agents WHERE telegram_id = ? AND is_active = 1', [$telegramId]);
    }

    public static function byVk(int $vkId): ?array
    {
        return $vkId > 0 ? DB::row('SELECT * FROM agents WHERE vk_id = ? AND is_active = 1', [$vkId]) : null;
    }

    /** Seniors (manager and above) may step into anyone's ticket; operators work only their own. */
    public static function isSenior(array $agent): bool
    {
        return (\Relay\Core\Auth::RANK[$agent['role']] ?? 0) >= \Relay\Core\Auth::RANK['manager'];
    }

    public static function create(string $name, string $role, ?string $login = null, ?string $password = null, ?int $telegramId = null): array
    {
        $id = DB::insert('agents', [
            'number'        => self::nextNumber(),
            'avatar_seed'   => bin2hex(random_bytes(6)),
            'name'          => mb_substr(trim($name), 0, 80),
            'role'          => in_array($role, self::ROLES, true) ? $role : 'agent',
            'login'         => $login !== null ? mb_strtolower(trim($login)) : null,
            'password_hash' => $password !== null ? password_hash($password, PASSWORD_DEFAULT) : null,
            'telegram_id'   => $telegramId,
        ]);
        return self::find($id);
    }

    /** Public staff number: #001, #002 … never reused, so customers can quote it. */
    public static function nextNumber(): int
    {
        return (int) DB::val('SELECT COALESCE(MAX(number), 0) + 1 FROM agents');
    }

    public static function tag(array $agent): string
    {
        return '#' . str_pad((string) ($agent['number'] ?? $agent['id']), 3, '0', STR_PAD_LEFT);
    }

    /** "Дмитрий · #001" — how customers see the agent. */
    public static function publicName(array $agent): string
    {
        return $agent['name'] . ' · ' . self::tag($agent);
    }

    public static function avatarUrl(array $agent): string
    {
        return \Relay\Core\Config::url('a/' . ($agent['avatar_seed'] ?: 'agent' . $agent['id']) . '.svg');
    }

    public static function setPassword(int $id, string $password): void
    {
        DB::q('UPDATE agents SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
    }

    /** An actor can only manage people strictly below their own rank. */
    public static function canManage(array $actor, array $target): bool
    {
        return (Auth::RANK[$actor['role']] ?? 0) > (Auth::RANK[$target['role']] ?? 0);
    }

    public static function canGrant(array $actor, string $role): bool
    {
        return (Auth::RANK[$actor['role']] ?? 0) > (Auth::RANK[$role] ?? 99);
    }

    public static function all(): array
    {
        return DB::all(
            "SELECT a.*,
                    (SELECT COUNT(*) FROM messages m WHERE m.agent_id = a.id AND m.author = 'agent' AND m.is_internal = 0) AS replies,
                    (SELECT COUNT(*) FROM tickets t WHERE t.assignee_id = a.id AND t.status <> 'closed') AS open_tickets,
                    (SELECT ROUND(AVG(t.rating), 1) FROM tickets t WHERE t.assignee_id = a.id AND t.rating IS NOT NULL) AS rating
             FROM agents a ORDER BY a.is_active DESC, FIELD(a.role, 'owner', 'admin', 'manager', 'agent'), a.name"
        );
    }
}

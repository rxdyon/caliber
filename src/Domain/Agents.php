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

    public static function create(string $name, string $role, ?string $login = null, ?string $password = null, ?int $telegramId = null): array
    {
        $id = DB::insert('agents', [
            'name'          => mb_substr(trim($name), 0, 80),
            'role'          => in_array($role, self::ROLES, true) ? $role : 'agent',
            'login'         => $login !== null ? mb_strtolower(trim($login)) : null,
            'password_hash' => $password !== null ? password_hash($password, PASSWORD_DEFAULT) : null,
            'telegram_id'   => $telegramId,
        ]);
        return self::find($id);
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

<?php
declare(strict_types=1);

namespace Relay\Domain;

use Relay\Core\DB;

final class Invites
{
    public static function create(string $purpose, ?string $role, ?int $agentId, ?int $createdBy, int $hours): string
    {
        $token = bin2hex(random_bytes(16));
        DB::insert('invites', [
            'token'      => $token,
            'purpose'    => $purpose,
            'role'       => $role,
            'agent_id'   => $agentId,
            'created_by' => $createdBy,
            'expires_at' => date('Y-m-d H:i:s', time() + $hours * 3600),
        ]);
        return $token;
    }

    /** Returns the invite if it exists, is unused and not expired. */
    public static function valid(string $token, string $purpose): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        return DB::row('SELECT * FROM invites WHERE token = ? AND purpose = ? AND used_at IS NULL AND expires_at > NOW()', [$token, $purpose]);
    }

    public static function consume(string $token, int $agentId): bool
    {
        return DB::q('UPDATE invites SET used_at = NOW(), used_by = ? WHERE token = ? AND used_at IS NULL', [$agentId, $token])->rowCount() === 1;
    }

    public static function active(): array
    {
        return DB::all("SELECT i.*, a.name AS creator FROM invites i LEFT JOIN agents a ON a.id = i.created_by
                        WHERE i.purpose = 'invite' AND i.used_at IS NULL AND i.expires_at > NOW() ORDER BY i.created_at DESC");
    }
}

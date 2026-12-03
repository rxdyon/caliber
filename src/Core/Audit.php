<?php
declare(strict_types=1);

namespace Relay\Core;

final class Audit
{
    public static function log(?int $agentId, string $action, string $details = '', ?string $ip = null): void
    {
        try {
            DB::insert('audit', [
                'agent_id' => $agentId,
                'action'   => $action,
                'details'  => mb_substr($details, 0, 500),
                'ip'       => $ip,
            ]);
        } catch (\Throwable $e) {
            Log::error('audit: ' . $e->getMessage());
        }
    }
}

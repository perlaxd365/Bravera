<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Models\AgentAuditLog;

class AuditService
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $actor,
        string $action,
        ?string $entityType = null,
        ?string $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $ip = null,
    ): AgentAuditLog {
        return AgentAuditLog::create([
            'actor' => $actor,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before' => $before,
            'after' => $after,
            'ip' => $ip,
        ]);
    }
}

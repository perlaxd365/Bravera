<?php

namespace App\Modules\AiManager\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Presencia del agente local.
 *
 * Producción no puede saber si la laptop está encendida; el agente deja un
 * latido en caché y el modo degradado consulta si sigue vigente.
 */
class AgentPresence
{
    private const KEY = 'ai_manager:agent_heartbeat';

    public function heartbeat(string $agentId): array
    {
        $ttl = max((int) config('ai_manager.agent.lease_seconds', 180) * 2, 120);

        $payload = [
            'agent_id' => $agentId,
            'at' => now()->toIso8601String(),
        ];

        Cache::put(self::KEY, $payload, $ttl);

        return ['ok' => true, ...$payload, 'ttl_seconds' => $ttl];
    }

    public function current(): ?array
    {
        $heartbeat = Cache::get(self::KEY);

        return is_array($heartbeat) ? $heartbeat : null;
    }

    public function isOnline(): bool
    {
        return $this->current() !== null;
    }
}

<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Models\AgentMemory;
use App\Modules\AiManager\Models\WaConversation;

class MemoryService
{
    /**
     * @return array<string, mixed>
     */
    public function get(int $conversationId): array
    {
        $memory = AgentMemory::query()->where('wa_conversation_id', $conversationId)->first();

        return [
            'conversation_id' => $conversationId,
            'summary' => $memory?->summary,
            'facts' => $memory?->facts ?? [],
            'version' => $memory?->version ?? 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function put(int $conversationId, ?string $summary, array $facts = []): array
    {
        $conversation = WaConversation::query()->findOrFail($conversationId);

        $memory = AgentMemory::query()->updateOrCreate(
            ['wa_conversation_id' => $conversation->id],
            [
                'summary' => $summary,
                'facts' => $facts,
                'version' => (int) (AgentMemory::query()
                    ->where('wa_conversation_id', $conversation->id)
                    ->value('version') ?? 0) + 1,
            ],
        );

        return [
            'conversation_id' => $conversation->id,
            'summary' => $memory->summary,
            'facts' => $memory->facts,
            'version' => $memory->version,
        ];
    }
}

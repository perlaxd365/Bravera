<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Entrega de trabajo al agente local con leases.
 *
 * El agente que corre en la laptop "reclama" mensajes pendientes. Si se cae a
 * mitad de un trabajo, el lease vence y otro ciclo lo reintenta; el
 * `wa_message_id` único evita procesar dos veces el mismo mensaje.
 */
class InboxLeaseService
{
    /**
     * @return array{count: int, items: array<int, array<string, mixed>>}
     */
    public function claim(string $agentId, int $limit = 5): array
    {
        $limit = min(max($limit, 1), 20);
        $leaseSeconds = max((int) config('ai_manager.agent.lease_seconds', 180), 30);

        $runs = DB::transaction(function () use ($agentId, $limit, $leaseSeconds): Collection {
            $now = now();

            $runs = AgentRun::query()
                ->where('status', RunStatus::PENDING->value)
                ->where(function ($query) use ($now) {
                    $query->whereNull('lease_until')
                        ->orWhere('lease_until', '<=', $now);
                })
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            foreach ($runs as $run) {
                $run->update([
                    'status' => RunStatus::PROCESSING,
                    'lease_owner' => $agentId,
                    'lease_until' => $now->copy()->addSeconds($leaseSeconds),
                    'attempts' => $run->attempts + 1,
                    'started_at' => $run->started_at ?? $now,
                    'error' => null,
                ]);
            }

            return $runs;
        });

        return [
            'count' => $runs->count(),
            'items' => $runs->map(fn (AgentRun $run) => $this->payload($run))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AgentRun $run): array
    {
        $message = WaMessage::query()
            ->with(['conversation.contact', 'conversation.memory'])
            ->find($run->wa_message_id);

        if ($message === null) {
            return ['run_id' => $run->id, 'message' => null];
        }

        $conversation = $message->conversation;
        $contact = $conversation?->contact;

        $history = WaMessage::query()
            ->where('wa_conversation_id', $message->wa_conversation_id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse()
            ->map(fn (WaMessage $historyMessage) => [
                'id' => $historyMessage->id,
                'direction' => $historyMessage->direction->value,
                'type' => $historyMessage->type,
                'body' => $historyMessage->body,
                'at' => $historyMessage->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'run_id' => $run->id,
            'attempts' => $run->attempts,
            'message' => [
                'id' => $message->id,
                'wa_message_id' => $message->wa_message_id,
                'type' => $message->type,
                'body' => $message->body,
                'media' => $message->media,
                'received_at' => $message->created_at?->toIso8601String(),
            ],
            'contact' => $contact ? [
                'wa_id' => $contact->wa_id,
                'name' => $contact->name,
                'role' => $contact->role->value,
                'is_admin' => $contact->isAdmin(),
                'opt_in' => $contact->opt_in,
            ] : null,
            'conversation' => $conversation ? [
                'id' => $conversation->id,
                'mode' => $conversation->mode->value,
                'status' => $conversation->status,
                'window_expires_at' => $conversation->window_expires_at?->toIso8601String(),
                'within_service_window' => $conversation->isWithinServiceWindow(),
            ] : null,
            'history' => $history,
            'memory' => $conversation?->memory ? [
                'summary' => $conversation->memory->summary,
                'facts' => $conversation->memory->facts,
                'version' => $conversation->memory->version,
            ] : null,
        ];
    }
}

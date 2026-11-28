<?php

namespace App\Modules\AiManager\Jobs;

use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\OutboxService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Respuesta de cortesía si el agente local no atendió a tiempo.
 *
 * Es la red de seguridad del modo degradado: producción sigue funcionando
 * aunque la laptop esté apagada, pero sin inventar respuestas comerciales.
 */
class EnsureOfflineReplyJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(OutboxService $outbox): void
    {
        if (! config('ai_manager.agent.offline_reply_enabled', true)) {
            return;
        }

        $message = WaMessage::query()->with('conversation')->find($this->messageId);

        if ($message === null || $message->direction !== MessageDirection::INBOUND) {
            return;
        }

        $conversation = $message->conversation;

        if ($conversation === null || $conversation->mode !== ConversationMode::COMMERCIAL) {
            return;
        }

        $run = AgentRun::query()->where('wa_message_id', $message->id)->first();

        if ($run === null || $run->status !== RunStatus::PENDING) {
            return;
        }

        $alreadyAnswered = WaMessage::query()
            ->where('wa_conversation_id', $conversation->id)
            ->where('direction', MessageDirection::OUTBOUND->value)
            ->where('created_at', '>=', $message->created_at)
            ->exists();

        if ($alreadyAnswered) {
            return;
        }

        $outbox->reply($message, (string) config('ai_manager.agent.offline_reply'));
    }
}

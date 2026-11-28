<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Enums\ContactRole;
use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Jobs\EnsureOfflineReplyJob;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaContact;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Guarda en la base de datos los eventos que llegan de WhatsApp.
 *
 * El webhook debe responder rápido y ser idempotente: Meta reintenta las
 * entregas, así que cada mensaje se deduplica por su `wa_message_id`.
 */
class InboxService
{
    /**
     * @param  array{messages: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>}  $normalized
     */
    public function ingest(array $normalized, bool $scheduleOfflineReply = true): void
    {
        foreach ($normalized['statuses'] as $status) {
            $this->applyStatus($status);
        }

        foreach ($normalized['messages'] as $message) {
            $this->ingestMessage($message, $scheduleOfflineReply);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function ingestMessage(array $message, bool $scheduleOfflineReply): void
    {
        $waId = (string) ($message['from'] ?? '');
        $waMessageId = (string) ($message['wa_message_id'] ?? '');

        if ($waId === '' || $waMessageId === '') {
            return;
        }

        if (WaMessage::query()->where('wa_message_id', $waMessageId)->exists()) {
            return;
        }

        DB::transaction(function () use ($message, $waId, $waMessageId, $scheduleOfflineReply) {
            $contact = $this->upsertContact($waId, $message['name'] ?? null);
            $conversation = $this->conversationFor($contact);
            $receivedAt = $message['timestamp'] ?? now();

            $stored = WaMessage::create([
                'wa_conversation_id' => $conversation->id,
                'wa_message_id' => $waMessageId,
                'direction' => MessageDirection::INBOUND,
                'type' => (string) ($message['type'] ?? 'text'),
                'body' => $message['body'] ?? null,
                'media' => $message['media'] ?? null,
                'status' => MessageStatus::RECEIVED,
                'raw' => $message['raw'] ?? null,
            ]);

            $conversation->update([
                'window_expires_at' => now()->addHours((int) config('ai_manager.whatsapp.service_window_hours', 24)),
                'last_message_at' => $receivedAt,
                'message_count' => $conversation->message_count + 1,
                'status' => $conversation->status === 'closed' ? 'open' : $conversation->status,
            ]);

            $contact->update(['last_message_at' => $receivedAt]);

            if ($contact->is_personal || in_array($conversation->status, ['handoff', 'closed'], true)) {
                return;
            }

            AgentRun::firstOrCreate(
                ['wa_message_id' => $stored->id],
                ['status' => RunStatus::PENDING],
            );

            if ($scheduleOfflineReply) {
                $this->scheduleOfflineReply($stored, $conversation);
            }
        });
    }

    private function upsertContact(string $waId, ?string $name): WaContact
    {
        $role = $this->resolveRole($waId);
        $contact = WaContact::firstOrCreate(
            ['wa_id' => $waId],
            [
                'phone' => $waId,
                'name' => $name,
                'role' => $role,
                'is_authorized' => $role === ContactRole::ADMIN,
            ],
        );

        $changes = [];

        if (is_string($name) && $name !== '' && $contact->name !== $name) {
            $changes['name'] = $name;
        }

        if ($role === ContactRole::ADMIN && (! $contact->is_authorized || $contact->role !== ContactRole::ADMIN)) {
            $changes['role'] = ContactRole::ADMIN;
            $changes['is_authorized'] = true;
        }

        $personalNumbers = (array) config('ai_manager.agent.personal_numbers', []);

        if (in_array($waId, $personalNumbers, true) && ! $contact->is_personal) {
            $changes['is_personal'] = true;
        }

        if ($changes !== []) {
            $contact->update($changes);
        }

        return $contact;
    }

    private function resolveRole(string $waId): ContactRole
    {
        $adminNumbers = (array) config('ai_manager.whatsapp.admin_numbers', []);

        return in_array($waId, $adminNumbers, true) || in_array('+'.$waId, $adminNumbers, true)
            ? ContactRole::ADMIN
            : ContactRole::CUSTOMER;
    }

    private function conversationFor(WaContact $contact): WaConversation
    {
        $mode = $contact->role->conversationMode();

        return WaConversation::firstOrCreate(
            [
                'wa_contact_id' => $contact->id,
                'mode' => $mode->value,
            ],
            [
                'status' => 'open',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function applyStatus(array $status): void
    {
        $waMessageId = (string) ($status['wa_message_id'] ?? '');

        if ($waMessageId === '') {
            return;
        }

        $message = WaMessage::query()
            ->where('wa_message_id', $waMessageId)
            ->where('direction', MessageDirection::OUTBOUND->value)
            ->first();

        if ($message === null) {
            return;
        }

        $map = [
            'sent' => MessageStatus::SENT,
            'delivered' => MessageStatus::DELIVERED,
            'read' => MessageStatus::READ,
            'failed' => MessageStatus::FAILED,
        ];

        $newStatus = $map[(string) ($status['status'] ?? '')] ?? null;

        if ($newStatus === null) {
            return;
        }

        $timestamps = [
            MessageStatus::SENT->value => 'sent_at',
            MessageStatus::DELIVERED->value => 'delivered_at',
            MessageStatus::READ->value => 'read_at',
        ];

        $attributes = ['status' => $newStatus];

        if (isset($timestamps[$newStatus->value])) {
            $attributes[$timestamps[$newStatus->value]] = now();
        }

        $message->update($attributes);
    }

    private function scheduleOfflineReply(WaMessage $message, WaConversation $conversation): void
    {
        if (! config('ai_manager.agent.offline_reply_enabled', true)) {
            return;
        }

        if ($conversation->mode !== ConversationMode::COMMERCIAL) {
            return;
        }

        try {
            EnsureOfflineReplyJob::dispatch($message->id)
                ->delay(now()->addSeconds((int) config('ai_manager.agent.offline_reply_delay_seconds', 90)));
        } catch (\Throwable $exception) {
            Log::warning('No se pudo programar la respuesta de cortesía de WhatsApp.', [
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }
    }
}

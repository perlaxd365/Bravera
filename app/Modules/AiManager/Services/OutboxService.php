<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use App\Modules\AiManager\Jobs\SendWhatsAppMessageJob;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\WhatsApp\CloudApiClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Envía respuestas por WhatsApp y registra cada intento.
 *
 * El envío real siempre ocurre en una cola: un webhook nunca debe bloquearse
 * esperando a la Graph API ni perder una respuesta si Meta está lento.
 */
class OutboxService
{
    public function __construct(
        private readonly CloudApiClient $client,
    ) {}

    public function reply(WaMessage $inbound, string $body): WaMessage
    {
        return $this->queue($inbound->conversation, $body);
    }

    public function queue(WaConversation $conversation, string $body): WaMessage
    {
        return $this->queueOutbound($conversation, 'text', $body, null);
    }

    public function queueImage(WaConversation $conversation, string $imageUrl, ?string $caption = null): WaMessage
    {
        return $this->queueOutbound($conversation, 'image', $caption, ['link' => $imageUrl]);
    }

    /**
     * @param  array<int, array{text: string}>  $bodyParameters
     */
    public function queueTemplate(WaConversation $conversation, string $template, string $language, array $bodyParameters = []): WaMessage
    {
        return $this->queueOutbound($conversation, 'template', null, [
            'template' => $template,
            'language' => $language,
            'parameters' => $bodyParameters,
        ]);
    }

    public function queueImageFile(WaConversation $conversation, string $path, ?string $caption = null, string $mime = 'image/jpeg'): WaMessage
    {
        return $this->queueOutbound($conversation, 'image', $caption, ['path' => $path, 'mime' => $mime]);
    }

    /**
     * @param  array<int, array{id: string, title: string}>  $buttons
     */
    public function queueButtons(WaConversation $conversation, string $body, array $buttons, ?string $imageUrl = null, ?string $footer = null, ?string $videoUrl = null): WaMessage
    {
        return $this->queueOutbound($conversation, 'interactive', $body, [
            'kind' => 'buttons',
            'buttons' => $buttons,
            'image' => $imageUrl,
            'video' => $videoUrl,
            'footer' => $footer,
        ]);
    }

    /**
     * @param  array<int, array{title: string, rows: array<int, array{id: string, title: string, description?: string}>}>  $sections
     */
    public function queueList(WaConversation $conversation, string $body, string $buttonText, array $sections, ?string $headerText = null, ?string $footer = null): WaMessage
    {
        return $this->queueOutbound($conversation, 'interactive', $body, [
            'kind' => 'list',
            'button_text' => $buttonText,
            'sections' => $sections,
            'header_text' => $headerText,
            'footer' => $footer,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $media
     */
    private function queueOutbound(WaConversation $conversation, string $type, ?string $body, ?array $media): WaMessage
    {
        $message = WaMessage::create([
            'wa_conversation_id' => $conversation->id,
            'direction' => MessageDirection::OUTBOUND,
            'type' => $type,
            'body' => $body,
            'media' => $media,
            'status' => MessageStatus::QUEUED,
        ]);

        $conversation->update([
            'last_message_at' => now(),
            'message_count' => $conversation->message_count + 1,
        ]);

        SendWhatsAppMessageJob::dispatch($message->id);

        return $message;
    }

    public function deliver(WaMessage $message): void
    {
        if ($message->status === MessageStatus::SENT || $message->wa_message_id !== null) {
            return;
        }

        $conversation = $message->conversation()->with('contact')->first();
        $contact = $conversation?->contact;

        if ($conversation === null || $contact === null) {
            return;
        }

        $type = $message->type;
        $body = trim((string) $message->body);
        $media = is_array($message->media) ? $message->media : [];

        if ($type === 'text' && $body === '') {
            $message->update([
                'status' => MessageStatus::SKIPPED,
                'error' => 'Mensaje sin contenido.',
            ]);

            return;
        }

        if ($type === 'image' && blank($media['link'] ?? null) && blank($media['path'] ?? null)) {
            $message->update([
                'status' => MessageStatus::SKIPPED,
                'error' => 'Imagen sin origen.',
            ]);

            return;
        }

        if (config('ai_manager.dry_run', false)) {
            $message->update([
                'status' => MessageStatus::SENT,
                'sent_at' => now(),
                'raw' => ['dry_run' => true, 'to' => $contact->wa_id, 'type' => $type, 'body' => $body],
                'error' => null,
            ]);

            Log::info('WhatsApp dry-run: mensaje no enviado a Meta.', ['message_id' => $message->id]);

            return;
        }

        try {
            $numberKey = $this->numberKey($conversation);
            $to = $contact->wa_id;

            if ($type === 'interactive') {
                $kind = (string) ($media['kind'] ?? 'buttons');

                if ($kind === 'list') {
                    $result = $this->client->sendList(
                        $numberKey,
                        $to,
                        $body,
                        (string) ($media['button_text'] ?? 'Elegir'),
                        is_array($media['sections'] ?? null) ? $media['sections'] : [],
                        isset($media['header_text']) ? (string) $media['header_text'] : null,
                        isset($media['footer']) ? (string) $media['footer'] : null,
                    );
                } else {
                    $result = $this->client->sendButtons(
                        $numberKey,
                        $to,
                        $body,
                        is_array($media['buttons'] ?? null) ? $media['buttons'] : [],
                        isset($media['image']) ? (string) $media['image'] : null,
                        isset($media['header_text']) ? (string) $media['header_text'] : null,
                        isset($media['footer']) ? (string) $media['footer'] : null,
                        isset($media['video']) ? (string) $media['video'] : null,
                    );
                }
            } elseif ($type === 'image') {
                if (filled($media['link'] ?? null)) {
                    $result = $this->client->sendImage($numberKey, $to, (string) $media['link'], $body !== '' ? $body : null);
                } else {
                    $mediaId = $this->client->uploadMedia($numberKey, (string) $media['path'], (string) ($media['mime'] ?? 'image/jpeg'));
                    $result = $this->client->sendImageById($numberKey, $to, $mediaId, $body !== '' ? $body : null);
                }
            } elseif ($type === 'template') {
                $result = $this->client->sendTemplate(
                    $numberKey,
                    $to,
                    (string) ($media['template'] ?? ''),
                    (string) ($media['language'] ?? 'es'),
                    is_array($media['parameters'] ?? null) ? $media['parameters'] : [],
                );
            } else {
                $result = $this->client->sendText($numberKey, $to, $body);
            }

            $message->update([
                'status' => MessageStatus::SENT,
                'wa_message_id' => $result['wa_message_id'] ?? $message->wa_message_id,
                'sent_at' => now(),
                'raw' => $result['raw'],
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            $message->update([
                'status' => MessageStatus::FAILED,
                'error' => Str::limit($exception->getMessage(), 1000),
            ]);

            Log::warning('Falló el envío de un mensaje de WhatsApp.', [
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);

            throw $exception;
        }
    }

    public function markRead(WaMessage $inbound): void
    {
        $waMessageId = (string) $inbound->wa_message_id;

        if ($waMessageId === '') {
            return;
        }

        try {
            $conversation = $inbound->conversation;
            $this->client->markRead($this->numberKey($conversation), $waMessageId);
        } catch (Throwable $exception) {
            Log::info('No se pudo marcar como leído el mensaje de WhatsApp.', [
                'message_id' => $inbound->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function numberKey(WaConversation $conversation): string
    {
        return $conversation->mode === ConversationMode::ADMIN ? 'admin' : 'commercial';
    }
}

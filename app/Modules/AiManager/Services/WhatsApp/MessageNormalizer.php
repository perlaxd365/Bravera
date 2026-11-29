<?php

namespace App\Modules\AiManager\Services\WhatsApp;

use Carbon\CarbonImmutable;

/**
 * Convierte el payload de Meta en una estructura plana y estable.
 *
 * El formato de WhatsApp mezcla mensajes, estados de entrega y metadatos en
 * varios niveles. Aquí se normaliza una sola vez para que la ingesta y el
 * agente no dependan de la forma exacta del webhook.
 */
class MessageNormalizer
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{messages: array<int, array<string, mixed>>, statuses: array<int, array<string, mixed>>}
     */
    public function normalize(array $payload): array
    {
        $messages = [];
        $statuses = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);

                if (! is_array($value) || $value === []) {
                    continue;
                }

                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                $names = $this->contactNames($value);

                foreach ((array) ($value['messages'] ?? []) as $message) {
                    if (! is_array($message)) {
                        continue;
                    }

                    $normalized = $this->normalizeMessage($message, $phoneNumberId, $names);

                    if ($normalized !== null) {
                        $messages[] = $normalized;
                    }
                }

                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    if (! is_array($status)) {
                        continue;
                    }

                    $statuses[] = [
                        'wa_message_id' => (string) ($status['id'] ?? ''),
                        'status' => (string) ($status['status'] ?? ''),
                        'recipient' => (string) ($status['recipient_id'] ?? ''),
                        'timestamp' => $this->timestamp($status['timestamp'] ?? null),
                        'phone_number_id' => $phoneNumberId,
                    ];
                }
            }
        }

        return ['messages' => $messages, 'statuses' => $statuses];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $names
     * @return array<string, mixed>|null
     */
    private function normalizeMessage(array $message, string $phoneNumberId, array $names): ?array
    {
        $waMessageId = (string) ($message['id'] ?? '');
        $from = (string) ($message['from'] ?? '');

        if ($waMessageId === '' || $from === '') {
            return null;
        }

        $type = (string) ($message['type'] ?? 'text');
        [$body, $media] = $this->extractContent($message, $type);

        return [
            'wa_message_id' => $waMessageId,
            'from' => $from,
            'name' => $names[$from] ?? null,
            'type' => $type,
            'body' => $body,
            'media' => $media,
            'timestamp' => $this->timestamp($message['timestamp'] ?? null),
            'phone_number_id' => $phoneNumberId,
            'raw' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, string>
     */
    private function contactNames(array $value): array
    {
        $names = [];

        foreach ((array) ($value['contacts'] ?? []) as $contact) {
            $waId = (string) ($contact['wa_id'] ?? '');

            if ($waId !== '') {
                $names[$waId] = (string) ($contact['profile']['name'] ?? '');
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{0: ?string, 1: ?array<string, mixed>}
     */
    private function extractContent(array $message, string $type): array
    {
        return match ($type) {
            'text' => [(string) ($message['text']['body'] ?? ''), null],

            'button' => [(string) ($message['button']['text'] ?? ''), null],

            'interactive' => $this->interactiveContent($message),

            'image', 'video', 'document', 'audio', 'sticker' => [
                $this->mediaCaption($message, $type),
                $this->mediaPayload($message, $type),
            ],

            'location' => [
                trim(implode(' ', array_filter([
                    (string) ($message['location']['name'] ?? ''),
                    (string) ($message['location']['address'] ?? ''),
                ]))) ?: 'Ubicación compartida',
                $message['location'] ?? null,
            ],

            'reaction' => [(string) ($message['reaction']['emoji'] ?? ''), $message['reaction'] ?? null],

            'contacts' => ['Contacto compartido', $message['contacts'] ?? null],

            default => [null, $message[$type] ?? null],
        };
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function interactiveContent(array $message): array
    {
        $interactive = is_array($message['interactive'] ?? null) ? $message['interactive'] : null;
        $reply = null;

        if (is_array($interactive)) {
            $reply = $interactive['button_reply'] ?? $interactive['list_reply'] ?? null;
        }

        $title = is_array($reply) ? (string) ($reply['title'] ?? '') : '';
        $id = is_array($reply) ? (string) ($reply['id'] ?? '') : '';
        $body = $id !== '' ? trim($title.' ['.$id.']') : $title;

        return [$body, $interactive];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function mediaCaption(array $message, string $type): ?string
    {
        $caption = $message[$type]['caption'] ?? null;

        if (is_string($caption) && trim($caption) !== '') {
            return $caption;
        }

        $filename = $message[$type]['filename'] ?? null;

        return is_string($filename) && $filename !== '' ? $filename : null;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function mediaPayload(array $message, string $type): array
    {
        $payload = (array) ($message[$type] ?? []);

        return array_filter([
            'type' => $type,
            'id' => $payload['id'] ?? null,
            'mime_type' => $payload['mime_type'] ?? null,
            'filename' => $payload['filename'] ?? null,
            'caption' => $payload['caption'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        if (is_numeric($value)) {
            return CarbonImmutable::createFromTimestampUTC((int) $value);
        }

        return CarbonImmutable::now();
    }
}

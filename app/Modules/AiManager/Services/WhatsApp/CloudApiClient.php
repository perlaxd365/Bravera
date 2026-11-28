<?php

namespace App\Modules\AiManager\Services\WhatsApp;

use App\Modules\AiManager\Exceptions\WhatsAppException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de WhatsApp Business Cloud API.
 *
 * Solo cubre lo que necesita el agente: enviar texto, enviar plantilla y
 * marcar como leído. Cada número (comercial/admin) tiene su propio
 * phone_number_id y token.
 */
class CloudApiClient
{
    /**
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendText(string $numberKey, string $to, string $body): array
    {
        $body = trim($body);

        if ($body === '') {
            throw new WhatsAppException('No se puede enviar un mensaje vacío.');
        }

        $max = (int) config('ai_manager.whatsapp.max_text_length', 4096);

        if (mb_strlen($body) > $max) {
            $body = mb_substr($body, 0, $max);
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, string>>  $bodyParameters
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendTemplate(string $numberKey, string $to, string $template, string $language, array $bodyParameters = []): array
    {
        $components = [];

        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(
                    fn (array $parameter) => ['type' => 'text', 'text' => $parameter['text'] ?? ''],
                    $bodyParameters,
                ),
            ];
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                'components' => $components,
            ],
        ]);
    }

    public function markRead(string $numberKey, string $waMessageId): void
    {
        $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $waMessageId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    private function send(string $numberKey, array $payload): array
    {
        [$phoneNumberId, $token] = $this->credentials($numberKey);

        $response = Http::withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post($this->endpoint($phoneNumberId), $payload);

        if ($response->failed()) {
            throw new WhatsAppException('WhatsApp Cloud API rechazó el envío.', [
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);
        }

        $raw = (array) $response->json();

        return [
            'wa_message_id' => $raw['messages'][0]['id'] ?? null,
            'raw' => $raw,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function credentials(string $numberKey): array
    {
        $number = (array) config("ai_manager.whatsapp.numbers.{$numberKey}", []);

        $phoneNumberId = trim((string) ($number['phone_number_id'] ?? ''));
        $token = trim((string) ($number['token'] ?? ''));

        if ($phoneNumberId === '' || $token === '') {
            throw new WhatsAppException("El número de WhatsApp '{$numberKey}' no está configurado.");
        }

        return [$phoneNumberId, $token];
    }

    private function endpoint(string $phoneNumberId): string
    {
        $base = rtrim((string) config('ai_manager.whatsapp.api_base', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('ai_manager.whatsapp.graph_version', 'v21.0'), '/');

        return "{$base}/{$version}/{$phoneNumberId}/messages";
    }

    private function normalizeRecipient(string $to): string
    {
        return ltrim(preg_replace('/[^0-9]/', '', $to) ?? '', '+');
    }
}

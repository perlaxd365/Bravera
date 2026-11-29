<?php

namespace App\Modules\AiManager\Services\WhatsApp;

use App\Modules\AiManager\Exceptions\WhatsAppException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de WhatsApp Business Cloud API.
 *
 * Cubre lo que necesita el agente: texto, plantilla, imágenes, descarga de
 * medios y marcado de leído. Cada número (comercial/admin) tiene su propio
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

    /**
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendImage(string $numberKey, string $to, string $imageUrl, ?string $caption = null): array
    {
        $image = ['link' => $imageUrl];

        if (is_string($caption) && trim($caption) !== '') {
            $image['caption'] = mb_substr(trim($caption), 0, 1024);
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'image',
            'image' => $image,
        ]);
    }

    /**
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendImageById(string $numberKey, string $to, string $mediaId, ?string $caption = null): array
    {
        $image = ['id' => $mediaId];

        if (is_string($caption) && trim($caption) !== '') {
            $image['caption'] = mb_substr(trim($caption), 0, 1024);
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'image',
            'image' => $image,
        ]);
    }

    /**
     * Tarjeta interactiva con imagen/texto y hasta 3 botones de respuesta.
     *
     * @param  array<int, array{id: string, title: string}>  $buttons
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendButtons(
        string $numberKey,
        string $to,
        string $body,
        array $buttons,
        ?string $imageUrl = null,
        ?string $headerText = null,
        ?string $footer = null,
        ?string $videoUrl = null,
    ): array {
        $interactive = [
            'type' => 'button',
            'body' => ['text' => mb_substr(trim($body), 0, 1024)],
            'action' => [
                'buttons' => array_values(array_map(
                    fn (array $button) => [
                        'type' => 'reply',
                        'reply' => [
                            'id' => mb_substr((string) $button['id'], 0, 256),
                            'title' => mb_substr((string) $button['title'], 0, 20),
                        ],
                    ],
                    array_slice($buttons, 0, 3),
                )),
            ],
        ];

        if (is_string($videoUrl) && $videoUrl !== '') {
            $interactive['header'] = ['type' => 'video', 'video' => ['link' => $videoUrl]];
        } elseif (is_string($imageUrl) && $imageUrl !== '') {
            $interactive['header'] = ['type' => 'image', 'image' => ['link' => $imageUrl]];
        } elseif (is_string($headerText) && trim($headerText) !== '') {
            $interactive['header'] = ['type' => 'text', 'text' => mb_substr(trim($headerText), 0, 60)];
        }

        if (is_string($footer) && trim($footer) !== '') {
            $interactive['footer'] = ['text' => mb_substr(trim($footer), 0, 60)];
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    /**
     * Lista interactiva (hasta 10 filas por sección).
     *
     * @param  array<int, array{title: string, rows: array<int, array{id: string, title: string, description?: string}>}>  $sections
     * @return array{wa_message_id: ?string, raw: array<string, mixed>}
     */
    public function sendList(
        string $numberKey,
        string $to,
        string $body,
        string $buttonText,
        array $sections,
        ?string $headerText = null,
        ?string $footer = null,
    ): array {
        $interactive = [
            'type' => 'list',
            'body' => ['text' => mb_substr(trim($body), 0, 1024)],
            'action' => [
                'button' => mb_substr(trim($buttonText), 0, 20),
                'sections' => array_values(array_map(
                    fn (array $section) => [
                        'title' => mb_substr((string) $section['title'], 0, 24),
                        'rows' => array_values(array_map(
                            fn (array $row) => array_filter([
                                'id' => mb_substr((string) $row['id'], 0, 200),
                                'title' => mb_substr((string) $row['title'], 0, 24),
                                'description' => isset($row['description'])
                                    ? mb_substr((string) $row['description'], 0, 72)
                                    : null,
                            ], fn ($value) => $value !== null),
                            array_slice($section['rows'] ?? [], 0, 10),
                        )),
                    ],
                    array_slice($sections, 0, 10),
                )),
            ],
        ];

        if (is_string($headerText) && trim($headerText) !== '') {
            $interactive['header'] = ['type' => 'text', 'text' => mb_substr(trim($headerText), 0, 60)];
        }

        if (is_string($footer) && trim($footer) !== '') {
            $interactive['footer'] = ['text' => mb_substr(trim($footer), 0, 60)];
        }

        return $this->send($numberKey, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizeRecipient($to),
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    public function uploadMedia(string $numberKey, string $filePath, string $mime = 'image/jpeg'): string
    {
        [$phoneNumberId, $token] = $this->credentials($numberKey);

        if (! is_file($filePath)) {
            throw new WhatsAppException('No se encontró el archivo a subir.');
        }

        $handle = fopen($filePath, 'rb');

        if ($handle === false) {
            throw new WhatsAppException('No se pudo abrir el archivo a subir.');
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(60)
                ->attach('file', $handle, basename($filePath))
                ->post($this->mediaEndpoint($phoneNumberId), [
                    'messaging_product' => 'whatsapp',
                    'type' => $mime,
                ]);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($response->failed()) {
            throw new WhatsAppException('WhatsApp rechazó la subida de la imagen.', [
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);
        }

        $mediaId = (string) ($response->json('id') ?? '');

        if ($mediaId === '') {
            throw new WhatsAppException('WhatsApp no devolvió el id de la imagen subida.');
        }

        return $mediaId;
    }

    /**
     * @return array{bytes: string, mime: string, size: int}
     */
    public function downloadMedia(string $numberKey, string $mediaId): array
    {
        [, $token] = $this->credentials($numberKey);

        $meta = Http::withToken($token)
            ->acceptJson()
            ->timeout(30)
            ->get($this->graphUrl($mediaId));

        if ($meta->failed()) {
            throw new WhatsAppException('WhatsApp no devolvió la información del archivo.', [
                'status' => $meta->status(),
            ]);
        }

        $url = (string) ($meta->json('url') ?? '');
        $mime = (string) ($meta->json('mime_type') ?? 'application/octet-stream');

        if ($url === '') {
            throw new WhatsAppException('WhatsApp no devolvió la URL del archivo.');
        }

        $binary = Http::withToken($token)
            ->timeout(60)
            ->get($url);

        if ($binary->failed()) {
            throw new WhatsAppException('No se pudo descargar el archivo de WhatsApp.', [
                'status' => $binary->status(),
            ]);
        }

        $bytes = $binary->body();

        return [
            'bytes' => $bytes,
            'mime' => $mime,
            'size' => strlen($bytes),
        ];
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
            ->post($this->messagesEndpoint($phoneNumberId), $payload);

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

    private function messagesEndpoint(string $phoneNumberId): string
    {
        return $this->graphUrl($phoneNumberId.'/messages');
    }

    private function mediaEndpoint(string $phoneNumberId): string
    {
        return $this->graphUrl($phoneNumberId.'/media');
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim((string) config('ai_manager.whatsapp.api_base', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('ai_manager.whatsapp.graph_version', 'v21.0'), '/');

        return "{$base}/{$version}/".ltrim($path, '/');
    }

    private function normalizeRecipient(string $to): string
    {
        return ltrim(preg_replace('/[^0-9]/', '', $to) ?? '', '+');
    }
}

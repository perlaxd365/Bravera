<?php

namespace App\Modules\AiManager\Services;

use App\Modules\AiManager\Enums\ConversationMode;
use App\Modules\AiManager\Exceptions\WhatsAppException;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\WhatsApp\CloudApiClient;

/**
 * Descarga y guarda las imágenes que envía el cliente (capturas de pago).
 *
 * Se guardan en storage privado con un hash SHA-256 para detectar una misma
 * captura reutilizada. El agente recibe además el base64 para que el modelo de
 * visión pueda leerla.
 */
class MediaService
{
    public function __construct(
        private readonly CloudApiClient $client,
    ) {}

    /**
     * @return array{path: string, hash: string, mime: string, size: int, base64: string}
     */
    public function download(WaMessage $message): array
    {
        $media = is_array($message->media) ? $message->media : [];
        $mediaId = (string) ($media['id'] ?? '');

        if ($mediaId === '') {
            throw new WhatsAppException('El mensaje no tiene un archivo descargable.');
        }

        $conversation = $message->conversation;

        if ($conversation === null) {
            throw new WhatsAppException('El mensaje no tiene conversación.');
        }

        $numberKey = $conversation->mode === ConversationMode::ADMIN ? 'admin' : 'commercial';
        $file = $this->client->downloadMedia($numberKey, $mediaId);

        $max = (int) config('ai_manager.vision.max_image_bytes', 5_000_000);

        if ($file['size'] > $max) {
            throw new WhatsAppException('La imagen supera el tamaño máximo permitido.');
        }

        $hash = hash('sha256', $file['bytes']);
        $directory = storage_path('app/ai-vouchers');

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $path = $directory.'/'.$hash.'.'.$this->extension($file['mime']);

        if (! is_file($path)) {
            file_put_contents($path, $file['bytes']);
        }

        $message->update([
            'media' => array_merge($media, [
                'path' => $path,
                'hash' => $hash,
                'mime' => $file['mime'],
                'size' => $file['size'],
            ]),
        ]);

        return [
            'path' => $path,
            'hash' => $hash,
            'mime' => $file['mime'],
            'size' => $file['size'],
            'base64' => base64_encode($file['bytes']),
        ];
    }

    private function extension(string $mime): string
    {
        return match (true) {
            str_contains($mime, 'jpeg'), str_contains($mime, 'jpg') => 'jpg',
            str_contains($mime, 'png') => 'png',
            str_contains($mime, 'webp') => 'webp',
            str_contains($mime, 'pdf') => 'pdf',
            default => 'bin',
        };
    }
}

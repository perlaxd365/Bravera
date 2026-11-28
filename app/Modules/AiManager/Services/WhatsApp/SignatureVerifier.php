<?php

namespace App\Modules\AiManager\Services\WhatsApp;

/**
 * Verifica la autenticidad de los webhooks de Meta.
 *
 * Meta firma cada POST con HMAC-SHA256 del cuerpo crudo usando el App Secret.
 * Sin esta comprobación cualquiera podría inyectar mensajes falsos. Si no hay
 * secreto configurado, la verificación falla de forma cerrada cuando
 * `require_signature` está activo.
 */
class SignatureVerifier
{
    public function verify(string $payload, ?string $signatureHeader): bool
    {
        $secret = trim((string) config('ai_manager.whatsapp.app_secret'));
        $required = (bool) config('ai_manager.whatsapp.require_signature', true);

        if ($secret === '') {
            return ! $required;
        }

        if (! is_string($signatureHeader) || ! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $payload, $secret);

        return hash_equals($expected, $signatureHeader);
    }
}

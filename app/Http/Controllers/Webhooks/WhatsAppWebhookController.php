<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Modules\AiManager\Services\InboxService;
use App\Modules\AiManager\Services\WhatsApp\MessageNormalizer;
use App\Modules\AiManager\Services\WhatsApp\SignatureVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook de WhatsApp Business Cloud API.
 *
 * Meta exige dos pasos: un GET de verificación al registrar el webhook y un
 * POST firmado por cada evento. La firma se verifica sobre el cuerpo crudo;
 * después el mensaje se persiste y se responde 200 para que Meta no reintente.
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly SignatureVerifier $signature,
        private readonly MessageNormalizer $normalizer,
        private readonly InboxService $inbox,
    ) {}

    public function verify(Request $request): Response
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        $expected = (string) config('ai_manager.whatsapp.verify_token');

        if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::warning('Verificación de webhook de WhatsApp rechazada.', [
            'mode' => $mode,
            'ip' => $request->ip(),
        ]);

        return response('Forbidden', 403);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $raw = $request->getContent();

        if (! $this->signature->verify($raw, $request->header('X-Hub-Signature-256'))) {
            Log::warning('Webhook de WhatsApp con firma inválida.', ['ip' => $request->ip()]);

            return response()->json(['ok' => false], 401);
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($payload) && ($payload['object'] ?? null) === 'whatsapp_business_account') {
                $this->inbox->ingest($this->normalizer->normalize($payload));
            }
        } catch (Throwable $exception) {
            Log::error('No se pudo procesar un webhook de WhatsApp.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }

        return response()->json(['ok' => true]);
    }
}

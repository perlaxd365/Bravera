<?php

namespace App\Modules\AiManager\Services;

use App\Models\Order;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Services\WhatsApp\CloudApiClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa al administrador de cada pedido creado por WhatsApp.
 *
 * El mensaje incluye el resumen del ticket y, si existe, la captura del pago
 * para que el administrador la verifique. Un fallo al notificar nunca debe
 * tumbar la creación del pedido.
 */
class AdminNotifier
{
    public function __construct(
        private readonly CloudApiClient $whatsapp,
        private readonly TicketService $tickets,
    ) {}

    /**
     * @param  array<string, mixed>  $capture
     */
    public function newOrder(Order $order, array $capture = []): void
    {
        if (config('ai_manager.dry_run', false)) {
            Log::info('AI Manager dry-run: no se notifica al administrador.', ['order' => $order->order_number]);

            return;
        }

        $recipients = $this->recipients();
        $numberKey = $this->numberKey();
        $message = "Nuevo pedido por WhatsApp.\n\n".$this->tickets->text($order)."\n\nVerifica el pago antes de despachar.";

        foreach ($recipients as $recipient) {
            try {
                $this->whatsapp->sendText($numberKey, $recipient, $message);

                $path = $capture['path'] ?? null;

                if (is_string($path) && $path !== '' && is_file($path)) {
                    $mediaId = $this->whatsapp->uploadMedia($numberKey, $path, $capture['mime'] ?? 'image/jpeg');
                    $this->whatsapp->sendImageById($numberKey, $recipient, $mediaId, 'Captura del pago');
                }
            } catch (Throwable $exception) {
                Log::warning('No se pudo notificar al administrador el pedido de WhatsApp.', [
                    'order' => $order->order_number,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    public function handoff(WaConversation $conversation, string $reason = ''): void
    {
        if (config('ai_manager.dry_run', false)) {
            Log::info('AI Manager dry-run: no se notifica el handoff.', ['conversation' => $conversation->id]);

            return;
        }

        $contact = $conversation->contact;
        $message = "Atención humana requerida.\n\n"
            .'Cliente: '.($contact?->name ?? 'Cliente').' ('.$contact?->wa_id.")\n"
            .'Conversación #'.$conversation->id."\n"
            .'Motivo: '.($reason !== '' ? $reason : 'El cliente pidió un asesor.');

        foreach ($this->recipients() as $recipient) {
            try {
                $this->whatsapp->sendText($this->numberKey(), $recipient, $message);
            } catch (Throwable $exception) {
                Log::warning('No se pudo notificar el handoff al administrador.', [
                    'conversation' => $conversation->id,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function recipients(): array
    {
        $configured = (array) config('ai_manager.notifications.admin_numbers', []);

        if ($configured !== []) {
            return array_values(array_filter(array_map('strval', $configured)));
        }

        return array_values(array_filter(array_map('strval', (array) config('ai_manager.whatsapp.admin_numbers', []))));
    }

    private function numberKey(): string
    {
        $admin = (array) config('ai_manager.whatsapp.numbers.admin', []);

        return filled($admin['phone_number_id'] ?? null) && filled($admin['token'] ?? null)
            ? 'admin'
            : 'commercial';
    }
}

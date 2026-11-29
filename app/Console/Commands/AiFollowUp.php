<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\OutboxService;
use Illuminate\Console\Command;

/**
 * Impulsa conversaciones que recibieron el detalle del producto y no
 * respondieron. Por defecto solo muestra la lista (modo prueba).
 *
 * Solo toma conversaciones dentro de la ventana de 24 h y sin pedido creado.
 */
class AiFollowUp extends Command
{
    protected $signature = 'ai:followup
        {--hours=3 : Horas mínimas desde el último mensaje}
        {--limit=20 : Máximo de conversaciones a revisar}
        {--send : Enviar realmente los mensajes (por defecto solo muestra)}';

    protected $description = 'Genera el impulso de venta para conversaciones sin respuesta.';

    public function handle(OutboxService $outbox): int
    {
        $hours = max((int) $this->option('hours'), 1);
        $limit = min(max((int) $this->option('limit'), 1), 50);
        $send = (bool) $this->option('send');

        $conversations = WaConversation::query()
            ->with('contact')
            ->where('mode', 'commercial')
            ->where('window_expires_at', '>', now())
            ->where('last_message_at', '<=', now()->subHours($hours))
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $rows = [];

        foreach ($conversations as $conversation) {
            $contact = $conversation->contact;

            if ($contact === null || ! $contact->opt_in || $contact->blocked_at !== null) {
                continue;
            }

            $last = WaMessage::query()
                ->where('wa_conversation_id', $conversation->id)
                ->latest('id')
                ->first();

            if ($last === null || $last->direction !== MessageDirection::OUTBOUND) {
                continue;
            }

            $body = (string) $last->body;

            if (str_contains($body, 'Datos para el pago')
                || str_contains($body, 'Monto a pagar')
                || str_contains($body, 'Yape / Plin')) {
                continue;
            }

            $isDetail = str_contains($body, 'Limpiavidrios')
                || str_contains($body, 'Precio:')
                || $last->type === 'image';

            if (! $isDetail) {
                continue;
            }

            $hasOrder = Order::query()
                ->where('customer_snapshot->phone', $contact->wa_id)
                ->exists();

            if ($hasOrder) {
                continue;
            }

            $message = $this->message($contact->name);

            $rows[] = [
                'conversation' => $conversation->id,
                'contact' => $contact->wa_id,
                'name' => $contact->name,
                'last' => $last->created_at?->format('d/m H:i'),
                'message' => $message,
            ];

            if ($send) {
                $outbox->queue($conversation, $message);
            }
        }

        if ($rows === []) {
            $this->info('No hay conversaciones pendientes de impulso con los filtros actuales.');

            return self::SUCCESS;
        }

        if (! $send) {
            $this->warn('MODO PRUEBA: no se envió nada. Usa --send para enviar.');
        }

        $this->table(
            ['Conv.', 'Contacto', 'Nombre', 'Último', 'Mensaje de impulso'],
            array_map(fn (array $row) => [
                $row['conversation'],
                $row['contact'],
                $row['name'],
                $row['last'],
                $row['message'],
            ], $rows),
        );

        return self::SUCCESS;
    }

    private function message(?string $name): string
    {
        $name = trim((string) $name);
        $greeting = $name !== '' ? 'Hola '.$name : 'Hola';

        return $greeting." 👋 Vi que te interesó el Limpiavidrios Magnético Doble Cara.\n\n"
            ."Hoy está S/ 23.90 (2 unidades por S/ 44; por mayor S/ 22.90 c/u desde 3) y el envío por Shalom se paga al recoger (S/ 7 a S/ 10 máx.).\n\n"
            .'Es uno de los más pedidos y quedan las últimas unidades disponibles. ¿Te reservo 1, 2 o al por mayor? '
            .'Solo necesito tu DNI y la agencia Shalom de tu ciudad.';
    }
}

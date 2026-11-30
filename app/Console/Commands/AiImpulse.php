<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\OutboxService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Impulso masivo para quienes recibieron el video del limpiavidrios o
 * preguntaron información/precio y no compraron.
 *
 * Dentro de la ventana de 24 h se envía texto libre; fuera de ella se usa una
 * plantilla aprobada de WhatsApp (obligatorio por política de Meta).
 */
class AiImpulse extends Command
{
    protected $signature = 'ai:impulse
        {--send : Enviar realmente (por defecto solo muestra)}
        {--window=all : all|inside|outside}
        {--template=impulso_limpiavidrios_nov26 : Plantilla para fuera de 24 h}
        {--language=es : Idioma de la plantilla}
        {--limit=200 : Máximo de conversaciones}
        {--sleep=2 : Segundos entre envíos}';

    protected $description = 'Envía el impulso del limpiavidrios a los leads que vieron el video o pidieron información/precio.';

    public function handle(OutboxService $outbox): int
    {
        $send = (bool) $this->option('send');
        $window = (string) $this->option('window');
        $template = (string) $this->option('template');
        $language = (string) $this->option('language');
        $limit = min(max((int) $this->option('limit'), 1), 500);
        $sleep = min(max((int) $this->option('sleep'), 0), 10);

        if (! in_array($window, ['all', 'inside', 'outside'], true)) {
            $this->error('--window debe ser all, inside o outside.');

            return self::FAILURE;
        }

        $videoIds = WaMessage::query()
            ->where('direction', MessageDirection::OUTBOUND->value)
            ->where('media', 'like', '%limpiavidrio_zsem3b.mp4%')
            ->pluck('wa_conversation_id')
            ->unique();

        $infoIds = WaMessage::query()
            ->where('direction', MessageDirection::INBOUND->value)
            ->where(function ($query) {
                foreach (['informacion', 'información', 'info', 'precio', 'precios', 'cuanto', 'cuánto', 'cuesta', 'stock'] as $word) {
                    $query->orWhere('body', 'like', '%'.$word.'%');
                }
            })
            ->pluck('wa_conversation_id')
            ->unique();

        $ids = $videoIds->merge($infoIds)->unique()->values();

        $conversations = WaConversation::query()
            ->with('contact')
            ->whereIn('id', $ids)
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $rows = [];
        $skippedPersonal = 0;
        $skippedBuyer = 0;

        foreach ($conversations as $conversation) {
            $contact = $conversation->contact;

            if ($contact === null || $contact->is_personal || $contact->blocked_at !== null || ! $contact->opt_in) {
                $skippedPersonal++;

                continue;
            }

            $phone = (string) $contact->wa_id;
            $last9 = substr($phone, -9);

            $hasOrder = Order::query()
                ->where(function ($query) use ($phone, $last9) {
                    $query->where('customer_snapshot->phone', $phone)
                        ->orWhere('customer_snapshot->phone', 'like', '%'.$last9.'%');
                })
                ->exists();

            if ($hasOrder) {
                $skippedBuyer++;

                continue;
            }

            $inside = $conversation->window_expires_at?->isFuture() ?? false;

            if ($window === 'inside' && ! $inside) {
                continue;
            }

            if ($window === 'outside' && $inside) {
                continue;
            }

            $name = $this->displayName($contact->name);
            $message = $this->message($name);
            $type = $inside ? 'texto libre' : 'plantilla';

            $rows[] = [
                'conversation' => $conversation->id,
                'contact' => $phone,
                'name' => $contact->name,
                'last' => $conversation->last_message_at?->format('d/m H:i'),
                'window' => $inside ? '24 h' : 'fuera',
                'type' => $type,
                'message' => $message,
                'inside' => $inside,
                'template_name' => $name !== '' ? $name : 'amigo/a',
            ];

            if (! $send) {
                continue;
            }

            if ($inside) {
                $outbox->queue($conversation, $message);
            } else {
                $outbox->queueTemplate($conversation, $template, $language, [
                    ['text' => $name !== '' ? $name : 'amigo/a'],
                ]);
            }

            if ($sleep > 0) {
                sleep($sleep);
            }
        }

        if ($rows === []) {
            $this->info('No hay conversaciones para el impulso con esos filtros.');

            return self::SUCCESS;
        }

        if (! $send) {
            $this->warn('MODO PRUEBA: no se envió nada. Usa --send para enviar.');
        }

        $this->table(
            ['Conv.', 'Contacto', 'Nombre', 'Último', 'Ventana', 'Tipo', 'Mensaje'],
            array_map(fn (array $row) => [
                $row['conversation'],
                $row['contact'],
                $row['name'],
                $row['last'],
                $row['window'],
                $row['type'],
                $row['message'],
            ], $rows),
        );

        $this->info(sprintf(
            'Total: %d | dentro de 24 h: %d | fuera: %d | sin compra: %d | omitidos personales: %d | omitidos compradores: %d',
            count($rows),
            count(array_filter($rows, fn ($row) => $row['inside'])),
            count(array_filter($rows, fn ($row) => ! $row['inside'])),
            count($rows),
            $skippedPersonal,
            $skippedBuyer,
        ));

        if ($send) {
            $this->info('Mensajes encolados. La cola de WhatsApp los enviará.');
        }

        return self::SUCCESS;
    }

    private function displayName(?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '' || str_contains($name, '@') || ! preg_match('/\p{L}{2,}/u', $name)) {
            return '';
        }

        $name = Str::title(Str::lower($name));
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        return mb_substr($name, 0, 40);
    }

    private function message(string $name): string
    {
        $greeting = $name !== '' ? '¡Hola '.$name.'! 😊' : '¡Hola! 😊';

        return $greeting.' ¿Aún te interesa nuestro limpiavidrios magnético? 🪟✨'
            ."\nAprovecha el precio promocional de S/ 23.90 y deja tus ventanas impecables sin complicaciones."
            ."\nEnviamos a todo el Perú por Shalom 🚚 ¿Te separo uno?";
    }
}

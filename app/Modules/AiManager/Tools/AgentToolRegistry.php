<?php

namespace App\Modules\AiManager\Tools;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Modules\AiManager\Enums\RunStatus;
use App\Modules\AiManager\Enums\ToolRisk;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\AgentUsageDaily;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\AdminNotifier;
use App\Modules\AiManager\Services\AgentOrderService;
use App\Modules\AiManager\Services\AgentPresence;
use App\Modules\AiManager\Services\AuditService;
use App\Modules\AiManager\Services\InboxLeaseService;
use App\Modules\AiManager\Services\MediaService;
use App\Modules\AiManager\Services\MemoryService;
use App\Modules\AiManager\Services\OrderDraftService;
use App\Modules\AiManager\Services\OutboxService;
use App\Modules\AiManager\Services\ShalomLocatorService;
use App\Modules\AiManager\Services\StoreInsightService;
use App\Modules\Mcp\Exceptions\McpToolException;
use App\Services\DniPeruService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Catálogo de herramientas que el agente puede ejecutar contra Laravel.
 *
 * La IA no tiene acceso a SQL ni a la base de datos: solo puede invocar estas
 * operaciones, con argumentos validados y sin efectos fuera de los servicios
 * del dominio (pedidos, pagos, catálogo, WhatsApp).
 */
class AgentToolRegistry
{
    private const READ = 'read';

    private const ORDINARY = 'ordinary';

    private const SENSITIVE = 'sensitive';

    public function __construct(
        private readonly StoreInsightService $insights,
        private readonly InboxLeaseService $lease,
        private readonly OutboxService $outbox,
        private readonly MemoryService $memory,
        private readonly AgentPresence $presence,
        private readonly AuditService $audit,
        private readonly ShalomLocatorService $shalom,
        private readonly DniPeruService $dni,
        private readonly OrderDraftService $drafts,
        private readonly AgentOrderService $orders,
        private readonly AdminNotifier $notifier,
        private readonly MediaService $media,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            $this->tool('wa_heartbeat', 'Latido del agente', 'Registra que el agente local está en línea y disponible para atender mensajes.', self::ORDINARY, [
                'agent_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
            ], ['agent_id']),

            $this->tool('wa_pull_messages', 'Reclamar mensajes pendientes', 'Toma mensajes entrantes pendientes con un lease, su historial y su memoria. Devuelve el trabajo a procesar.', self::ORDINARY, [
                'agent_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
            ], ['agent_id']),

            $this->tool('wa_reply', 'Responder por WhatsApp', 'Envía una respuesta de texto al cliente o administrador dueño del mensaje indicado.', self::ORDINARY, [
                'message_id' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4096],
            ], ['message_id', 'body']),

            $this->tool('wa_mark_read', 'Marcar como leído', 'Marca como leído en WhatsApp el mensaje entrante indicado.', self::ORDINARY, [
                'message_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['message_id']),

            $this->tool('wa_complete_run', 'Cerrar un trabajo', 'Marca como atendido el trabajo del agente y registra modelo, tokens y costo.', self::ORDINARY, [
                'run_id' => ['type' => 'integer', 'minimum' => 1],
                'provider' => ['type' => 'string', 'enum' => ['ollama', 'deepseek']],
                'model' => ['type' => 'string', 'maxLength' => 120],
                'tokens_in' => ['type' => 'integer', 'minimum' => 0],
                'tokens_out' => ['type' => 'integer', 'minimum' => 0],
                'cost' => ['type' => 'number', 'minimum' => 0],
                'latency_ms' => ['type' => 'integer', 'minimum' => 0],
            ], ['run_id']),

            $this->tool('wa_fail_run', 'Fallar un trabajo', 'Marca el trabajo como fallido y, si corresponde, lo devuelve a la cola para reintento.', self::ORDINARY, [
                'run_id' => ['type' => 'integer', 'minimum' => 1],
                'error' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
                'retryable' => ['type' => 'boolean'],
            ], ['run_id', 'error']),

            $this->tool('wa_conversations_list', 'Listar conversaciones', 'Lista conversaciones recientes con su contacto, modo y último mensaje.', self::READ, [
                'mode' => ['type' => 'string', 'enum' => ['admin', 'commercial']],
                'status' => ['type' => 'string', 'enum' => ['open', 'pending', 'handoff', 'closed']],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], []),

            $this->tool('reports_sales', 'Reporte de ventas', 'Resume ventas, ingresos, costo, utilidad, unidades, ticket promedio y productos más vendidos de un periodo.', self::READ, [
                'period' => ['type' => 'string', 'enum' => ['today', 'yesterday', 'week', 'month']],
                'from' => ['type' => 'string', 'format' => 'date'],
                'to' => ['type' => 'string', 'format' => 'date'],
            ], []),

            $this->tool('orders_list', 'Listar pedidos', 'Lista pedidos con estado, pago, cliente, total y saldo pendiente.', self::READ, [
                'status' => ['type' => 'string'],
                'payment_status' => ['type' => 'string'],
                'from' => ['type' => 'string', 'format' => 'date'],
                'to' => ['type' => 'string', 'format' => 'date'],
                'search' => ['type' => 'string', 'maxLength' => 120],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], []),

            $this->tool('orders_get', 'Ver un pedido', 'Devuelve el detalle completo de un pedido por número.', self::READ, [
                'order_number' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60],
            ], ['order_number']),

            $this->tool('payments_pending', 'Cobros pendientes', 'Lista pedidos con pago pendiente y su saldo, opcionalmente con antigüedad mínima.', self::READ, [
                'min_age_hours' => ['type' => 'integer', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], []),

            $this->tool('customers_get', 'Consultar cliente', 'Busca un cliente por teléfono, email o user_id y devuelve su historial reciente.', self::READ, [
                'phone' => ['type' => 'string', 'maxLength' => 40],
                'email' => ['type' => 'string', 'maxLength' => 160],
                'user_id' => ['type' => 'integer', 'minimum' => 1],
            ], []),

            $this->tool('catalog_search', 'Buscar en el catálogo', 'Busca productos por nombre, slug o SKU y devuelve precio, stock y variantes.', self::READ, [
                'query' => ['type' => 'string', 'maxLength' => 120],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
            ], []),

            $this->tool('stock_check', 'Consultar stock', 'Devuelve el stock disponible por variante de un producto o SKU.', self::READ, [
                'sku' => ['type' => 'string', 'maxLength' => 100],
                'product' => ['type' => 'string', 'maxLength' => 120],
            ], []),

            $this->tool('memory_get', 'Leer memoria', 'Recupera el resumen y los hechos recordados de una conversación.', self::READ, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['conversation_id']),

            $this->tool('memory_put', 'Guardar memoria', 'Guarda el resumen y los hechos de una conversación para mantener contexto.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'summary' => ['type' => 'string', 'maxLength' => 4000],
                'facts' => ['type' => 'object', 'additionalProperties' => true],
            ], ['conversation_id']),

            $this->tool('shalom_agencies', 'Agencias Shalom cercanas', 'Devuelve las agencias Shalom más cercanas a una ciudad, provincia o dirección.', self::READ, [
                'location' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 160],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            ], ['location']),

            $this->tool('customer_lookup_dni', 'Buscar nombre por DNI', 'Consulta nombres y apellidos de un DNI peruano.', self::READ, [
                'dni' => ['type' => 'string', 'pattern' => '^[0-9]{8}$'],
            ], ['dni']),

            $this->tool('wa_send_image', 'Enviar imagen por WhatsApp', 'Envía una imagen (por ejemplo la foto real del producto) al cliente de la conversación.', self::ORDINARY, [
                'message_id' => ['type' => 'integer', 'minimum' => 1],
                'image_url' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 1000],
                'caption' => ['type' => 'string', 'maxLength' => 1024],
            ], ['message_id', 'image_url']),

            $this->tool('wa_send_buttons', 'Enviar tarjeta con botones', 'Envía una tarjeta con imagen/texto y hasta 3 botones para que el cliente elija.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024],
                'buttons' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 3,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 256],
                            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
                        ],
                        'required' => ['id', 'title'],
                        'additionalProperties' => false,
                    ],
                ],
                'image_url' => ['type' => 'string', 'maxLength' => 1000],
                'video_url' => ['type' => 'string', 'maxLength' => 1000],
                'footer' => ['type' => 'string', 'maxLength' => 60],
            ], ['conversation_id', 'body', 'buttons']),

            $this->tool('wa_send_agency_list', 'Enviar agencias Shalom como lista', 'Busca agencias Shalom cercanas y las envía como lista interactiva para que el cliente elija.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'location' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 160],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            ], ['conversation_id', 'location']),

            $this->tool('wa_download_media', 'Descargar archivo recibido', 'Descarga la imagen o archivo que envió el cliente y devuelve su contenido para analizarlo.', self::ORDINARY, [
                'message_id' => ['type' => 'integer', 'minimum' => 1],
                'include_base64' => ['type' => 'boolean'],
            ], ['message_id']),

            $this->tool('order_draft_get', 'Ver borrador de pedido', 'Devuelve el borrador de pedido de la conversación: producto, cantidad, agencia, DNI, total y datos faltantes.', self::READ, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['conversation_id']),

            $this->tool('order_draft_update', 'Actualizar borrador de pedido', 'Guarda o actualiza los datos del pedido que el cliente va confirmando.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'product' => ['type' => 'string', 'maxLength' => 160],
                'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'location' => ['type' => 'string', 'maxLength' => 160],
                'agency_id' => ['type' => 'integer', 'minimum' => 1],
                'dni' => ['type' => 'string', 'pattern' => '^[0-9]{8}$'],
                'customer_name' => ['type' => 'string', 'maxLength' => 160],
                'payment_capture' => ['type' => 'object', 'additionalProperties' => true],
            ], ['conversation_id']),

            $this->tool('payment_info', 'Datos de pago', 'Devuelve la cuenta BCP, CCI y Yape/Plin oficiales y, si hay borrador, el monto exacto a pagar.', self::READ, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
            ], []),

            $this->tool('order_create', 'Crear pedido', 'Crea el pedido real con el borrador confirmado, registra el pago y devuelve el ticket.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'payment_capture' => ['type' => 'object', 'additionalProperties' => true],
            ], ['conversation_id']),

            $this->tool('order_change_agency', 'Cambiar agencia del pedido', 'Cambia la agencia Shalom de un pedido ya creado y devuelve el ticket actualizado.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'agency_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['conversation_id', 'agency_id']),

            $this->tool('order_tracking', 'Estado y seguimiento del pedido', 'Busca el último pedido del cliente por su teléfono o DNI y devuelve su estado y la URL de seguimiento.', self::READ, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'dni' => ['type' => 'string', 'pattern' => '^[0-9]{8}$'],
            ], ['conversation_id']),

            $this->tool('wa_mark_personal', 'Marcar contacto personal', 'Marca un contacto como personal/familiar para que el agente no procese más sus mensajes.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'personal' => ['type' => 'boolean'],
            ], ['conversation_id']),

            $this->tool('wa_request_handoff', 'Derivar a un asesor', 'Pausa el bot y avisa al administrador para que un asesor humano atienda la conversación.', self::ORDINARY, [
                'conversation_id' => ['type' => 'integer', 'minimum' => 1],
                'reason' => ['type' => 'string', 'maxLength' => 500],
            ], ['conversation_id']),
        ];
    }

    public function has(string $name): bool
    {
        foreach ($this->definitions() as $definition) {
            if ($definition['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function call(string $name, array $arguments): array
    {
        $startedAt = microtime(true);

        try {
            $result = match ($name) {
                'wa_heartbeat' => $this->presence->heartbeat($this->requireString($arguments, 'agent_id')),
                'wa_pull_messages' => $this->lease->claim(
                    $this->requireString($arguments, 'agent_id'),
                    (int) ($arguments['limit'] ?? 5),
                ),
                'wa_reply' => $this->reply($arguments),
                'wa_mark_read' => $this->markRead($arguments),
                'wa_complete_run' => $this->completeRun($arguments),
                'wa_fail_run' => $this->failRun($arguments),
                'wa_conversations_list' => $this->conversations($arguments),
                'reports_sales' => $this->insights->salesSummary($arguments),
                'orders_list' => $this->insights->ordersList($arguments),
                'orders_get' => $this->orderDetail($arguments),
                'payments_pending' => $this->insights->pendingPayments($arguments),
                'customers_get' => $this->customer($arguments),
                'catalog_search' => $this->insights->catalogSearch($arguments),
                'stock_check' => $this->stock($arguments),
                'memory_get' => $this->memory->get($this->requireInt($arguments, 'conversation_id')),
                'memory_put' => $this->memory->put(
                    $this->requireInt($arguments, 'conversation_id'),
                    isset($arguments['summary']) ? (string) $arguments['summary'] : null,
                    is_array($arguments['facts'] ?? null) ? $arguments['facts'] : [],
                ),
                'shalom_agencies' => $this->shalom->search(
                    $this->requireString($arguments, 'location'),
                    (int) ($arguments['limit'] ?? 5),
                ),
                'customer_lookup_dni' => $this->lookupDni($arguments),
                'wa_send_image' => $this->sendImage($arguments),
                'wa_send_buttons' => $this->sendButtons($arguments),
                'wa_send_agency_list' => $this->sendAgencyList($arguments),
                'wa_download_media' => $this->downloadMedia($arguments),
                'order_draft_get' => $this->drafts->get($this->requireInt($arguments, 'conversation_id')),
                'order_draft_update' => $this->updateDraft($arguments),
                'payment_info' => $this->paymentInfo($arguments),
                'order_create' => $this->createOrder($arguments),
                'order_change_agency' => $this->changeAgency($arguments),
                'order_tracking' => $this->orderTracking($arguments),
                'wa_mark_personal' => $this->markPersonal($arguments),
                'wa_request_handoff' => $this->requestHandoff($arguments),
                default => throw new McpToolException("La herramienta '{$name}' no existe."),
            };

            $this->recordCall($arguments, $name, $startedAt);

            return $result;
        } catch (McpToolException $exception) {
            $this->recordCall($arguments, $name, $startedAt, $exception->getMessage());

            throw $exception;
        } catch (ModelNotFoundException) {
            $this->recordCall($arguments, $name, $startedAt, 'Recurso no encontrado.');

            throw new McpToolException('No se encontró el recurso solicitado.');
        } catch (Throwable $exception) {
            $this->recordCall($arguments, $name, $startedAt, 'Error interno de la herramienta.');

            logger()->warning('Falló una herramienta del AI Manager.', [
                'tool' => $name,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw new McpToolException('La herramienta no pudo completar la operación.', [
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function reply(array $arguments): array
    {
        $messageId = $this->requireInt($arguments, 'message_id');
        $body = $this->requireString($arguments, 'body');

        $inbound = WaMessage::query()->with('conversation.contact')->find($messageId);

        if ($inbound === null) {
            throw new McpToolException('No se encontró el mensaje a responder.');
        }

        $contact = $inbound->conversation?->contact;

        if ($contact !== null && (! $contact->opt_in || $contact->blocked_at !== null)) {
            throw new McpToolException('El contacto no acepta mensajes.');
        }

        $outbound = $this->outbox->reply($inbound, $body);

        return [
            'outbound_message_id' => $outbound->id,
            'status' => $outbound->status->value,
            'to' => $contact?->wa_id,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function markRead(array $arguments): array
    {
        $message = WaMessage::query()->with('conversation')->find($this->requireInt($arguments, 'message_id'));

        if ($message === null) {
            throw new McpToolException('No se encontró el mensaje.');
        }

        $this->outbox->markRead($message);
        $message->update(['read_at' => now()]);

        return ['ok' => true, 'message_id' => $message->id];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function completeRun(array $arguments): array
    {
        $run = AgentRun::query()->find($this->requireInt($arguments, 'run_id'));

        if ($run === null) {
            throw new McpToolException('No se encontró el trabajo del agente.');
        }

        $provider = (string) ($arguments['provider'] ?? 'ollama');
        $model = (string) ($arguments['model'] ?? '');
        $tokensIn = (int) ($arguments['tokens_in'] ?? 0);
        $tokensOut = (int) ($arguments['tokens_out'] ?? 0);
        $cost = (float) ($arguments['cost'] ?? 0);
        $actor = (string) ($run->lease_owner ?? 'agent');

        $run->update([
            'status' => RunStatus::DONE,
            'model' => $model !== '' ? $model : null,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'cost' => $cost,
            'latency_ms' => (int) ($arguments['latency_ms'] ?? 0),
            'finished_at' => now(),
            'lease_owner' => null,
            'lease_until' => null,
        ]);

        if ($model !== '') {
            $usage = AgentUsageDaily::query()->firstOrCreate(
                ['usage_date' => now()->toDateString(), 'provider' => $provider, 'model' => $model],
                ['runs' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'cost' => 0],
            );

            $usage->incrementEach([
                'runs' => 1,
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'cost' => $cost,
            ]);
        }

        $this->audit->record(
            $actor,
            'agent.run.completed',
            'agent_run',
            (string) $run->id,
        );

        return ['ok' => true, 'run_id' => $run->id, 'status' => RunStatus::DONE->value];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function failRun(array $arguments): array
    {
        $run = AgentRun::query()->find($this->requireInt($arguments, 'run_id'));

        if ($run === null) {
            throw new McpToolException('No se encontró el trabajo del agente.');
        }

        $retryable = (bool) ($arguments['retryable'] ?? true);
        $maxAttempts = (int) config('ai_manager.agent.max_attempts', 5);
        $willRetry = $retryable && $run->attempts < $maxAttempts;

        $run->update([
            'status' => $willRetry ? RunStatus::PENDING : RunStatus::FAILED,
            'error' => Str::limit((string) $arguments['error'], 1000),
            'lease_owner' => null,
            'lease_until' => null,
            'finished_at' => $willRetry ? null : now(),
        ]);

        return [
            'ok' => true,
            'run_id' => $run->id,
            'status' => $run->status->value,
            'will_retry' => $willRetry,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function conversations(array $arguments): array
    {
        $limit = min(max((int) ($arguments['limit'] ?? 20), 1), 50);

        $query = WaConversation::query()
            ->with(['contact', 'messages' => fn ($messages) => $messages->latest('id')->limit(1)])
            ->latest('last_message_at');

        if (filled($arguments['mode'] ?? null)) {
            $query->where('mode', (string) $arguments['mode']);
        }

        if (filled($arguments['status'] ?? null)) {
            $query->where('status', (string) $arguments['status']);
        }

        $conversations = $query->limit($limit)->get();

        return [
            'count' => $conversations->count(),
            'items' => $conversations->map(fn (WaConversation $conversation) => [
                'id' => $conversation->id,
                'mode' => $conversation->mode->value,
                'status' => $conversation->status,
                'contact' => [
                    'wa_id' => $conversation->contact?->wa_id,
                    'name' => $conversation->contact?->name,
                    'role' => $conversation->contact?->role->value,
                ],
                'last_message' => [
                    'direction' => $conversation->messages->first()?->direction->value,
                    'body' => $conversation->messages->first()?->body,
                    'at' => $conversation->messages->first()?->created_at?->toIso8601String(),
                ],
                'window_expires_at' => $conversation->window_expires_at?->toIso8601String(),
                'within_service_window' => $conversation->isWithinServiceWindow(),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function orderDetail(array $arguments): array
    {
        $order = $this->insights->orderDetail($this->requireString($arguments, 'order_number'));

        if ($order === null) {
            throw new McpToolException('No se encontró el pedido.');
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function customer(array $arguments): array
    {
        $customer = $this->insights->customerLookup($arguments);

        if ($customer === null) {
            throw new McpToolException('No se encontró el cliente.');
        }

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function stock(array $arguments): array
    {
        $stock = $this->insights->stockCheck($arguments);

        if ($stock === null) {
            throw new McpToolException('No se encontró el producto o SKU.');
        }

        return $stock;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function lookupDni(array $arguments): array
    {
        $dni = preg_replace('/\D+/', '', $this->requireString($arguments, 'dni')) ?? '';

        if (strlen($dni) !== 8) {
            throw new McpToolException('El DNI debe tener 8 dígitos.');
        }

        $data = $this->dni->lookup($dni);

        if ($data === null) {
            return ['found' => false, 'dni' => $dni];
        }

        return ['found' => true, ...$data];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sendImage(array $arguments): array
    {
        $inbound = WaMessage::query()->with('conversation.contact')->find($this->requireInt($arguments, 'message_id'));

        if ($inbound === null || $inbound->conversation === null) {
            throw new McpToolException('No se encontró la conversación del mensaje.');
        }

        $outbound = $this->outbox->queueImage(
            $inbound->conversation,
            $this->requireString($arguments, 'image_url'),
            isset($arguments['caption']) ? (string) $arguments['caption'] : null,
        );

        return [
            'outbound_message_id' => $outbound->id,
            'status' => $outbound->status->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sendButtons(array $arguments): array
    {
        $conversation = WaConversation::query()->with('contact')->find($this->requireInt($arguments, 'conversation_id'));

        if ($conversation === null) {
            throw new McpToolException('No se encontró la conversación.');
        }

        $buttons = [];

        foreach ((array) ($arguments['buttons'] ?? []) as $button) {
            if (! is_array($button)) {
                continue;
            }

            $id = trim((string) ($button['id'] ?? ''));
            $title = trim((string) ($button['title'] ?? ''));

            if ($id === '' || $title === '') {
                continue;
            }

            $buttons[] = ['id' => $id, 'title' => mb_substr($title, 0, 20)];
        }

        if ($buttons === []) {
            throw new McpToolException('Debes enviar al menos un botón.');
        }

        $outbound = $this->outbox->queueButtons(
            $conversation,
            (string) ($arguments['body'] ?? ''),
            $buttons,
            isset($arguments['image_url']) ? (string) $arguments['image_url'] : null,
            isset($arguments['footer']) ? (string) $arguments['footer'] : null,
            isset($arguments['video_url']) ? (string) $arguments['video_url'] : null,
        );

        return [
            'outbound_message_id' => $outbound->id,
            'status' => $outbound->status->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sendAgencyList(array $arguments): array
    {
        $conversation = WaConversation::query()->with('contact')->find($this->requireInt($arguments, 'conversation_id'));

        if ($conversation === null) {
            throw new McpToolException('No se encontró la conversación.');
        }

        $location = $this->requireString($arguments, 'location');
        $result = $this->shalom->search($location, (int) ($arguments['limit'] ?? 5));
        $rows = [];

        foreach ($result['agencies'] as $agency) {
            $rows[] = [
                'id' => 'agency:'.$agency['id'],
                'title' => mb_substr((string) $agency['address'], 0, 24),
                'description' => mb_substr(trim(($agency['district'] ?? '').', '.($agency['province'] ?? '')), 0, 72),
            ];
        }

        if ($rows === []) {
            return [
                'sent' => false,
                'message' => 'No encontré agencias Shalom para esa ubicación.',
            ];
        }

        $outbound = $this->outbox->queueList(
            $conversation,
            'Elige la agencia Shalom que prefieras:',
            'Ver agencias',
            [['title' => 'Agencias Shalom', 'rows' => $rows]],
            'Agencias cerca de '.$location,
            'El envío se paga al recoger',
        );

        return [
            'sent' => true,
            'outbound_message_id' => $outbound->id,
            'agencies' => $result['agencies'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function downloadMedia(array $arguments): array
    {
        $message = WaMessage::query()->with('conversation')->find($this->requireInt($arguments, 'message_id'));

        if ($message === null) {
            throw new McpToolException('No se encontró el mensaje.');
        }

        $file = $this->media->download($message);

        if (! ($arguments['include_base64'] ?? true)) {
            unset($file['base64']);
        }

        return $file;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function updateDraft(array $arguments): array
    {
        $conversationId = $this->requireInt($arguments, 'conversation_id');

        $changes = array_intersect_key($arguments, array_flip([
            'product',
            'product_id',
            'product_slug',
            'quantity',
            'location',
            'agency_id',
            'dni',
            'customer_name',
            'payment_capture',
        ]));

        return $this->drafts->update($conversationId, $changes);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function paymentInfo(array $arguments): array
    {
        $payment = (array) config('ai_manager.payment', []);
        $draft = null;

        if (isset($arguments['conversation_id'])) {
            // Recalcula con los precios vigentes antes de mostrar el monto.
            $draft = $this->drafts->update((int) $arguments['conversation_id'], []);
        }

        $yape = preg_replace('/\D+/', '', (string) ($payment['yape'] ?? '')) ?? '';
        $yapeDisplay = strlen($yape) === 9
            ? substr($yape, 0, 3).' '.substr($yape, 3, 3).' '.substr($yape, 6, 3)
            : $yape;

        $lines = [
            'Datos para el pago:',
            '',
            '🏦 '.($payment['bank'] ?? 'BCP').' – '.($payment['account_type'] ?? 'Cuenta Corriente Soles'),
            'N.°: '.($payment['account'] ?? ''),
            '',
            '🔹 CCI:',
            (string) ($payment['cci'] ?? ''),
            '',
            '📲 Yape / Plin: '.$yapeDisplay,
            '👤 Titular: '.($payment['holder'] ?? ''),
        ];

        if (isset($draft['total'])) {
            $lines[] = '';
            $lines[] = 'Monto a pagar: '.$draft['total_formatted'];
        }

        $lines[] = '🚚 Envío por Shalom: se paga al recoger (S/ 7 a S/ 10 máx.)';

        return [
            'bank' => $payment['bank'] ?? null,
            'account_type' => $payment['account_type'] ?? null,
            'account' => $payment['account'] ?? null,
            'cci' => $payment['cci'] ?? null,
            'yape' => $yape,
            'yape_display' => $yapeDisplay,
            'holder' => $payment['holder'] ?? null,
            'amount' => $draft['total'] ?? null,
            'amount_formatted' => $draft['total_formatted'] ?? null,
            'product' => $draft['product_name'] ?? null,
            'quantity' => $draft['quantity'] ?? null,
            'message' => implode("\n", $lines),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function createOrder(array $arguments): array
    {
        $conversationId = $this->requireInt($arguments, 'conversation_id');

        if (is_array($arguments['payment_capture'] ?? null)) {
            $this->drafts->update($conversationId, ['payment_capture' => $arguments['payment_capture']]);
        }

        $result = $this->orders->createFromDraft($conversationId);
        $order = $result['order']->loadMissing('payments');
        $payment = $order->payments->sortByDesc('id')->first();
        $raw = is_array($payment?->raw_response) ? $payment->raw_response : [];

        $this->notifier->newOrder($order, [
            'path' => $raw['voucher_path'] ?? null,
            'mime' => $raw['voucher_mime'] ?? 'image/jpeg',
            'hash' => $raw['voucher_hash'] ?? null,
            'reference' => $raw['reference'] ?? null,
            'analysis' => $raw['voucher_analysis'] ?? null,
        ]);

        return [
            'order_number' => $order->order_number,
            'total' => round((float) $order->total, 2),
            'total_formatted' => 'S/ '.number_format((float) $order->total, 2, '.', ','),
            'pickup_code' => $order->pickup_code,
            'ticket_text' => $result['ticket_text'],
            'ticket_url' => $result['ticket_url'],
            'already_created' => $result['already_created'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function changeAgency(array $arguments): array
    {
        $result = $this->orders->changeAgency(
            $this->requireInt($arguments, 'conversation_id'),
            $this->requireInt($arguments, 'agency_id'),
        );

        return [
            'order_number' => $result['order']->order_number,
            'ticket_text' => $result['ticket_text'],
            'ticket_url' => $result['ticket_url'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function orderTracking(array $arguments): array
    {
        $conversationId = $this->requireInt($arguments, 'conversation_id');
        $conversation = WaConversation::query()->with('contact')->find($conversationId);

        if ($conversation === null) {
            throw new McpToolException('No se encontró la conversación.');
        }

        $phone = (string) ($conversation->contact?->wa_id ?? '');
        $draft = $this->drafts->get($conversationId);
        $dni = preg_replace('/\D+/', '', (string) ($arguments['dni'] ?? $draft['dni'] ?? '')) ?? '';

        $query = Order::query()
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]);

        if ($phone !== '') {
            $lastNine = substr($phone, -9);

            $query->where(function ($inner) use ($phone, $lastNine) {
                $inner->where('customer_snapshot->phone', $phone);

                if (strlen($lastNine) === 9) {
                    $inner->orWhere('customer_snapshot->phone', 'like', '%'.$lastNine.'%');
                }
            });
        }

        $order = (clone $query)->latest('created_at')->first();

        if ($order === null && strlen($dni) === 8) {
            $order = Order::query()
                ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value])
                ->where(function ($inner) use ($dni) {
                    $inner->where('customer_snapshot->dni', $dni)
                        ->orWhere('address_snapshot->pickup_dni', $dni);
                })
                ->latest('created_at')
                ->first();
        }

        if ($order === null) {
            return [
                'found' => false,
                'message' => 'No encontré un pedido reciente con tu número. ¿Me pasas tu DNI o número de pedido?',
            ];
        }

        $trackingUrl = route('store.tracking');
        $shipped = in_array($order->status, [
            OrderStatus::SHIPPED,
            OrderStatus::DELIVERED,
            OrderStatus::COMPLETED,
        ], true);

        $message = match ($order->status) {
            OrderStatus::SHIPPED => 'Tu pedido ya está en camino. Puedes ver el seguimiento en '.$trackingUrl.' ingresando tu DNI.',
            OrderStatus::DELIVERED, OrderStatus::COMPLETED => 'Tu pedido ya llegó a la agencia Shalom. Puedes ver el detalle en '.$trackingUrl.' ingresando tu DNI.',
            default => 'Tu pedido está en despacho y empaquetándose. Puedes estar atento al seguimiento en '.$trackingUrl.' ingresando tu DNI.',
        };

        return [
            'found' => true,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'is_shipped' => $shipped,
            'tracking_url' => $trackingUrl,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function markPersonal(array $arguments): array
    {
        $conversation = WaConversation::query()->with('contact')->find($this->requireInt($arguments, 'conversation_id'));
        $contact = $conversation?->contact;

        if ($contact === null) {
            throw new McpToolException('No se encontró el contacto de la conversación.');
        }

        $personal = (bool) ($arguments['personal'] ?? true);
        $lastNine = substr((string) $contact->wa_id, -9);

        $hasOrder = Order::query()
            ->where(function ($query) use ($contact, $lastNine) {
                $query->where('customer_snapshot->phone', $contact->wa_id);

                if (strlen($lastNine) === 9) {
                    $query->orWhere('customer_snapshot->phone', 'like', '%'.$lastNine.'%');
                }
            })
            ->exists();

        if ($personal && $hasOrder) {
            return [
                'ok' => false,
                'reason' => 'buyer',
                'wa_id' => $contact->wa_id,
                'is_personal' => $contact->is_personal,
                'message' => 'Este contacto ya compró; no se marca como personal.',
            ];
        }

        $contact->update(['is_personal' => $personal]);

        return [
            'ok' => true,
            'wa_id' => $contact->wa_id,
            'is_personal' => $contact->is_personal,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function requestHandoff(array $arguments): array
    {
        $conversation = WaConversation::query()->with('contact')->find($this->requireInt($arguments, 'conversation_id'));

        if ($conversation === null) {
            throw new McpToolException('No se encontró la conversación.');
        }

        $reason = (string) ($arguments['reason'] ?? 'El cliente necesita atención humana.');

        $conversation->update([
            'status' => 'handoff',
            'handoff_at' => now(),
        ]);

        $this->notifier->handoff($conversation, $reason);
        $this->audit->record(
            (string) ($conversation->contact?->wa_id ?? 'agent'),
            'conversation.handoff',
            'wa_conversation',
            (string) $conversation->id,
            null,
            ['reason' => $reason],
        );

        return [
            'handoff' => true,
            'status' => 'handoff',
            'message' => 'Listo, te paso con un asesor. En breve te escribirá por aquí.',
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function recordCall(array $arguments, string $name, float $startedAt, ?string $error = null): void
    {
        $runId = $arguments['run_id'] ?? null;

        if (! is_numeric($runId) || ! AgentRun::query()->whereKey((int) $runId)->exists()) {
            return;
        }

        try {
            $run = AgentRun::query()->find((int) $runId);

            $run?->toolCalls()->create([
                'tool' => $name,
                'risk' => $this->riskOf($name),
                'arguments' => $this->redact($arguments),
                'status' => $error === null ? 'ok' : 'error',
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error' => $error,
            ]);
        } catch (Throwable) {
            // La auditoría nunca debe romper la operación principal.
        }
    }

    private function riskOf(string $name): string
    {
        foreach ($this->definitions() as $definition) {
            if ($definition['name'] === $name) {
                return (string) $definition['risk'];
            }
        }

        return self::READ;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function redact(array $arguments): array
    {
        $redacted = $arguments;
        unset($redacted['body'], $redacted['summary']);

        return $redacted;
    }

    /**
     * @param  array<int, array<string, mixed>>  $properties
     * @param  array<int, string>  $required
     * @return array<string, mixed>
     */
    private function tool(string $name, string $title, string $description, string $risk, array $properties, array $required): array
    {
        $riskEnum = match ($risk) {
            self::ORDINARY => ToolRisk::ORDINARY,
            self::SENSITIVE => ToolRisk::SENSITIVE,
            default => ToolRisk::READ,
        };

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'risk' => $riskEnum->value,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function requireString(array $arguments, string $key): string
    {
        $value = trim((string) ($arguments[$key] ?? ''));

        if ($value === '') {
            throw new McpToolException("Falta el argumento obligatorio '{$key}'.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function requireInt(array $arguments, string $key): int
    {
        if (! isset($arguments[$key]) || ! is_numeric($arguments[$key])) {
            throw new McpToolException("Falta el argumento numérico obligatorio '{$key}'.");
        }

        return (int) $arguments[$key];
    }
}

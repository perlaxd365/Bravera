<?php

namespace App\Modules\AiManager\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\ShalomAgency;
use App\Models\SupplierVariant;
use App\Models\User;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\Ordering\Services\OrderNumberGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Crea un pedido real a partir del borrador de una conversación de WhatsApp.
 *
 * Se apoya en el flujo de pedidos internos: no toca stock, no dispara correos
 * ni eventos de pasarela. El pago queda registrado como manual y pagado,
 * porque el administrador lo verifica después (la captura se guarda como
 * evidencia). La venta sí queda en la base de datos y en el panel.
 */
class AgentOrderService
{
    public function __construct(
        private readonly OrderDraftService $drafts,
        private readonly OrderNumberGenerator $numbers,
        private readonly TicketService $tickets,
    ) {}

    /**
     * @return array{order: Order, ticket_url: string, ticket_text: string, already_created: bool}
     */
    public function createFromDraft(int $conversationId): array
    {
        $draft = $this->drafts->get($conversationId);

        if (($draft['created_order_number'] ?? null) !== null) {
            $existing = Order::query()->where('order_number', $draft['created_order_number'])->first();

            if ($existing !== null) {
                return [
                    'order' => $existing,
                    'ticket_url' => $this->tickets->url($existing),
                    'ticket_text' => $this->tickets->text($existing),
                    'already_created' => true,
                ];
            }
        }

        if (! $draft['ready']) {
            throw new \RuntimeException('Faltan datos del pedido: '.implode(', ', $draft['missing']));
        }

        $conversation = WaConversation::query()->with('contact')->findOrFail($conversationId);
        $agency = ShalomAgency::query()->active()->find((int) $draft['agency_id']);

        if ($agency === null) {
            throw new \RuntimeException('La agencia Shalom del borrador ya no está disponible.');
        }

        $variant = ProductVariant::query()->with('product')->find((int) $draft['variant_id']);
        $supplierVariant = SupplierVariant::query()->find((int) $draft['supplier_variant_id']);
        $quantity = (int) $draft['quantity'];
        $unitPrice = round((float) $draft['unit_price'], 2);
        $unitCost = round((float) $draft['unit_cost'], 2);
        $subtotal = round($unitPrice * $quantity, 2);
        $phone = (string) ($conversation->contact?->wa_id ?? $draft['phone'] ?? '');
        $name = (string) ($draft['customer_name'] ?? '');
        $dni = (string) ($draft['dni'] ?? '');
        $capture = is_array($draft['payment_capture'] ?? null) ? $draft['payment_capture'] : [];

        if (blank($capture['path'] ?? null) && blank($capture['hash'] ?? null) && blank($capture['analysis'] ?? null)) {
            throw new \RuntimeException('Falta la captura del pago para crear el pedido.');
        }

        $user = $this->guestUser($phone, $name);

        if ($user === null) {
            throw new \RuntimeException('No se pudo identificar al cliente del pedido.');
        }

        $order = DB::transaction(function () use (
            $user, $phone, $name, $dni, $agency, $variant, $supplierVariant, $quantity,
            $unitPrice, $unitCost, $subtotal, $capture
        ): Order {
            $pickupCode = $this->uniquePickupCode();

            $order = Order::create([
                'order_number' => $this->numbers->next(),
                'source' => (string) config('ai_manager.orders.source', 'whatsapp'),
                'created_by' => null,
                'user_id' => $user?->id,
                'cart_id' => null,
                'status' => OrderStatus::CONFIRMED,
                'payment_status' => PaymentStatus::PENDING,
                'payment_intent' => 'manual',
                'subtotal' => $subtotal,
                'shipping_total' => 0,
                'shipping_payment_method' => 'shalom_cod',
                'cod_shipping_amount' => 0,
                'discount_total' => 0,
                'total' => $subtotal,
                'cost_total' => round($unitCost * $quantity, 2),
                'currency' => 'PEN',
                'display_currency' => 'PEN',
                'exchange_rate' => 1,
                'display_total' => $subtotal,
                'pickup_code' => $pickupCode,
                'customer_snapshot' => [
                    'name' => $name,
                    'dni' => $dni,
                    'phone' => $phone,
                    'email' => null,
                ],
                'address_snapshot' => $this->pickupSnapshot($agency, $dni),
                'notes' => 'Etiquetas: por enviar / pago pendiente. Pedido por WhatsApp; el administrador verifica el pago Yape/Plin.',
                'paid_at' => null,
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $variant?->product_id,
                'product_variant_id' => $variant?->id,
                'supplier_id' => $supplierVariant?->supplier_id,
                'supplier_variant_id' => $supplierVariant?->id,
                'product_name' => $variant?->product?->name ?? 'Producto',
                'variant_sku' => $variant?->sku,
                'variant_attributes' => null,
                'supplier_name' => $supplierVariant?->supplier?->business_name,
                'supplier_sku' => $supplierVariant?->supplier_sku,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'unit_cost' => $unitCost,
                'supplier_shipping_cost' => 0,
                'shipping_price' => 0,
                'line_subtotal' => $subtotal,
                'line_cost_total' => round($unitCost * $quantity, 2),
            ]);

            Payment::create([
                'order_id' => $order->id,
                'user_id' => $user?->id,
                'gateway' => 'manual',
                'method' => 'yape',
                'amount' => $subtotal,
                'currency' => 'PEN',
                'status' => PaymentStatus::PENDING,
                'paid_at' => null,
                'raw_response' => [
                    'source' => 'whatsapp',
                    'verification' => 'pending_admin',
                    'reference' => $capture['reference'] ?? null,
                    'voucher_path' => $capture['path'] ?? null,
                    'voucher_mime' => $capture['mime'] ?? null,
                    'voucher_hash' => $capture['hash'] ?? null,
                    'voucher_analysis' => $capture['analysis'] ?? null,
                ],
            ]);

            return $order->fresh(['items', 'payments']);
        });

        $this->drafts->markCreated($conversationId, $order->order_number);

        return [
            'order' => $order,
            'ticket_url' => $this->tickets->url($order),
            'ticket_text' => $this->tickets->text($order),
            'already_created' => false,
        ];
    }

    /**
     * Cambia la agencia Shalom de un pedido ya creado (mientras no se haya enviado).
     *
     * @return array{order: Order, ticket_url: string, ticket_text: string}
     */
    public function changeAgency(int $conversationId, int $agencyId): array
    {
        $draft = $this->drafts->get($conversationId);
        $orderNumber = $draft['created_order_number'] ?? null;

        if (blank($orderNumber)) {
            throw new \RuntimeException('Todavía no hay un pedido creado para esta conversación.');
        }

        $order = Order::query()->where('order_number', $orderNumber)->first();

        if ($order === null) {
            throw new \RuntimeException('No se encontró el pedido.');
        }

        if (in_array($order->status, [
            OrderStatus::SHIPPED,
            OrderStatus::DELIVERED,
            OrderStatus::COMPLETED,
            OrderStatus::CANCELLED,
            OrderStatus::REFUNDED,
        ], true)) {
            throw new \RuntimeException('El pedido ya no se puede cambiar de agencia.');
        }

        $agency = ShalomAgency::query()->active()->find($agencyId);

        if ($agency === null) {
            throw new \RuntimeException('La agencia Shalom no está disponible.');
        }

        $snapshot = is_array($order->address_snapshot) ? $order->address_snapshot : [];
        $snapshot['address'] = $agency->address;
        $snapshot['location_label'] = trim(
            ($agency->district ?? '').' - '.($agency->province ?? '').' - '.($agency->department ?? ''),
            ' -',
        );
        $snapshot['pickup_agency'] = [
            'id' => $agency->id,
            'code' => $agency->code,
            'name' => $agency->displayName(),
            'address' => $agency->address,
            'district' => $agency->district,
            'province' => $agency->province,
            'department' => $agency->department,
            'modality' => $agency->modality,
            'latitude' => $agency->latitude,
            'longitude' => $agency->longitude,
        ];

        $order->update(['address_snapshot' => $snapshot]);
        $this->drafts->update($conversationId, ['agency_id' => $agency->id]);

        return [
            'order' => $order->fresh(['items', 'payments']),
            'ticket_url' => $this->tickets->url($order),
            'ticket_text' => $this->tickets->text($order),
        ];
    }

    /**
     * Aprueba el pago pendiente de un pedido creado por WhatsApp.
     */
    public function approvePayment(Order $order): Order
    {
        DB::transaction(function () use ($order): void {
            $payment = $order->payments()
                ->where('status', PaymentStatus::PENDING->value)
                ->latest('id')
                ->first();

            if ($payment !== null) {
                $payment->update([
                    'status' => PaymentStatus::PAID,
                    'paid_at' => now(),
                ]);
            }

            $order->update([
                'payment_status' => PaymentStatus::PAID,
                'paid_at' => now(),
            ]);
        });

        return $order->fresh(['payments']);
    }

    private function guestUser(string $phone, string $name): ?User
    {
        if ($phone === '') {
            return null;
        }

        $user = User::query()->where('phone', $phone)->first();

        if ($user !== null) {
            if ($name !== '' && $user->name !== $name && $user->is_guest) {
                $user->update(['name' => $name]);
            }

            return $user;
        }

        return User::query()->create([
            'name' => $name !== '' ? $name : 'Cliente WhatsApp',
            'email' => 'wa+'.$phone.'@brevare.local',
            'phone' => $phone,
            'password' => bcrypt(Str::random(32)),
            'is_guest' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function uniquePickupCode(): string
    {
        do {
            $code = (string) random_int(1000, 9999);
        } while (Order::query()->where('pickup_code', $code)->exists());

        return $code;
    }

    /**
     * @return array<string, mixed>
     */
    private function pickupSnapshot(ShalomAgency $agency, string $dni): array
    {
        return [
            'full_name' => 'Agencia Shalom',
            'address' => $agency->address,
            'reference' => null,
            'phone' => '',
            'location_label' => trim(($agency->district ?? '').' - '.($agency->province ?? '').' - '.($agency->department ?? ''), ' -'),
            'shipping_method' => 'shalom_pickup',
            'shipping_cost_status' => 'to_confirm_at_pickup',
            'pickup_dni' => $dni,
            'pickup_agency' => [
                'id' => $agency->id,
                'code' => $agency->code,
                'name' => $agency->displayName(),
                'address' => $agency->address,
                'district' => $agency->district,
                'province' => $agency->province,
                'department' => $agency->department,
                'modality' => $agency->modality,
                'latitude' => $agency->latitude,
                'longitude' => $agency->longitude,
            ],
        ];
    }
}

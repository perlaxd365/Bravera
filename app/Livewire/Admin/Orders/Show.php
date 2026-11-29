<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundReason;
use App\Enums\SupplierOrderStatus;
use App\Enums\SupplierPaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\SupplierOrder;
use App\Models\SupplierPayment;
use App\Modules\Ordering\Events\OrderStatusChanged;
use App\Modules\Ordering\Services\OrderCancellationService;
use App\Modules\Payments\Services\RefundService;
use App\Services\ShalomTrackingService;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('admin.layouts.app')]
class Show extends Component
{
    use WithFileUploads;

    public Order $order;

    public string $manualAmount = '';

    public string $manualMethod = 'yape';

    public string $manualReference = '';

    public $manualVoucher = null;

    public bool $showManualPaymentForm = false;

    public ?int $editingPaymentId = null;

    public string $editPaymentAmount = '';

    public string $editPaymentMethod = 'yape';

    public string $editPaymentReference = '';

    public string $shalomNumber = '';

    public string $shalomCode = '';

    public ?array $shalomTracking = null;

    public ?string $shalomTrackingError = null;

    public string $shalomStageOverride = '';

    public string $currentStatus = '';

    public bool $showPayments = false;

    public array $supplierStatus = [];

    public array $trackingCode = [];

    public array $paymentMethod = [];

    public array $paymentReference = [];

    /** @var array<int, string> orderItemId => motivo de cancelación */
    public array $cancelReason = [];

    /** @var array<int, bool> orderItemId => mostrar el formulario de cancelación */
    public array $showCancelFor = [];

    public bool $showCancelWholeOrder = false;

    public string $cancelWholeOrderReason = '';

    public bool $showRefundForm = false;

    public string $refundReason = 'solicitud_comprador';

    public string $refundAmount = '';

    public string $refundNotes = '';

    public function mount(Order $order): void
    {
        $this->order = $order->load([
            'user',
            'items.variant.images',
            'items.product.variants.images',
            'coupon',
            'payment',
            'refunds.requestedBy',
            'refunds.validatedBy',
            'supplierOrders.supplier',
            'supplierOrders.items',
            'supplierOrders.payment',
        ]);

        $this->currentStatus = $order->status->value;

        foreach ($this->order->supplierOrders as $so) {
            $this->supplierStatus[$so->id] = $so->status->value;
            $this->trackingCode[$so->id] = $so->tracking_code ?? '';
            $this->paymentMethod[$so->id] = 'transferencia';
        }

        $this->shalomNumber = (string) ($order->shalom_order_number ?? '');
        $this->shalomCode = (string) ($order->shalom_order_code ?? '');
        $this->shalomStageOverride = (string) ($order->shalom_stage_override ?? '');

        if ($this->shalomNumber !== '' && $this->shalomCode !== '') {
            $this->refreshShalomTracking(app(ShalomTrackingService::class));
        }
    }

    public function refreshShalomTracking(ShalomTrackingService $service): void
    {
        $this->shalomTrackingError = null;

        if (! $this->order->shalom_order_number || ! $this->order->shalom_order_code) {
            $this->shalomTracking = null;

            return;
        }

        if ($this->order->shalom_stage_override) {
            $this->shalomTracking = $service->manual(
                $this->order->shalom_stage_override,
                $this->order->shalom_order_number,
                $this->order->shalom_order_code,
                $this->order->shalom_tracking
            );

            return;
        }

        $result = $service->track($this->order->shalom_order_number, $this->order->shalom_order_code);

        if ($result === null) {
            // Shalom cambió su API y ahora exige iniciar sesión. Mostramos el
            // estado inicial (o el del pedido) en lugar de un error.
            $cached = $this->order->shalom_tracking;

            if (is_array($cached) && ! empty($cached)) {
                $this->shalomTracking = $cached;
                $this->shalomTrackingError = 'Se muestra el último estado guardado del seguimiento.';

                return;
            }

            $stage = in_array($this->order->status->value, ['delivered', 'completed'], true) ? 'entregado' : 'origen';
            $this->shalomTracking = $service->manual(
                $stage,
                $this->order->shalom_order_number,
                $this->order->shalom_order_code
            );
            $this->shalomTrackingError = 'Estado inicial. Shalom ahora requiere iniciar sesión para actualizar; si el pedido ya avanzó, fija el estado real abajo.';

            return;
        }

        $this->shalomTracking = $result;

        $this->order->update([
            'shalom_tracking' => $result,
            'shalom_tracking_checked_at' => now(),
            'shalom_arrived_at' => in_array($result['stage'], ['destino', 'entregado'], true) && ! $this->order->shalom_arrived_at
                ? now()
                : $this->order->shalom_arrived_at,
        ]);

        $this->order->refresh();
    }

    public function updatedShalomNumber($value): void
    {
        $this->shalomNumber = substr(preg_replace('/\D+/', '', (string) $value) ?? '', 0, 10);
    }

    public function updatedShalomCode($value): void
    {
        $this->shalomCode = substr(
            strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $value) ?? ''),
            0,
            4
        );
    }

    public function saveShalomTracking(): void
    {
        $this->validate([
            'shalomNumber' => ['nullable', 'digits_between:8,10'],
            'shalomCode' => ['nullable', 'regex:/^[A-Z0-9]{4}$/'],
        ], [
            'shalomNumber.digits_between' => 'El N° de orden debe tener entre 8 y 10 dígitos.',
            'shalomCode.regex' => 'El código debe tener 4 caracteres (letras/números).',
        ]);

        $this->order->update([
            'shalom_order_number' => $this->shalomNumber !== '' ? $this->shalomNumber : null,
            'shalom_order_code' => $this->shalomCode !== '' ? $this->shalomCode : null,
        ]);

        $this->order->refresh();
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Datos de seguimiento Shalom guardados.']);

        if ($this->shalomNumber !== '' && $this->shalomCode !== '') {
            $this->refreshShalomTracking(app(ShalomTrackingService::class));
        }
    }

    public function saveShalomStage(): void
    {
        $this->validate([
            'shalomStageOverride' => ['nullable', 'in:origen,transito,destino,entregado'],
        ], [
            'shalomStageOverride.in' => 'Elige un estado Shalom válido.',
        ]);

        $stage = $this->shalomStageOverride !== '' ? $this->shalomStageOverride : null;
        $service = app(ShalomTrackingService::class);

        if ($stage === null) {
            $this->order->update(['shalom_stage_override' => null]);
            $this->order->refresh();
            $this->refreshShalomTracking($service);
            $this->dispatch('notify', ['type' => 'success', 'message' => 'Estado Shalom en automático.']);

            return;
        }

        $tracking = $service->manual(
            $stage,
            $this->order->shalom_order_number,
            $this->order->shalom_order_code,
            $this->order->shalom_tracking
        );

        $this->order->update([
            'shalom_stage_override' => $stage,
            'shalom_tracking' => $tracking,
            'shalom_tracking_checked_at' => now(),
            'shalom_arrived_at' => in_array($stage, ['destino', 'entregado'], true)
                ? ($this->order->shalom_arrived_at ?? now())
                : null,
        ]);

        $this->order->refresh();
        $this->shalomTracking = $tracking;
        $this->shalomTrackingError = null;
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Estado Shalom actualizado.']);
    }

    public function addManualPayment(): void
    {
        if (! $this->order->isInternal()) {
            return;
        }

        $this->validate([
            'manualAmount' => ['required', 'numeric', 'min:0.01'],
            'manualMethod' => ['required', 'in:yape,plin,transferencia'],
            'manualReference' => ['nullable', 'string', 'max:120'],
            'manualVoucher' => ['nullable', 'image', 'max:4096'],
        ], [
            'manualAmount.required' => 'Ingresa el monto del abono.',
            'manualAmount.min' => 'El abono debe ser mayor a cero.',
            'manualMethod.required' => 'Elige el medio de pago.',
        ]);

        $amount = round((float) $this->manualAmount, 2);
        $balance = $this->order->balanceDue();

        if ($amount > $balance + 0.001) {
            $this->addError('manualAmount', 'El abono supera el saldo pendiente (S/ '.number_format($balance, 2).').');

            return;
        }

        $voucherPath = $this->manualVoucher ? $this->manualVoucher->store('abonos', 'local') : null;

        Payment::create([
            'order_id' => $this->order->id,
            'user_id' => auth()->id(),
            'gateway' => 'manual',
            'method' => $this->manualMethod,
            'amount' => $amount,
            'currency' => 'PEN',
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
            'raw_response' => [
                'reference' => $this->manualReference ?: null,
                'voucher_path' => $voucherPath,
                'created_by' => auth()->id(),
            ],
        ]);

        $this->order->refresh();
        $paid = $this->order->amountPaid();

        $this->order->update([
            'payment_status' => $paid >= (float) $this->order->total ? PaymentStatus::PAID : PaymentStatus::PENDING,
            'paid_at' => $paid >= (float) $this->order->total ? ($this->order->paid_at ?? now()) : null,
        ]);

        $this->reset(['manualAmount', 'manualReference', 'manualVoucher']);
        $this->showManualPaymentForm = false;
        $this->order->refresh();

        $this->dispatch('notify', ['type' => 'success', 'message' => 'Abono registrado correctamente.']);
    }

    public function editPayment(int $paymentId): void
    {
        if (! $this->order->isInternal()) {
            return;
        }

        $payment = $this->order->payments()->find($paymentId);

        if (! $payment) {
            return;
        }

        $this->editingPaymentId = $payment->id;
        $this->editPaymentAmount = number_format((float) $payment->amount, 2, '.', '');
        $this->editPaymentMethod = (string) ($payment->method ?: 'yape');
        $this->editPaymentReference = (string) ($payment->raw_response['reference'] ?? '');
        $this->resetValidation();
    }

    public function cancelEditPayment(): void
    {
        $this->editingPaymentId = null;
        $this->editPaymentAmount = '';
        $this->editPaymentReference = '';
        $this->resetValidation();
    }

    public function updatePayment(): void
    {
        if (! $this->order->isInternal() || ! $this->editingPaymentId) {
            return;
        }

        $payment = $this->order->payments()->find($this->editingPaymentId);

        if (! $payment) {
            $this->cancelEditPayment();

            return;
        }

        $this->validate([
            'editPaymentAmount' => ['required', 'numeric', 'min:0.01'],
            'editPaymentMethod' => ['required', 'in:yape,plin,transferencia'],
            'editPaymentReference' => ['nullable', 'string', 'max:120'],
        ]);

        $amount = round((float) $this->editPaymentAmount, 2);

        $otherPaid = round((float) $this->order->payments()
            ->where('status', PaymentStatus::PAID->value)
            ->where('id', '<>', $payment->id)
            ->sum('amount'), 2);

        $maxAmount = round((float) $this->order->total - $otherPaid, 2);

        if ($amount > $maxAmount + 0.001) {
            $this->addError('editPaymentAmount', 'El abono supera el total permitido (S/ '.number_format(max(0, $maxAmount), 2).').');

            return;
        }

        $raw = (array) $payment->raw_response;
        $raw['reference'] = $this->editPaymentReference ?: null;

        $payment->update([
            'amount' => $amount,
            'method' => $this->editPaymentMethod,
            'raw_response' => $raw,
        ]);

        $this->cancelEditPayment();
        $this->syncInternalPaymentStatus();
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Abono actualizado.']);
    }

    public function deletePayment(int $paymentId): void
    {
        if (! $this->order->isInternal()) {
            return;
        }

        $payment = $this->order->payments()->find($paymentId);

        if (! $payment) {
            return;
        }

        $payment->delete();
        $this->cancelEditPayment();
        $this->syncInternalPaymentStatus();
        $this->dispatch('notify', ['type' => 'success', 'message' => 'Abono eliminado.']);
    }

    private function syncInternalPaymentStatus(): void
    {
        $this->order->refresh();
        $paid = $this->order->amountPaid();

        $this->order->update([
            'payment_status' => $paid >= (float) $this->order->total ? PaymentStatus::PAID : PaymentStatus::PENDING,
            'paid_at' => $paid >= (float) $this->order->total ? ($this->order->paid_at ?? now()) : null,
        ]);

        $this->order->refresh();
    }

    public function updateStatus(): void
    {
        $to = OrderStatus::tryFrom($this->currentStatus);

        if (! $to) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'El estado seleccionado no es válido.',
            ]);

            return;
        }

        $from = $this->order->status;

        if ($from === $to) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'El pedido ya está en ese estado.',
            ]);

            return;
        }

        $this->order->update(['status' => $to]);

        // Marcar timestamp del nuevo estado
        $this->order->markStatusTimestamp($to);

        OrderStatusChanged::dispatch($this->order->fresh(), $from, $to);

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Estado actualizado a "'.$to->label().'". Se notificó al cliente por correo.',
        ]);
    }

    /**
     * Muestra u oculta el formulario de cancelación de un producto.
     */
    public function toggleCancelForm(int $orderItemId): void
    {
        if ($this->showCancelFor[$orderItemId] ?? false) {
            unset($this->showCancelFor[$orderItemId]);

            return;
        }

        $this->showCancelFor[$orderItemId] = true;
        $this->cancelReason[$orderItemId] = $this->cancelReason[$orderItemId] ?? '';
    }

    /**
     * Cancela un solo producto del pedido.
     */
    public function cancelItem(int $orderItemId): void
    {
        $item = $this->order->items->firstWhere('id', $orderItemId);

        if (! $item) {
            return;
        }

        $reason = trim((string) ($this->cancelReason[$orderItemId] ?? ''));

        app(OrderCancellationService::class)->cancelItem(
            $item,
            $reason ?: null,
            auth()->id(),
        );

        unset($this->showCancelFor[$orderItemId], $this->cancelReason[$orderItemId]);

        $this->order->refresh();
        $this->currentStatus = $this->order->status->value;

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Se canceló "'.$item->product_name.'". Se notificó al cliente por correo.',
        ]);
    }

    /**
     * Reactiva un producto cancelado.
     */
    public function restoreItem(int $orderItemId): void
    {
        $item = $this->order->items->firstWhere('id', $orderItemId);

        if (! $item) {
            return;
        }

        app(OrderCancellationService::class)->restoreItem($item, auth()->id());

        $this->order->refresh();
        $this->currentStatus = $this->order->status->value;

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Se reactivó "'.$item->product_name.'".',
        ]);
    }

    /**
     * Cancela todos los productos vivos del pedido.
     */
    public function cancelWholeOrder(): void
    {
        $reason = trim($this->cancelWholeOrderReason);

        $order = app(OrderCancellationService::class)->cancelOrder(
            $this->order,
            $reason ?: null,
            auth()->id(),
        );

        $this->showCancelWholeOrder = false;
        $this->cancelWholeOrderReason = '';

        $this->order->refresh();
        $this->currentStatus = $this->order->status->value;

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Se canceló el pedido '.$order->order_number.'. Se notificó al cliente por correo.',
        ]);
    }

    public function updateSupplierStatus(SupplierOrder $supplierOrder): void
    {
        $status = $this->supplierStatus[$supplierOrder->id] ?? $supplierOrder->status->value;
        $to = SupplierOrderStatus::tryFrom($status);

        if (! $to) {
            $this->dispatch('notify', [
                'type' => 'error',
                'message' => 'El estado seleccionado no es válido.',
            ]);

            return;
        }

        $supplierOrder->update([
            'status' => $to,
            'tracking_code' => $this->trackingCode[$supplierOrder->id] ?? null,
            'sent_at' => $to === SupplierOrderStatus::SENT ? ($supplierOrder->sent_at ?? now()) : $supplierOrder->sent_at,
            'delivered_at' => $to === SupplierOrderStatus::DELIVERED ? now() : $supplierOrder->delivered_at,
        ]);

        if ($to === SupplierOrderStatus::DELIVERED) {
            $this->order->refresh();

            $this->maybeCompleteOrder();
        }

        $this->order->refresh();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Estado de la orden a proveedor actualizado.',
        ]);
    }

    private function maybeCompleteOrder(): void
    {
        $supplierOrders = $this->order->supplierOrders;

        $allDelivered = $supplierOrders->isNotEmpty()
            && $supplierOrders->every(fn ($so) => $so->status === SupplierOrderStatus::DELIVERED);

        if (! $allDelivered || ! $this->order->status->isActive()) {
            return;
        }

        $to = OrderStatus::DELIVERED;
        $from = $this->order->status;

        $this->order->update(['status' => $to]);
        $this->currentStatus = $to->value;

        OrderStatusChanged::dispatch($this->order->fresh(), $from, $to);
    }

    public function registerPayment(SupplierOrder $supplierOrder): void
    {
        if ($supplierOrder->payment) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Esta orden ya tiene un pago registrado.',
            ]);

            return;
        }

        $supplierOrder->loadMissing('items.orderItem');

        $method = $this->paymentMethod[$supplierOrder->id] ?? 'transferencia';
        $reference = trim((string) ($this->paymentReference[$supplierOrder->id] ?? ''));

        $margin = $this->marginFor($supplierOrder);

        $payment = SupplierPayment::create([
            'supplier_id' => $supplierOrder->supplier_id,
            'supplier_order_id' => $supplierOrder->id,
            'reference' => $reference ?: null,
            'amount' => (float) $supplierOrder->total_cost,
            'margin_amount' => $margin,
            'method' => $method,
            'status' => SupplierPaymentStatus::PAID,
            'paid_at' => now(),
            'created_by' => auth()->id(),
        ]);

        $supplierOrder->update(['status' => SupplierOrderStatus::ACCEPTED]);
        $this->supplierStatus[$supplierOrder->id] = SupplierOrderStatus::ACCEPTED->value;

        $this->order->refresh();

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Pago a proveedor registrado por S/ '.number_format((float) $payment->amount, 2)
                .' · margen S/ '.number_format($margin, 2).'.',
        ]);
    }

    /**
     * Margen de Brevare correspondiente a la orden del proveedor:
     * lo que el cliente pagó por sus productos menos el costo del proveedor.
     */
    private function marginFor(SupplierOrder $supplierOrder): float
    {
        $itemIds = $supplierOrder->items->pluck('order_item_id')->filter()->all();

        if ($itemIds === []) {
            return 0.0;
        }

        $items = OrderItem::whereIn('id', $itemIds)->get();

        $revenue = round($items->sum(fn ($i) => (float) $i->line_subtotal), 2);
        $shippingCharged = round($items->sum(fn ($i) => (float) $i->shipping_price), 2);
        $cost = (float) $supplierOrder->total_cost;

        // El descuento del cupón se prorratea entre los productos del pedido.
        $orderGross = (float) $this->order->subtotal
            + (float) $this->order->shipping_total
            + (float) $this->order->cod_shipping_amount;
        $share = $orderGross > 0 ? ($revenue + $shippingCharged) / $orderGross : 0.0;
        $discountShare = round((float) $this->order->discount_total * $share, 2);

        return round(max(0, $revenue + $shippingCharged - $discountShare - $cost), 2);
    }

    /**
     * Pago del pedido que puede devolverse (el último cobro acreditado).
     */
    private function refundPayment(): ?Payment
    {
        return $this->order->payments()
            ->whereIn('status', [PaymentStatus::PAID->value, PaymentStatus::REFUNDED->value])
            ->latest('id')
            ->first();
    }

    /**
     * Saldo del pago que todavía no está comprometido en otra devolución.
     */
    public function refundableAmount(): float
    {
        return $this->refundPayment()?->refundableAmount() ?? 0.0;
    }

    public function revealRefundForm(): void
    {
        $available = $this->refundableAmount();

        if ($available <= 0) {
            $this->dispatch('notify', [
                'type' => 'warning',
                'message' => 'Este pedido no tiene saldo reembolsable pendiente.',
            ]);

            return;
        }

        $this->showRefundForm = true;
        $this->refundAmount = number_format($available, 2, '.', '');
    }

    /**
     * Registra la solicitud de devolución.
     *
     * Aquí no se devuelve nada: la solicitud queda pendiente y un
     * administrador la valida en la sección Devoluciones, que es la única que
     * envía el reembolso a la pasarela.
     */
    public function requestRefund(): void
    {
        $this->validate([
            'refundReason' => ['required', 'in:'.implode(',', array_keys(RefundReason::options()))],
            'refundAmount' => ['nullable', 'numeric', 'gt:0'],
            'refundNotes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'refundReason' => 'motivo',
            'refundAmount' => 'monto',
            'refundNotes' => 'detalle',
        ]);

        $amount = trim($this->refundAmount) === '' ? null : (float) $this->refundAmount;

        try {
            app(RefundService::class)->request(
                $this->order,
                RefundReason::from($this->refundReason),
                $amount,
                $this->refundNotes,
                auth()->id(),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('refundAmount', $e->getMessage());

            return;
        }

        $this->showRefundForm = false;
        $this->refundNotes = '';
        $this->refundAmount = '';
        $this->refundReason = RefundReason::SolicitudComprador->value;

        $this->order->refresh();
        $this->order->load('refunds.requestedBy', 'refunds.validatedBy');

        $this->dispatch('notify', [
            'type' => 'success',
            'message' => 'Devolución solicitada. Debe validarse en la sección Devoluciones antes de reembolsar.',
        ]);
    }

    public function render()
    {
        return view('livewire.admin.orders.show', [
            'refundable' => $this->refundableAmount(),
        ]);
    }
}

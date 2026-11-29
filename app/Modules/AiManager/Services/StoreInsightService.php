<?php

namespace App\Modules\AiManager\Services;

use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Modules\AiManager\Models\WaContact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Consultas de solo lectura que alimentan al agente de administración.
 *
 * Toda cifra que la IA responde sale de aquí, nunca de una estimación del
 * modelo. Los importes se devuelven en números y con formato de moneda para
 * que el agente no tenga que calcularlos.
 */
class StoreInsightService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function salesSummary(array $filters = []): array
    {
        [$from, $to, $label] = $this->range($filters);

        $orders = Order::query()
            ->whereBetween('paid_at', [$from, $to])
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value])
            ->whereNotNull('paid_at');

        $count = (clone $orders)->count();
        $revenue = (float) (clone $orders)->sum('total');
        $cost = (float) (clone $orders)->sum('cost_total');
        $orderIds = (clone $orders)->pluck('id');

        $units = (int) OrderItem::query()
            ->whereIn('order_id', $orderIds)
            ->where('status', OrderItemStatus::ACTIVE->value)
            ->sum('quantity');

        $topProducts = OrderItem::query()
            ->selectRaw('product_name, SUM(quantity) as units, SUM(line_subtotal) as revenue')
            ->whereIn('order_id', $orderIds)
            ->where('status', OrderItemStatus::ACTIVE->value)
            ->groupBy('product_name')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($row) => [
                'product' => (string) $row->product_name,
                'units' => (int) $row->units,
                'revenue' => round((float) $row->revenue, 2),
                'revenue_formatted' => $this->money((float) $row->revenue),
            ])
            ->all();

        return [
            'period' => $label,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'orders' => $count,
            'units' => $units,
            'revenue' => round($revenue, 2),
            'revenue_formatted' => $this->money($revenue),
            'cost' => round($cost, 2),
            'cost_formatted' => $this->money($cost),
            'margin' => round($revenue - $cost, 2),
            'margin_formatted' => $this->money($revenue - $cost),
            'average_ticket' => $count > 0 ? round($revenue / $count, 2) : 0.0,
            'average_ticket_formatted' => $count > 0 ? $this->money($revenue / $count) : $this->money(0),
            'top_products' => $topProducts,
            'currency' => (string) config('ai_manager.reports.currency', 'PEN'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function ordersList(array $filters = []): array
    {
        $limit = min(max((int) ($filters['limit'] ?? 20), 1), 50);

        $query = Order::query()
            ->with([
                'items:id,order_id,product_name,quantity,line_subtotal,status',
                'payments:id,order_id,amount,status,method,gateway',
            ])
            ->withCount('items')
            ->latest('created_at');

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['payment_status'] ?? null)) {
            $query->where('payment_status', (string) $filters['payment_status']);
        }

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('created_at', '>=', (string) $filters['from']);
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('created_at', '<=', (string) $filters['to']);
        }

        if (filled($filters['search'] ?? null)) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $inner) use ($search) {
                $inner->where('order_number', 'like', "%{$search}%")
                    ->orWhere('shalom_tracking', 'like', "%{$search}%")
                    ->orWhereHas('user', fn (Builder $user) => $user
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"));
            });
        }

        return $query->limit($limit)->get()
            ->map(fn (Order $order) => $this->orderSummary($order))
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function orderDetail(string $orderNumber): ?array
    {
        $order = Order::query()
            ->with(['items', 'payments', 'refunds', 'user:id,name,email,phone'])
            ->where('order_number', $orderNumber)
            ->orWhere('id', $orderNumber)
            ->first();

        if ($order === null) {
            return null;
        }

        return [
            ...$this->orderSummary($order),
            'customer' => $order->customer_snapshot,
            'address' => $order->address_snapshot,
            'notes' => $order->notes,
            'subtotal' => round((float) $order->subtotal, 2),
            'shipping_total' => round((float) $order->shipping_total, 2),
            'discount_total' => round((float) $order->discount_total, 2),
            'cost_total' => round((float) $order->cost_total, 2),
            'margin' => round($order->margin(), 2),
            'margin_formatted' => $this->money($order->margin()),
            'items' => $order->items->map(fn ($item) => [
                'product' => $item->product_name,
                'sku' => $item->variant_sku,
                'attributes' => $item->variant_attributes,
                'quantity' => (int) $item->quantity,
                'unit_price' => round((float) $item->unit_price, 2),
                'line_subtotal' => round((float) $item->line_subtotal, 2),
                'status' => $item->status?->value ?? $item->status,
            ])->all(),
            'payments' => $order->payments->map(fn ($payment) => [
                'gateway' => $payment->gateway,
                'method' => $payment->method,
                'amount' => round((float) $payment->amount, 2),
                'status' => $payment->status?->value ?? $payment->status,
                'paid_at' => $payment->paid_at?->toIso8601String(),
            ])->all(),
            'refunds' => $order->refunds->map(fn ($refund) => [
                'amount' => round((float) $refund->amount, 2),
                'status' => $refund->status?->value ?? $refund->status,
                'requested_at' => $refund->created_at?->toIso8601String(),
            ])->all(),
            'timeline' => $order->getStatusHistory(),
            'shalom' => [
                'order_number' => $order->shalom_order_number,
                'code' => $order->shalom_order_code,
                'tracking' => $order->shalom_tracking,
            ],
            'created_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function pendingPayments(array $filters = []): array
    {
        $limit = min(max((int) ($filters['limit'] ?? 20), 1), 50);
        $minAgeHours = max((int) ($filters['min_age_hours'] ?? 0), 0);

        $query = Order::query()
            ->with('user:id,name,email,phone')
            ->where('payment_status', PaymentStatus::PENDING->value)
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value])
            ->when($minAgeHours > 0, fn (Builder $inner) => $inner
                ->where('created_at', '<=', now()->subHours($minAgeHours)))
            ->oldest('created_at')
            ->limit($limit);

        $orders = $query->get();

        return [
            'count' => $orders->count(),
            'total' => round((float) $orders->sum('total'), 2),
            'total_formatted' => $this->money((float) $orders->sum('total')),
            'orders' => $orders->map(fn (Order $order) => [
                'order_number' => $order->order_number,
                'customer' => $order->user?->name ?? ($order->customer_snapshot['name'] ?? null),
                'phone' => $order->user?->phone ?? ($order->customer_snapshot['phone'] ?? null),
                'total' => round((float) $order->total, 2),
                'total_formatted' => $this->money((float) $order->total),
                'created_at' => $order->created_at?->toIso8601String(),
                'age_hours' => (int) $order->created_at?->diffInHours(now()),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    public function customerLookup(array $filters = []): ?array
    {
        $user = null;

        if (filled($filters['user_id'] ?? null)) {
            $user = User::query()->find((int) $filters['user_id']);
        }

        if ($user === null && filled($filters['email'] ?? null)) {
            $user = User::query()->where('email', trim((string) $filters['email']))->first();
        }

        if ($user === null && filled($filters['phone'] ?? null)) {
            $digits = preg_replace('/[^0-9]/', '', (string) $filters['phone']) ?? '';
            $lastNine = substr($digits, -9);

            $user = User::query()
                ->where('phone', 'like', "%{$lastNine}%")
                ->first();

            if ($user === null && $lastNine !== '') {
                $contact = WaContact::query()->where('wa_id', 'like', "%{$lastNine}%")->first();

                if ($contact !== null) {
                    $filters['wa_contact_id'] = $contact->id;
                }
            }
        }

        $orders = Order::query()
            ->when($user !== null, fn (Builder $inner) => $inner->where('user_id', $user->id))
            ->when($user === null && filled($filters['phone'] ?? null), function (Builder $inner) use ($filters) {
                $digits = preg_replace('/[^0-9]/', '', (string) $filters['phone']) ?? '';
                $lastNine = substr($digits, -9);
                $inner->where('customer_snapshot->phone', 'like', "%{$lastNine}%");
            })
            ->latest('created_at')
            ->limit(10)
            ->get();

        if ($user === null && $orders->isEmpty()) {
            return null;
        }

        return [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'created_at' => $user->created_at?->toIso8601String(),
            ] : null,
            'orders_count' => $orders->count(),
            'total_spent' => round((float) $orders->sum('total'), 2),
            'total_spent_formatted' => $this->money((float) $orders->sum('total')),
            'last_order_at' => $orders->first()?->created_at?->toIso8601String(),
            'recent_orders' => $orders->map(fn (Order $order) => [
                'order_number' => $order->order_number,
                'status' => $order->status?->value ?? $order->status,
                'payment_status' => $order->payment_status?->value ?? $order->payment_status,
                'total' => round((float) $order->total, 2),
                'created_at' => $order->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function catalogSearch(array $filters = []): array
    {
        $query = trim((string) ($filters['query'] ?? ''));
        $limit = min(max((int) ($filters['limit'] ?? 10), 1), 20);

        $products = Product::query()
            ->where('status', true)
            ->where('is_visible', true)
            ->with(['variants' => fn ($relation) => $relation->where('is_active', true), 'variants.supplierVariants', 'category:id,name,path'])
            ->when($query !== '', function (Builder $inner) use ($query) {
                $inner->where(function (Builder $search) use ($query) {
                    $search->where('name', 'like', "%{$query}%")
                        ->orWhere('slug', 'like', "%{$query}%")
                        ->orWhereHas('variants', fn (Builder $variant) => $variant
                            ->where('sku', 'like', "%{$query}%")
                            ->orWhere('barcode', 'like', "%{$query}%"));
                });
            })
            ->limit($limit)
            ->get();

        return $products->map(function (Product $product): array {
            $default = $product->variants->firstWhere('is_default', true) ?? $product->variants->first();

            return [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'category' => $product->category?->name,
                'price_from' => $product->minPrice(),
                'price_to' => $product->maxPrice(),
                'price_range' => $product->priceRange(),
                'price' => $default !== null ? round((float) $default->sale_price, 2) : null,
                'stock' => $product->availableStock(),
                'in_stock' => $product->hasStock(),
                'image' => $product->coverImage(),
                'video' => $product->meta_ad_video_url ?: $product->video_url,
                'url' => url('/producto/'.$product->slug),
                'default_variant' => $default !== null ? [
                    'id' => $default->id,
                    'sku' => $default->sku,
                    'sale_price' => round((float) $default->sale_price, 2),
                ] : null,
                'variants' => $product->variants->map(fn (ProductVariant $variant) => [
                    'sku' => $variant->sku,
                    'sale_price' => round((float) $variant->sale_price, 2),
                    'stock' => (int) $variant->supplierVariants->sum(fn ($supplierVariant) => $supplierVariant->availableStock()),
                ])->all(),
            ];
        })->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    public function stockCheck(array $filters = []): ?array
    {
        $sku = trim((string) ($filters['sku'] ?? ''));
        $identifier = trim((string) ($filters['product'] ?? ''));

        $product = null;

        if ($sku !== '') {
            $product = Product::query()
                ->whereHas('variants', fn (Builder $variant) => $variant->where('sku', $sku))
                ->first();
        }

        if ($product === null && $identifier !== '') {
            $product = Product::query()
                ->when(ctype_digit($identifier), fn (Builder $inner) => $inner->where('id', (int) $identifier))
                ->when(! ctype_digit($identifier), fn (Builder $inner) => $inner->where('slug', $identifier))
                ->first();
        }

        if ($product === null) {
            return null;
        }

        $variants = $product->variants()
            ->when($sku !== '', fn (Builder $inner) => $inner->where('sku', $sku))
            ->with(['supplierVariants', 'attributeValues.value', 'attributeValues.attribute'])
            ->get();

        return [
            'product' => $product->name,
            'slug' => $product->slug,
            'total_available' => $product->availableStock(),
            'variants' => $variants->map(function (ProductVariant $variant) {
                $stock = (int) $variant->supplierVariants
                    ->filter(fn ($supplierVariant) => $supplierVariant->is_active)
                    ->sum(fn ($supplierVariant) => $supplierVariant->availableStock());

                $minimum = (int) $variant->supplierVariants->sum('minimum_stock');

                return [
                    'sku' => $variant->sku,
                    'attributes' => $variant->attributeValues->map(fn ($attributeValue) => [
                        'attribute' => $attributeValue->attribute?->name,
                        'value' => $attributeValue->value?->value,
                    ])->all(),
                    'sale_price' => round((float) $variant->sale_price, 2),
                    'available' => $stock,
                    'minimum' => $minimum,
                    'status' => $stock <= 0 ? 'agotado' : ($stock <= $minimum ? 'bajo' : 'ok'),
                ];
            })->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    private function range(array $filters): array
    {
        $timezone = (string) config('ai_manager.reports.timezone', 'America/Lima');
        $now = CarbonImmutable::now($timezone);

        $from = filled($filters['from'] ?? null)
            ? CarbonImmutable::parse((string) $filters['from'], $timezone)->startOfDay()
            : null;

        $to = filled($filters['to'] ?? null)
            ? CarbonImmutable::parse((string) $filters['to'], $timezone)->endOfDay()
            : null;

        if ($from !== null && $to !== null) {
            return [$from, $to, 'personalizado'];
        }

        $period = (string) ($filters['period'] ?? 'today');

        return match ($period) {
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay(), 'ayer'],
            'week' => [$now->startOfWeek()->startOfDay(), $now->endOfDay(), 'esta_semana'],
            'month' => [$now->startOfMonth()->startOfDay(), $now->endOfDay(), 'este_mes'],
            default => [$now->startOfDay(), $now->endOfDay(), 'hoy'],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function orderSummary(Order $order): array
    {
        return [
            'order_number' => $order->order_number,
            'status' => $order->status?->value ?? $order->status,
            'payment_status' => $order->payment_status?->value ?? $order->payment_status,
            'total' => round((float) $order->total, 2),
            'total_formatted' => $this->money((float) $order->total),
            'amount_paid' => $order->amountPaid(),
            'balance_due' => $order->balanceDue(),
            'balance_due_formatted' => $this->money($order->balanceDue()),
            'customer' => $order->user?->name ?? ($order->customer_snapshot['name'] ?? null),
            'phone' => $order->user?->phone ?? ($order->customer_snapshot['phone'] ?? null),
            'items_count' => (int) ($order->items_count ?? $order->items->count()),
            'created_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
        ];
    }

    private function money(float $amount): string
    {
        $currency = (string) config('ai_manager.reports.currency', 'PEN');

        return 'S/ '.number_format($amount, 2, '.', ',');
    }
}

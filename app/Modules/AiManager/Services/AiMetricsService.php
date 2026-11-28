<?php

namespace App\Modules\AiManager\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Models\AgentMemory;
use App\Modules\AiManager\Models\AgentRun;
use App\Modules\AiManager\Models\WaConversation;
use App\Modules\AiManager\Models\WaMessage;

/**
 * Métricas del AI Manager, con foco en la campaña del limpiavidrios.
 */
class AiMetricsService
{
    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $conversations = WaConversation::query();
        $orders = Order::query()->where('source', 'whatsapp');

        $runs = AgentRun::query();

        return [
            'conversations' => [
                'total' => (clone $conversations)->count(),
                'open' => (clone $conversations)->where('status', 'open')->count(),
                'handoff' => (clone $conversations)->where('status', 'handoff')->count(),
                'personal' => (clone $conversations)->whereHas('contact', fn ($query) => $query->where('is_personal', true))->count(),
            ],
            'messages' => [
                'inbound' => WaMessage::query()->where('direction', MessageDirection::INBOUND->value)->count(),
                'outbound' => WaMessage::query()->where('direction', MessageDirection::OUTBOUND->value)->count(),
            ],
            'orders' => [
                'total' => (clone $orders)->count(),
                'paid' => (clone $orders)->where('payment_status', PaymentStatus::PAID->value)->count(),
                'pending' => (clone $orders)->where('payment_status', '!=', PaymentStatus::PAID->value)->count(),
                'revenue' => round((float) (clone $orders)->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value])->sum('total'), 2),
            ],
            'agent' => [
                'runs' => (clone $runs)->count(),
                'done' => (clone $runs)->where('status', 'done')->count(),
                'failed' => (clone $runs)->where('status', 'failed')->count(),
                'avg_latency_ms' => (int) round((float) ((clone $runs)->avg('latency_ms') ?? 0)),
                'cost' => round((float) (clone $runs)->sum('cost'), 4),
            ],
            'avg_first_response_seconds' => $this->averageFirstResponse(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function campaign(): array
    {
        $productId = (int) config('ai_manager.campaign.product_id', 98);
        $keyword = (string) config('ai_manager.campaign.keyword', 'limpiavidrios');
        $product = Product::query()->find($productId);

        $campaignOrders = Order::query()->whereHas('items', fn ($query) => $query->where('product_id', $productId));
        $activeOrders = clone $campaignOrders;
        $activeOrders->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]);

        $paidOrders = (clone $campaignOrders)
            ->where('payment_status', PaymentStatus::PAID->value)
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]);

        $pendingOrders = (clone $campaignOrders)
            ->where('payment_status', '!=', PaymentStatus::PAID->value)
            ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]);

        $ordersCount = (clone $campaignOrders)->count();
        $paidCount = (clone $paidOrders)->count();
        $paidRevenue = round((float) (clone $paidOrders)->sum('total'), 2);

        $unitsPaid = (int) OrderItem::query()
            ->where('product_id', $productId)
            ->whereHas('order', fn ($query) => $query
                ->where('payment_status', PaymentStatus::PAID->value)
                ->whereNotIn('status', [OrderStatus::CANCELLED->value, OrderStatus::REFUNDED->value]))
            ->sum('quantity');

        $messageConversationIds = WaMessage::query()
            ->where('body', 'like', '%'.$keyword.'%')
            ->pluck('wa_conversation_id')
            ->unique();

        $memoryConversationIds = AgentMemory::query()
            ->whereNotNull('facts')
            ->get()
            ->filter(fn (AgentMemory $memory) => (int) ($memory->facts['order_draft']['product_id'] ?? 0) === $productId)
            ->pluck('wa_conversation_id');

        $campaignConversations = $messageConversationIds->merge($memoryConversationIds)->unique()->count();

        $withProduct = 0;
        $withAgency = 0;
        $withDni = 0;

        foreach (AgentMemory::query()->whereNotNull('facts')->get() as $memory) {
            $draft = $memory->facts['order_draft'] ?? null;

            if (! is_array($draft) || (int) ($draft['product_id'] ?? 0) !== $productId) {
                continue;
            }

            $withProduct++;

            if (! empty($draft['agency_id'])) {
                $withAgency++;
            }

            if (! empty($draft['dni'])) {
                $withDni++;
            }
        }

        $agencyCounts = [];

        foreach ((clone $campaignOrders)->get(['address_snapshot']) as $order) {
            $name = $order->address_snapshot['pickup_agency']['name'] ?? null;

            if (is_string($name) && $name !== '') {
                $agencyCounts[$name] = ($agencyCounts[$name] ?? 0) + 1;
            }
        }

        arsort($agencyCounts);

        return [
            'product_id' => $productId,
            'product_name' => $product?->name ?? config('ai_manager.campaign.name'),
            'stock' => $product?->availableStock() ?? 0,
            'price' => $product?->minPrice(),
            'conversations' => $campaignConversations,
            'orders' => $ordersCount,
            'paid_orders' => $paidCount,
            'pending_orders' => (clone $pendingOrders)->count(),
            'revenue' => $paidRevenue,
            'total_revenue' => round((float) $activeOrders->sum('total'), 2),
            'units_paid' => $unitsPaid,
            'average_ticket' => $paidCount > 0 ? round($paidRevenue / $paidCount, 2) : 0.0,
            'conversion' => $campaignConversations > 0
                ? round($paidCount / $campaignConversations * 100, 1)
                : 0.0,
            'funnel' => [
                'conversations' => $campaignConversations,
                'with_product' => $withProduct,
                'with_agency' => $withAgency,
                'with_dni' => $withDni,
                'orders' => $ordersCount,
                'paid' => $paidCount,
            ],
            'top_agencies' => array_slice($agencyCounts, 0, 5, true),
            'pending' => (clone $pendingOrders)
                ->with('items')
                ->latest('created_at')
                ->limit(6)
                ->get()
                ->map(fn (Order $order) => [
                    'order_number' => $order->order_number,
                    'customer' => $order->customer_snapshot['name'] ?? 'Cliente',
                    'phone' => $order->customer_snapshot['phone'] ?? null,
                    'total' => round((float) $order->total, 2),
                    'created_at' => $order->created_at?->format('d/m H:i'),
                ])
                ->all(),
        ];
    }

    private function averageFirstResponse(): int
    {
        $conversations = WaConversation::query()
            ->with(['messages' => fn ($query) => $query->orderBy('id')])
            ->latest('last_message_at')
            ->limit(200)
            ->get();

        $deltas = [];

        foreach ($conversations as $conversation) {
            $messages = $conversation->messages;

            foreach ($messages as $index => $message) {
                if ($message->direction !== MessageDirection::INBOUND) {
                    continue;
                }

                $reply = $messages->slice($index + 1)->first(
                    fn (WaMessage $candidate) => $candidate->direction === MessageDirection::OUTBOUND
                );

                if ($reply !== null) {
                    $deltas[] = max(0, (int) $message->created_at->diffInSeconds($reply->created_at));
                }

                break;
            }
        }

        return $deltas === [] ? 0 : (int) round(array_sum($deltas) / count($deltas));
    }
}

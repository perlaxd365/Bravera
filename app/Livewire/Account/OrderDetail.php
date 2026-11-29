<?php

namespace App\Livewire\Account;

use App\Models\Order;
use App\Services\ShalomTrackingService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.account')]
class OrderDetail extends Component
{
    public ?Order $order = null;

    public ?array $shalomTracking = null;

    public function mount(?Order $order): void
    {
        $this->order = $order?->load([
            'items.variant.images',
            'items.product.variants.images',
            'items.product.courseAssets',
            'items.supplierVariant.supplier',
            'payment',
            'supplierOrders.supplier',
        ]);

        abort_unless($this->order, 404);

        if ($this->order->user_id !== auth()->id()) {
            abort(403);
        }

        if ($this->order->shalom_stage_override) {
            $this->shalomTracking = app(ShalomTrackingService::class)->manual(
                $this->order->shalom_stage_override,
                $this->order->shalom_order_number,
                $this->order->shalom_order_code,
                $this->order->shalom_tracking
            );
        } elseif ($this->order->shalom_order_number && $this->order->shalom_order_code) {
            $fresh = app(ShalomTrackingService::class)->track(
                $this->order->shalom_order_number,
                $this->order->shalom_order_code
            );

            $tracking = $fresh ?? $this->order->shalom_tracking;

            if (! is_array($tracking)) {
                $stage = in_array($this->order->status->value, ['delivered', 'completed'], true) ? 'entregado' : 'origen';
                $tracking = app(ShalomTrackingService::class)->manual(
                    $stage,
                    $this->order->shalom_order_number,
                    $this->order->shalom_order_code
                );
            }

            $this->shalomTracking = $tracking;

            if (is_array($fresh)) {
                $this->order->updateQuietly([
                    'shalom_tracking' => $fresh,
                    'shalom_tracking_checked_at' => now(),
                ]);
            }
        }
    }

    public function render()
    {
        return view('livewire.account.order-detail');
    }
}

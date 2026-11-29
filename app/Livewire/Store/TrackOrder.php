<?php

namespace App\Livewire\Store;

use App\Models\Order;
use App\Services\ShalomTrackingService;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('store.layouts.app')]
class TrackOrder extends Component
{
    public string $dni = '';

    public ?Order $order = null;

    public ?array $tracking = null;

    public bool $searched = false;

    public ?string $error = null;

    public function updatedDni($value): void
    {
        $this->dni = substr(preg_replace('/\D+/', '', (string) $value) ?? '', 0, 8);
    }

    public function search(ShalomTrackingService $service): void
    {
        $this->searched = true;
        $this->order = null;
        $this->tracking = null;
        $this->error = null;

        $dni = trim($this->dni);

        if (! preg_match('/^\d{8}$/', $dni)) {
            $this->error = 'Ingresa un DNI válido de 8 dígitos.';

            return;
        }

        $order = Order::query()
            ->where(function ($query) use ($dni) {
                $query->where('customer_snapshot->dni', $dni)
                    ->orWhere('customer_snapshot->identification_number', $dni)
                    ->orWhere('address_snapshot->pickup_dni', $dni);
            })
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->latest('created_at')
            ->first();

        if (! $order) {
            $this->error = 'No encontramos pedidos registrados con ese DNI.';

            return;
        }

        $this->order = $order->load(['items.product', 'items.variant']);

        if ($order->shalom_stage_override) {
            $this->tracking = $service->manual(
                $order->shalom_stage_override,
                $order->shalom_order_number,
                $order->shalom_order_code,
                $order->shalom_tracking
            );
        } elseif ($order->shalom_order_number && $order->shalom_order_code) {
            $this->tracking = $service->track($order->shalom_order_number, $order->shalom_order_code)
                ?? $order->shalom_tracking;

            if (! is_array($this->tracking)) {
                $stage = in_array($order->status->value, ['delivered', 'completed'], true) ? 'entregado' : 'origen';
                $this->tracking = $service->manual(
                    $stage,
                    $order->shalom_order_number,
                    $order->shalom_order_code
                );
            }
        }
    }

    public function render()
    {
        return view('livewire.store.track-order')
            ->title('Rastrea tu pedido por DNI | Brevare')
            ->layoutData([
                'seoDescription' => 'Consulta el estado de tu último pedido en Brevare ingresando tu DNI: productos, detalle de envío y seguimiento Shalom.',
                'seoImage' => asset('images/brevare-organization-1024.png'),
                'canonicalUrl' => route('store.tracking'),
                'noIndex' => false,
            ]);
    }
}

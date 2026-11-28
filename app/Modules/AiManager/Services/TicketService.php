<?php

namespace App\Modules\AiManager\Services;

use App\Models\Order;
use Illuminate\Support\Facades\URL;

class TicketService
{
    public function url(Order $order): string
    {
        return URL::temporarySignedRoute(
            'store.ticket',
            now()->addDays((int) config('ai_manager.orders.ticket_days', 30)),
            ['order' => $order->order_number],
        );
    }

    public function text(Order $order): string
    {
        $order->loadMissing('items');

        $item = $order->items->first();
        $agency = $order->address_snapshot['pickup_agency'] ?? null;
        $dni = $order->customer_snapshot['dni'] ?? ($order->address_snapshot['pickup_dni'] ?? null);

        $lines = [
            '*Pedido '.$order->order_number.'*',
            '',
            'Producto: '.($item?->product_name ?? 'Producto').' x'.(int) ($item?->quantity ?? 1),
            'Total: S/ '.number_format((float) $order->total, 2),
        ];

        if (is_array($agency)) {
            $location = trim(implode(', ', array_filter([
                $agency['address'] ?? null,
                $agency['district'] ?? null,
                $agency['province'] ?? null,
            ])));

            $lines[] = 'Agencia Shalom: '.$location;
        }

        if ($dni) {
            $lines[] = 'DNI de recojo: '.$dni;
        }

        if ($order->pickup_code) {
            $lines[] = 'Código de recojo: '.$order->pickup_code;
        }

        $lines[] = 'Pago: Yape/Plin por verificar';
        $lines[] = '';
        $lines[] = 'Ver ticket: '.$this->url($order);

        return implode("\n", $lines);
    }
}

<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Contracts\View\View;

class TicketController extends Controller
{
    public function __invoke(Order $order): View
    {
        $order->load([
            'items.variant.images',
            'items.product',
            'payments',
        ]);

        return view('store.ticket', [
            'order' => $order,
        ]);
    }
}

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket {{ $order->order_number }} — Brevare</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0f3; font-family: ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; color: #111827; }
        .wrap { padding: 22px 12px 40px; display: flex; justify-content: center; }
        .ticket { width: 460px; max-width: 100%; background: #fff; border-radius: 16px; padding: 26px; box-shadow: 0 12px 40px rgba(15,23,42,.12); }
        .brandbar { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
        .logo { height: 42px; width: auto; display: block; }
        .ticket-label { font-size: 10px; font-weight: 800; letter-spacing: .16em; text-transform: uppercase; color: #6b7280; text-align: right; }
        .order-number { font-size: 15px; font-weight: 900; color: #111827; text-align: right; }
        .order-date { font-size: 11px; color: #6b7280; text-align: right; margin-top: 2px; }
        .badge { display: inline-block; border-radius: 999px; padding: 3px 10px; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-paid { background: #d1fae5; color: #065f46; }
        .divider { height: 1px; background: #e5e7eb; margin: 16px 0; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .box { border: 1px solid #e5e7eb; border-radius: 12px; padding: 10px 12px; }
        .box .title { margin: 0 0 4px; font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; color: #6b7280; }
        .box p { margin: 1px 0; font-size: 12px; line-height: 1.45; }
        .box strong { color: #111827; }
        .muted { color: #6b7280; font-size: 11px; }
        .shalom-pill { display: inline-block; background: #e11d2e; color: #fff; border-radius: 6px; padding: 2px 8px; font-size: 11px; font-weight: 900; letter-spacing: .06em; }
        .pickup-code { margin-top: 12px; border: 2px dashed #111827; border-radius: 12px; padding: 10px 12px; text-align: center; }
        .pickup-code .label { font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: .14em; color: #6b7280; }
        .pickup-code .value { font-size: 26px; font-weight: 900; letter-spacing: .18em; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th { font-size: 9px; text-transform: uppercase; letter-spacing: .08em; color: #6b7280; text-align: left; padding: 0 6px 6px; border-bottom: 1px solid #e5e7eb; }
        td { padding: 8px 6px; font-size: 12px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; }
        .r { text-align: right; }
        .item-cell { display: flex; align-items: center; gap: 8px; }
        .item-thumb { width: 38px; height: 38px; flex: 0 0 38px; border-radius: 8px; object-fit: cover; border: 1px solid #e5e7eb; background: #f3f4f6; display: block; }
        .item-name { font-weight: 600; color: #111827; }
        .totals { margin-top: 12px; }
        .row { display: flex; justify-content: space-between; padding: 3px 0; font-size: 12.5px; }
        .row.total { border-top: 2px solid #111827; margin-top: 6px; padding-top: 8px; font-size: 17px; font-weight: 900; }
        .row.paid { color: #047857; font-weight: 800; }
        .row.pending { color: #b45309; font-weight: 800; }
        .payments { margin-top: 16px; border: 1px solid #e5e7eb; border-radius: 12px; padding: 10px 12px; }
        .payments .title { margin: 0 0 6px; font-size: 9px; font-weight: 800; text-transform: uppercase; letter-spacing: .1em; color: #6b7280; }
        .payment-row { display: flex; align-items: center; justify-content: space-between; padding: 5px 0; border-top: 1px solid #f3f4f6; }
        .payment-row:first-of-type { border-top: 0; }
        .footer { margin-top: 16px; border-top: 1px dashed #d1d5db; padding-top: 10px; text-align: center; }
        .footer p { margin: 2px 0; font-size: 10px; color: #6b7280; }
        .footer .web { font-weight: 800; color: #111827; letter-spacing: .04em; }
        @media (max-width: 420px) {
            .grid { grid-template-columns: 1fr; }
        }
        @media print {
            body { background: #fff; }
            .wrap { padding: 0; }
            .ticket { box-shadow: none; border-radius: 0; width: 100%; max-width: none; padding: 0; }
            @page { margin: 12mm; }
        }
    </style>
</head>
<body>
    @php
        $customer = $order->customer_snapshot ?? [];
        $address = $order->address_snapshot ?? [];
        $pickup = $address['pickup_agency'] ?? null;
        $paid = $order->amountPaid();
        $balance = $order->balanceDue();
        $payments = $order->payments->where('status', \App\Enums\PaymentStatus::PAID);
        $methodLabels = ['yape' => 'Yape', 'plin' => 'Plin', 'transferencia' => 'Transferencia', 'card' => 'Tarjeta', 'cash' => 'Efectivo'];
    @endphp

    <div class="wrap">
        <div class="ticket">
            <div class="brandbar">
                <img src="{{ asset('images/brevare-organization-1024.png') }}" alt="Brevare" class="logo">
                <div>
                    <div class="ticket-label">Ticket de pedido</div>
                    <div class="order-number">{{ $order->order_number }}</div>
                    <div class="order-date">{{ $order->created_at?->format('d/m/Y H:i') }}</div>
                    <div style="text-align:right;margin-top:6px">
                        @if ($balance > 0)
                            <span class="badge badge-pending">Saldo pendiente</span>
                        @else
                            <span class="badge badge-paid">Pagado</span>
                        @endif
                    </div>
                </div>
            </div>

            <div class="divider"></div>

            <div class="grid">
                <div class="box">
                    <p class="title">Cliente</p>
                    <p><strong>{{ $customer['name'] ?? '—' }}</strong></p>
                    <p class="muted">DNI: {{ $customer['dni'] ?? '—' }}</p>
                    <p class="muted">Tel.: {{ $customer['phone'] ?? '—' }}</p>
                </div>
                <div class="box">
                    <p class="title">Entrega</p>
                    @if ($pickup)
                        <p><span class="shalom-pill">shalom</span></p>
                        <p><strong>{{ $pickup['address'] ?? $pickup['name'] ?? '' }}</strong></p>
                        <p class="muted">{{ $pickup['district'] ?? '' }} — {{ $pickup['province'] ?? '' }}</p>
                        <p class="muted">Envío por agencia · se paga al recoger</p>
                    @else
                        <p><strong>Recojo en almacén</strong></p>
                        <p class="muted">{{ $address['address'] ?? '' }}</p>
                        <p class="muted">8 a.m. – 8 p.m. · 900 407 353</p>
                    @endif
                    <p class="muted">DNI de recojo: {{ $address['pickup_dni'] ?? ($customer['dni'] ?? '—') }}</p>
                </div>
            </div>

            @if ($order->pickup_code)
                <div class="pickup-code">
                    <div class="label">Código de recojo</div>
                    <div class="value">{{ $order->pickup_code }}</div>
                </div>
            @endif

            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th class="r">Cant.</th>
                        <th class="r">P. unit.</th>
                        <th class="r">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        <tr>
                            <td>
                                <div class="item-cell">
                                    @php($image = $item->imageUrl(160))
                                    @if ($image)
                                        <img src="{{ $image }}" alt="{{ $item->product_name }}" class="item-thumb">
                                    @endif
                                    <div>
                                        <div class="item-name">{{ $item->product_name }}</div>
                                        @if ($item->variant_sku)<div class="muted">{{ $item->variant_sku }}</div>@endif
                                    </div>
                                </div>
                            </td>
                            <td class="r">{{ $item->quantity }}</td>
                            <td class="r">S/ {{ number_format((float) $item->unit_price, 2) }}</td>
                            <td class="r">S/ {{ number_format((float) $item->line_subtotal, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="totals">
                <div class="row"><span>Subtotal</span><span>S/ {{ number_format((float) $order->subtotal, 2) }}</span></div>
                @if ((float) $order->discount_total > 0)
                    <div class="row" style="color:#047857;font-weight:800"><span>Descuento aplicado</span><span>− S/ {{ number_format((float) $order->discount_total, 2) }}</span></div>
                @endif
                <div class="row"><span>Envío</span><span>{{ $pickup ? 'Se paga al recoger' : 'Gratis' }}</span></div>
                <div class="row total"><span>Total</span><span>S/ {{ number_format((float) $order->total, 2) }}</span></div>
                <div class="row paid"><span>Abonado</span><span>S/ {{ number_format($paid, 2) }}</span></div>
                @if ($balance > 0)
                    <div class="row pending"><span>Saldo pendiente</span><span>S/ {{ number_format($balance, 2) }}</span></div>
                @endif
            </div>

            @if ($payments->isNotEmpty())
                <div class="payments">
                    <p class="title">Pago registrado</p>
                    @foreach ($payments->sortByDesc('id') as $payment)
                        <div class="payment-row">
                            <span class="muted">{{ $methodLabels[$payment->method] ?? ucfirst((string) $payment->method) }} · {{ $payment->paid_at?->format('d/m/Y') ?? $payment->created_at?->format('d/m/Y') }}</span>
                            <span style="font-weight:800">S/ {{ number_format((float) $payment->amount, 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="footer">
                <p class="web">brevare.com</p>
                <p>Gracias por tu compra.</p>
                @if ($pickup)
                    <p>Te avisaremos cuando tu pedido llegue a la agencia Shalom. Presenta tu DNI para recogerlo.</p>
                @else
                    <p>Presenta este ticket al recoger tu pedido en nuestro almacén.</p>
                @endif
            </div>
        </div>
    </div>
</body>
</html>

<div class="space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.2em] text-gray-400">AI Manager · WhatsApp</p>
            <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-gray-900 sm:text-3xl">Campaña {{ $campaign['product_name'] }}</h1>
            <p class="mt-1 text-sm text-gray-500">
                Stock: <strong class="text-gray-800">{{ $campaign['stock'] }} unidades</strong>
                · Precio: <strong class="text-gray-800">S/ {{ number_format((float) ($campaign['price'] ?? 0), 2) }}</strong>
                · 2 unidades: <strong class="text-gray-800">S/ 43</strong>
            </p>
        </div>
        <a href="{{ route('admin.ai.conversations') }}"
            class="inline-flex items-center gap-1.5 rounded-full bg-gray-900 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-700">
            <flux:icon name="chat-bubble-left-right" class="size-4" /> Ver conversaciones
        </a>
    </header>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl bg-gradient-to-br from-stone-900 to-stone-800 p-5 text-white shadow-sm">
            <p class="text-xs font-semibold text-white/60">Interesados en la campaña</p>
            <p class="mt-3 text-3xl font-extrabold">{{ $campaign['conversations'] }}</p>
            <p class="mt-1 text-[11px] text-white/50">Conversaciones que mencionaron el producto</p>
        </div>
        <div class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-semibold text-gray-500">Pedidos pagados</p>
            <p class="mt-3 text-3xl font-extrabold text-gray-900">{{ $campaign['paid_orders'] }}</p>
            <p class="mt-1 text-[11px] text-gray-500">Pendientes de pago: <strong class="text-amber-700">{{ $campaign['pending_orders'] }}</strong></p>
        </div>
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50/60 p-5">
            <p class="text-xs font-semibold text-emerald-800">Ingresos cobrados</p>
            <p class="mt-3 text-3xl font-extrabold text-emerald-800">S/ {{ number_format((float) $campaign['revenue'], 2) }}</p>
            <p class="mt-1 text-[11px] text-emerald-700/70">Ticket promedio: S/ {{ number_format((float) $campaign['average_ticket'], 2) }}</p>
        </div>
        <div class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-semibold text-gray-500">Unidades pagadas</p>
            <p class="mt-3 text-3xl font-extrabold text-gray-900">{{ $campaign['units_paid'] }}</p>
            <p class="mt-1 text-[11px] text-gray-500">Conversión: <strong class="text-gray-800">{{ $campaign['conversion'] }}%</strong></p>
        </div>
    </div>

    <div class="grid gap-4 xl:grid-cols-3">
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm xl:col-span-2">
            <h2 class="font-bold text-gray-900">Embudo de la campaña</h2>
            <p class="mt-1 text-xs text-gray-500">Interesados → producto → agencia → DNI → pedido → pagado.</p>

            <div class="mt-5 space-y-3">
                @php($funnel = $campaign['funnel'])
                @php($max = max(1, (int) $funnel['conversations']))
                @foreach ([
                    'Conversaciones' => $funnel['conversations'],
                    'Con producto' => $funnel['with_product'],
                    'Con agencia' => $funnel['with_agency'],
                    'Con DNI' => $funnel['with_dni'],
                    'Pedidos creados' => $funnel['orders'],
                    'Pagados' => $funnel['paid'],
                ] as $label => $value)
                    <div>
                        <div class="flex items-center justify-between text-xs font-semibold text-gray-600">
                            <span>{{ $label }}</span>
                            <span>{{ $value }}</span>
                        </div>
                        <div class="mt-1 h-2.5 overflow-hidden rounded-full bg-gray-100">
                            <div class="h-full rounded-full bg-gradient-to-r from-emerald-600 to-emerald-400"
                                style="width: {{ min(100, (int) round(($value / $max) * 100)) }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="font-bold text-gray-900">Agencias más usadas</h2>
            <div class="mt-4 divide-y divide-gray-100">
                @forelse ($campaign['top_agencies'] as $agency => $count)
                    <div class="flex items-center justify-between py-2 text-sm">
                        <span class="text-gray-700">{{ $agency }}</span>
                        <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-bold text-gray-700">{{ $count }}</span>
                    </div>
                @empty
                    <p class="py-6 text-center text-sm text-gray-500">Aún no hay pedidos con agencia.</p>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid gap-4 xl:grid-cols-3">
        <section class="overflow-hidden rounded-2xl border border-amber-200 bg-amber-50/50 shadow-sm xl:col-span-2">
            <header class="flex items-center justify-between border-b border-amber-200/60 px-5 py-4">
                <h2 class="font-bold text-amber-900">Pagos pendientes de la campaña</h2>
                <span class="rounded-full bg-amber-200/70 px-2.5 py-0.5 text-xs font-bold text-amber-900">{{ $campaign['pending_orders'] }}</span>
            </header>
            <div class="responsive-table-scroll" role="region" aria-label="Pagos pendientes" tabindex="0">
                <table class="min-w-full divide-y divide-amber-200/60 text-sm">
                    <thead class="bg-amber-100/50 text-left text-[11px] font-semibold uppercase tracking-wide text-amber-800">
                        <tr>
                            <th class="px-5 py-3">Pedido</th>
                            <th class="px-5 py-3">Cliente</th>
                            <th class="px-5 py-3 text-right">Total</th>
                            <th class="px-5 py-3 text-right">Fecha</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-amber-200/40">
                        @forelse ($campaign['pending'] as $pending)
                            <tr>
                                <td class="px-5 py-3 font-semibold text-amber-900">{{ $pending['order_number'] }}</td>
                                <td class="px-5 py-3 text-amber-900/80">{{ $pending['customer'] }}<span class="block text-[11px] text-amber-800/60">{{ $pending['phone'] }}</span></td>
                                <td class="px-5 py-3 text-right font-semibold text-amber-900">S/ {{ number_format((float) $pending['total'], 2) }}</td>
                                <td class="px-5 py-3 text-right text-xs text-amber-800/70">{{ $pending['created_at'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-10 text-center text-sm text-amber-800/70">Sin pagos pendientes. 🎉</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <h2 class="font-bold text-gray-900">Salud del agente</h2>
            <div class="mt-4 space-y-3 text-sm">
                <div class="flex items-center justify-between"><span class="text-gray-500">Trabajos</span><span class="font-semibold text-gray-900">{{ $overview['agent']['runs'] }}</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Completados</span><span class="font-semibold text-emerald-700">{{ $overview['agent']['done'] }}</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Fallidos</span><span class="font-semibold text-red-600">{{ $overview['agent']['failed'] }}</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Latencia promedio</span><span class="font-semibold text-gray-900">{{ number_format($overview['agent']['avg_latency_ms'] / 1000, 1) }} s</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Costo IA</span><span class="font-semibold text-gray-900">$ {{ number_format((float) $overview['agent']['cost'], 4) }}</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">1ª respuesta</span><span class="font-semibold text-gray-900">{{ $overview['avg_first_response_seconds'] }} s</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Handoff</span><span class="font-semibold text-amber-700">{{ $overview['conversations']['handoff'] }}</span></div>
                <div class="flex items-center justify-between"><span class="text-gray-500">Personales</span><span class="font-semibold text-gray-900">{{ $overview['conversations']['personal'] }}</span></div>
            </div>
        </section>
    </div>
</div>

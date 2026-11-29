<div>
    <div class="mx-auto max-w-7xl">
        <div class="mb-6">
            <a href="{{ route('admin.orders.index') }}" class="inline-flex items-center gap-1.5 text-sm font-medium text-gray-700 transition hover:text-gray-900">
                <flux:icon name="arrow-left" class="size-4" /> Pedidos
            </a>

            <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
                <h1 class="break-words text-xl font-bold tracking-tight text-gray-900 sm:text-2xl">Pedido {{ $order->order_number }}</h1>
                <div class="flex flex-wrap gap-2">
                    <x-brevare.badge :color="$order->status->badgeColor()">{{ $order->status->label() }}</x-brevare.badge>
                    <x-brevare.badge :color="$order->payment_status->badgeColor()">{{ $order->payment_status->label() }}</x-brevare.badge>
                </div>
            </div>
        </div>

        @if ($order->status->isActive())
            <div class="mb-6 flex flex-wrap items-center gap-3 rounded-2xl border border-gray-200 bg-white px-4 py-4 shadow-sm sm:px-6">
                <span class="w-full text-sm font-semibold text-gray-900 sm:w-auto">Cambiar estado:</span>
                <div class="relative w-full sm:w-auto">
                    <select wire:model="currentStatus" wire:loading.attr="disabled" wire:target="updateStatus"
                        class="appearance-none rounded-full border border-gray-300 bg-white py-2 pl-4 pr-9 text-sm focus:border-gray-900 focus:outline-none focus:ring-2 focus:ring-gray-900/10">
                        @foreach (\App\Enums\OrderStatus::cases() as $s)
                            <option value="{{ $s->value }}">{{ $s->label() }}</option>
                        @endforeach
                    </select>
                    <flux:icon name="chevron-down" variant="mini" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-gray-400" />
                </div>
                <button wire:click="updateStatus" wire:loading.attr="disabled" wire:target="updateStatus"
                    class="inline-flex w-full items-center justify-center gap-1.5 rounded-full bg-gray-900 px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-gray-800 disabled:cursor-wait disabled:opacity-60 sm:w-auto">
                    <span wire:loading.remove wire:target="updateStatus" class="inline-flex items-center gap-1.5">
                        <flux:icon name="check" class="size-4" /> Actualizar
                    </span>
                    <span wire:loading wire:target="updateStatus" class="inline-flex items-center gap-1.5">
                        <flux:icon name="arrow-path" class="size-4 animate-spin" /> Actualizando…
                    </span>
                </button>
                <span class="text-xs text-gray-500">Se enviará un correo al cliente con el nuevo estado.</span>
            </div>
        @endif

        <div class="grid gap-6 lg:grid-cols-3">

            <div class="space-y-6 lg:col-span-2">

                <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-4 sm:px-6">
                        <h2 class="font-bold text-gray-900">
                            <flux:icon name="cube" class="mr-1.5 inline size-4 text-gray-400" /> Productos
                        </h2>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($order->hasCancelledItems())
                                <x-brevare.badge color="danger">Cancelado: S/ {{ number_format($order->cancelledTotal(), 2) }}</x-brevare.badge>
                            @endif
                            @if ($order->activeItems()->exists())
                                <button wire:click="$set('showCancelWholeOrder', true)"
                                    class="inline-flex items-center gap-1.5 rounded-full border border-red-200 px-4 py-1.5 text-sm font-medium text-red-600 transition hover:bg-red-50">
                                    <flux:icon name="x-circle" class="size-4" /> Cancelar pedido completo
                                </button>
                            @endif
                        </div>
                    </header>

                    @if ($showCancelWholeOrder)
                        <div class="border-b border-red-100 bg-red-50/50 px-6 py-5">
                            <h3 class="text-sm font-semibold text-red-700">Cancelar el pedido {{ $order->order_number }} completo</h3>
                            <p class="mt-1 text-sm text-gray-600">
                                Se cancelarán los {{ $order->activeItems()->count() }} producto(s) aún activos,
                                se devolverá el stock a los proveedores y se cancelarán las órdenes de compra.
                                El cliente recibirá un correo de aviso.
                            </p>
                            <div class="mt-3 flex flex-wrap items-center gap-2">
                                <input type="text" wire:model="cancelWholeOrderReason"
                                    placeholder="Motivo (opcional)"
                                    class="w-full max-w-xs rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-500/10">
                                <button wire:click="cancelWholeOrder" wire:loading.attr="disabled" wire:target="cancelWholeOrder"
                                    class="rounded-full bg-red-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-500 disabled:cursor-wait disabled:opacity-60">
                                    <span wire:loading.remove wire:target="cancelWholeOrder">Sí, cancelar el pedido</span>
                                    <span wire:loading wire:target="cancelWholeOrder">Cancelando…</span>
                                </button>
                                <button wire:click="$set('showCancelWholeOrder', false)" wire:loading.attr="disabled" wire:target="cancelWholeOrder"
                                    class="rounded-full border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-600 transition hover:bg-gray-50">
                                    Volver
                                </button>
                            </div>
                        </div>
                    @endif

                    <div class="responsive-table-scroll hidden md:block" role="region" aria-label="Tabla desplazable horizontalmente" tabindex="0">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                    <th class="px-6 py-3">Producto</th>
                                    <th class="px-6 py-3 text-center">Cant.</th>
                                    <th class="px-6 py-3 text-right">Precio</th>
                                    <th class="px-6 py-3 text-right">Subtotal</th>
                                    <th class="px-6 py-3 text-right">Acción</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($order->items as $item)
                                    @php $image = $item->imageUrl(160); @endphp
                                    <tr wire:key="item-{{ $item->id }}" class="{{ $item->isActive() ? '' : 'bg-red-50/40' }}">
                                        <td class="px-6 py-4">
                                            <div class="flex items-center gap-3">
                                                @if ($image)
                                                    <img src="{{ $image }}" alt="{{ $item->product_name }}" loading="lazy"
                                                        class="size-14 shrink-0 rounded-xl border border-gray-100 object-cover {{ $item->isActive() ? '' : 'opacity-50 grayscale' }}">
                                                @else
                                                    <span class="flex size-14 shrink-0 items-center justify-center rounded-xl border border-gray-100 bg-gray-50 text-gray-300">
                                                        <flux:icon name="cube" class="size-5" />
                                                    </span>
                                                @endif
                                                <div class="min-w-0">
                                                    <div class="font-semibold text-gray-900 {{ $item->isActive() ? '' : 'line-through opacity-60' }}">
                                                        {{ $item->product_name }}
                                                    </div>
                                                    <div class="text-xs text-gray-500">{{ $item->supplier_name }}</div>
                                                    @unless ($item->isActive())
                                                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                            <x-brevare.badge :color="$item->status->badgeColor()">{{ $item->status->label() }}</x-brevare.badge>
                                                            @if ($item->cancellation_reason)
                                                                <span class="text-xs italic text-gray-500">{{ $item->cancellation_reason }}</span>
                                                            @endif
                                                        </div>
                                                    @endunless
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 text-center text-gray-900">{{ $item->quantity }}</td>
                                        <td class="px-6 py-4 text-right text-gray-900">S/ {{ number_format((float) $item->unit_price, 2) }}</td>
                                        <td class="px-6 py-4 text-right font-medium text-gray-900">S/ {{ number_format((float) $item->line_subtotal, 2) }}</td>
                                        <td class="px-6 py-4 text-right">
                                            @if ($item->isActive())
                                                @if ($showCancelFor[$item->id] ?? false)
                                                    <div class="ml-auto w-full max-w-xs space-y-2 text-left">
                                                        <input type="text" wire:model="cancelReason.{{ $item->id }}"
                                                            placeholder="Motivo (opcional)"
                                                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-gray-900 focus:outline-none focus:ring-2 focus:ring-gray-900/10">
                                                        <div class="flex justify-end gap-2">
                                                            <button wire:click="$set('showCancelFor.{{ $item->id }}', false)"
                                                                class="rounded-full border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 transition hover:bg-gray-50">
                                                                Volver
                                                            </button>
                                                            <button wire:click="cancelItem({{ $item->id }})"
                                                                wire:confirm="¿Cancelar este producto del pedido? Se notificará al cliente por correo."
                                                                class="rounded-full bg-red-600 px-3 py-1.5 text-xs font-semibold text-white transition hover:bg-red-500">
                                                                Confirmar
                                                            </button>
                                                        </div>
                                                    </div>
                                                @else
                                                    <button wire:click="toggleCancelForm({{ $item->id }})"
                                                        class="inline-flex items-center gap-1 rounded-full border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 transition hover:bg-red-50">
                                                        <flux:icon name="x-circle" class="size-3.5" /> Cancelar producto
                                                    </button>
                                                @endif
                                            @else
                                                <button wire:click="restoreItem({{ $item->id }})"
                                                    class="inline-flex items-center gap-1 rounded-full border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 transition hover:bg-gray-50">
                                                    <flux:icon name="arrow-uturn-left" class="size-3.5" /> Reactivar
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot class="bg-gray-50 text-sm">
                                <tr>
                                    <td colspan="4" class="px-6 py-3 text-right text-gray-500">Subtotal</td>
                                    <td class="px-6 py-3 text-right font-semibold text-gray-900">S/ {{ number_format((float) $order->subtotal, 2) }}</td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="px-6 py-3 text-right text-gray-500">Envío pagado ahora</td>
                                    <td class="px-6 py-3 text-right font-semibold text-gray-900">S/ {{ number_format((float) $order->shipping_total, 2) }}</td>
                                </tr>
                                @if ((float) $order->cod_shipping_amount > 0)
                                    <tr>
                                        <td colspan="4" class="px-6 py-3 text-right text-emerald-700">Envío a cobrar en Shalom</td>
                                        <td class="px-6 py-3 text-right font-semibold text-emerald-700">S/ {{ number_format((float) $order->cod_shipping_amount, 2) }}</td>
                                    </tr>
                                @endif
                                @if ((float) $order->discount_total > 0)
                                    <tr>
                                        <td colspan="4" class="px-6 py-3 text-right text-gray-500">Descuento ({{ $order->coupon_code }})</td>
                                        <td class="px-6 py-3 text-right font-semibold text-emerald-700">- S/ {{ number_format((float) $order->discount_total, 2) }}</td>
                                    </tr>
                                @endif
                                <tr>
                                    <td colspan="4" class="px-6 py-3 text-right font-bold text-gray-900">Total</td>
                                    <td class="px-6 py-3 text-right font-extrabold text-gray-900">S/ {{ number_format((float) $order->total, 2) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    {{-- Vista móvil: tarjetas en lugar de tabla --}}
                    <div class="divide-y divide-gray-100 md:hidden">
                        @foreach ($order->items as $item)
                            @php $image = $item->imageUrl(160); @endphp
                            <div class="px-4 py-4 {{ $item->isActive() ? '' : 'bg-red-50/40' }}">
                                <div class="flex items-start gap-3">
                                    @if ($image)
                                        <img src="{{ $image }}" alt="{{ $item->product_name }}" loading="lazy"
                                            class="size-14 shrink-0 rounded-xl border border-gray-100 object-cover {{ $item->isActive() ? '' : 'opacity-50 grayscale' }}">
                                    @else
                                        <span class="flex size-14 shrink-0 items-center justify-center rounded-xl border border-gray-100 bg-gray-50 text-gray-300">
                                            <flux:icon name="cube" class="size-5" />
                                        </span>
                                    @endif
                                    <div class="min-w-0 flex-1">
                                        <p class="font-semibold text-gray-900 {{ $item->isActive() ? '' : 'line-through opacity-60' }}">{{ $item->product_name }}</p>
                                        <p class="text-xs text-gray-500">{{ $item->supplier_name }}</p>
                                        <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600">
                                            <span>{{ $item->quantity }} × S/ {{ number_format((float) $item->unit_price, 2) }}</span>
                                            <span class="font-semibold text-gray-900">S/ {{ number_format((float) $item->line_subtotal, 2) }}</span>
                                        </div>
                                        @unless ($item->isActive())
                                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                <x-brevare.badge :color="$item->status->badgeColor()">{{ $item->status->label() }}</x-brevare.badge>
                                                @if ($item->cancellation_reason)
                                                    <span class="text-xs italic text-gray-500">{{ $item->cancellation_reason }}</span>
                                                @endif
                                            </div>
                                        @endunless
                                        <div class="mt-2">
                                            @if ($item->isActive())
                                                @if ($showCancelFor[$item->id] ?? false)
                                                    <div class="space-y-2">
                                                        <input type="text" wire:model="cancelReason.{{ $item->id }}" placeholder="Motivo (opcional)"
                                                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm">
                                                        <div class="flex gap-2">
                                                            <button wire:click="cancelItem({{ $item->id }})" wire:confirm="¿Cancelar este producto del pedido?"
                                                                class="rounded-full bg-red-600 px-3 py-1.5 text-xs font-semibold text-white">Confirmar</button>
                                                            <button wire:click="$set('showCancelFor.{{ $item->id }}', false)"
                                                                class="rounded-full border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600">Volver</button>
                                                        </div>
                                                    </div>
                                                @else
                                                    <button wire:click="toggleCancelForm({{ $item->id }})"
                                                        class="inline-flex items-center gap-1 rounded-full border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600">
                                                        <flux:icon name="x-circle" class="size-3.5" /> Cancelar producto
                                                    </button>
                                                @endif
                                            @else
                                                <button wire:click="restoreItem({{ $item->id }})"
                                                    class="inline-flex items-center gap-1 rounded-full border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600">
                                                    <flux:icon name="arrow-uturn-left" class="size-3.5" /> Reactivar
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                        <div class="bg-gray-50 px-4 py-3 text-sm">
                            <div class="flex justify-between py-1"><span class="text-gray-500">Subtotal</span><span class="font-semibold text-gray-900">S/ {{ number_format((float) $order->subtotal, 2) }}</span></div>
                            <div class="flex justify-between py-1"><span class="text-gray-500">Envío pagado ahora</span><span class="font-semibold text-gray-900">S/ {{ number_format((float) $order->shipping_total, 2) }}</span></div>
                            @if ((float) $order->cod_shipping_amount > 0)
                                <div class="flex justify-between py-1 text-emerald-700"><span>Envío a cobrar en Shalom</span><span class="font-semibold">S/ {{ number_format((float) $order->cod_shipping_amount, 2) }}</span></div>
                            @endif
                            @if ((float) $order->discount_total > 0)
                                <div class="flex justify-between py-1 text-emerald-700"><span>Descuento</span><span class="font-semibold">- S/ {{ number_format((float) $order->discount_total, 2) }}</span></div>
                            @endif
                            <div class="mt-1 flex justify-between border-t border-gray-200 pt-2"><span class="font-bold text-gray-900">Total</span><span class="font-extrabold text-gray-900">S/ {{ number_format((float) $order->total, 2) }}</span></div>
                        </div>
                    </div>
                </section>

                @if (! empty($order->address_snapshot['pickup_agency']) || $order->shalom_order_number)
                    <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                        <h2 class="font-bold text-gray-900">
                            <flux:icon name="truck" class="mr-1.5 inline size-4 text-gray-400" /> Seguimiento Shalom
                        </h2>
                        <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-[11px] font-semibold text-gray-700">N° de Orden</label>
                                <input type="text" inputmode="numeric" maxlength="10" wire:model.live.debounce.300ms="shalomNumber" placeholder="Ej. 105365561"
                                    class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                @error('shalomNumber') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="mb-1 block text-[11px] font-semibold text-gray-700">Código</label>
                                <input type="text" maxlength="4" wire:model.live.debounce.300ms="shalomCode" placeholder="Ej. MHKD"
                                    class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm uppercase tracking-[0.15em]">
                                @error('shalomCode') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="mt-2">
                            <label class="mb-1 block text-[11px] font-semibold text-gray-700">Estado Shalom</label>
                            <div class="flex flex-wrap gap-2">
                                <select wire:model="shalomStageOverride"
                                    class="min-w-0 flex-1 rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                    <option value="">Automático</option>
                                    <option value="origen">En origen</option>
                                    <option value="transito">En tránsito</option>
                                    <option value="destino">En destino</option>
                                    <option value="entregado">Entregado</option>
                                </select>
                                <button type="button" wire:click="saveShalomStage"
                                    class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold text-gray-700 transition hover:bg-gray-50">Fijar estado</button>
                            </div>
                            @error('shalomStageOverride') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                            <p class="mt-1 text-[10px] text-gray-500">Shalom ahora pide iniciar sesión; si no se actualiza solo, fija el estado real aquí.</p>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button type="button" wire:click="saveShalomTracking"
                                class="flex-1 rounded-lg bg-gray-900 px-3 py-2 text-xs font-bold text-white transition hover:bg-gray-800">Guardar</button>
                            @if ($order->shalom_order_number && $order->shalom_order_code)
                                <button type="button" wire:click="refreshShalomTracking"
                                    class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold text-gray-700 transition hover:bg-gray-50">Actualizar</button>
                                <a href="https://shalom.com.pe/rastrea/" target="_blank" rel="noopener"
                                    class="inline-flex items-center gap-1 rounded-lg bg-red-600 px-3 py-2 text-xs font-bold text-white transition hover:bg-red-700">
                                    Ver en Shalom
                                </a>
                            @endif
                        </div>

                        @if ($shalomTrackingError)
                            <p class="mt-2 text-[11px] text-gray-500">{{ $shalomTrackingError }}</p>
                        @endif

                        @if ($shalomTracking)
                            <div class="mt-3">
                                @include('partials.shalom-tracking', ['tracking' => $shalomTracking])
                            </div>
                        @elseif ($order->shalom_order_number && $order->shalom_order_code)
                            <p class="mt-2 text-[11px] text-gray-500">En Shalom usa N° <strong>{{ $order->shalom_order_number }}</strong> · Código <strong>{{ $order->shalom_order_code }}</strong>.</p>
                        @else
                            <p class="mt-2 text-[11px] text-gray-500">Agrega el N° y Código cuando Shalom te los asigne.</p>
                        @endif
                    </section>
                @endif

                @if ($order->isInternal())
                    <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="font-bold text-gray-900">
                                <flux:icon name="banknotes" class="mr-1.5 inline size-4 text-gray-400" /> Abonos
                            </h2>
                            <a href="{{ route('admin.orders.ticket', $order) }}" target="_blank"
                                class="rounded-lg bg-gray-900 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-emerald-700">Ver ticket</a>
                        </div>

                        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                            <div class="rounded-lg bg-gray-50 p-2">
                                <p class="text-[10px] font-bold uppercase text-gray-500">Total</p>
                                <p class="text-sm font-extrabold text-gray-900">S/ {{ number_format((float) $order->total, 2) }}</p>
                            </div>
                            <div class="rounded-lg bg-emerald-50 p-2">
                                <p class="text-[10px] font-bold uppercase text-emerald-700">Abonado</p>
                                <p class="text-sm font-extrabold text-emerald-700">S/ {{ number_format($order->amountPaid(), 2) }}</p>
                            </div>
                            <div class="rounded-lg {{ $order->balanceDue() > 0 ? 'bg-amber-50' : 'bg-emerald-50' }} p-2">
                                <p class="text-[10px] font-bold uppercase {{ $order->balanceDue() > 0 ? 'text-amber-700' : 'text-emerald-700' }}">Saldo</p>
                                <p class="text-sm font-extrabold {{ $order->balanceDue() > 0 ? 'text-amber-700' : 'text-emerald-700' }}">S/ {{ number_format($order->balanceDue(), 2) }}</p>
                            </div>
                        </div>

                        @php
    $paidPayments = $order->payments->where('status', \App\Enums\PaymentStatus::PAID);
@endphp
                        @if ($paidPayments->isNotEmpty())
                            <ul class="mt-3 space-y-1.5">
                                @foreach ($paidPayments->sortByDesc('id') as $payment)
                                    <li wire:key="manual-payment-{{ $payment->id }}" class="rounded-lg border border-gray-100 px-3 py-1.5 text-sm">
                                        @if ($editingPaymentId === $payment->id)
                                            <div class="space-y-2">
                                                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                    <div>
                                                        <label class="mb-1 block text-[11px] font-semibold text-gray-700">Monto (S/)</label>
                                                        <input type="number" step="0.01" min="0.01" wire:model="editPaymentAmount" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                                        @error('editPaymentAmount') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                                                    </div>
                                                    <div>
                                                        <label class="mb-1 block text-[11px] font-semibold text-gray-700">Medio</label>
                                                        <select wire:model="editPaymentMethod" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                                            <option value="yape">Yape</option>
                                                            <option value="plin">Plin</option>
                                                            <option value="transferencia">Transferencia</option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <input type="text" wire:model="editPaymentReference" placeholder="N° operación / referencia" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                                <div class="flex gap-2">
                                                    <button type="button" wire:click="updatePayment" class="flex-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-700">Guardar</button>
                                                    <button type="button" wire:click="cancelEditPayment" class="rounded-lg border border-gray-300 px-3 py-1.5 text-xs font-semibold text-gray-600">Cancelar</button>
                                                </div>
                                            </div>
                                        @else
                                            <div class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="text-gray-600">{{ $payment->paid_at?->format('d/m/Y') ?? $payment->created_at?->format('d/m/Y') }} · {{ ucfirst($payment->method) }}@if (! empty($payment->raw_response['reference'])) <span class="text-xs text-gray-400">({{ $payment->raw_response['reference'] }})</span>@endif</span>
                                                <div class="flex items-center gap-2">
                                                    <span class="font-bold text-gray-900">S/ {{ number_format((float) $payment->amount, 2) }}</span>
                                                    <button type="button" wire:click="editPayment({{ $payment->id }})" class="text-[11px] font-semibold text-gray-600 underline underline-offset-2 hover:text-gray-900">Editar</button>
                                                    <button type="button" wire:click="deletePayment({{ $payment->id }})" wire:confirm="¿Eliminar este abono?" class="text-[11px] font-semibold text-red-600 underline underline-offset-2 hover:text-red-700">Eliminar</button>
                                                </div>
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if ($order->balanceDue() > 0)
                            @if (! $showManualPaymentForm)
                                <button type="button" wire:click="$set('showManualPaymentForm', true)"
                                    class="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-gray-900 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-700">
                                    <flux:icon name="plus" class="size-4" /> Registrar abono
                                </button>
                            @else
                                <div class="mt-3 space-y-2 rounded-xl border border-gray-200 bg-gray-50 p-3">
                                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        <div>
                                            <label class="mb-1 block text-[11px] font-semibold text-gray-700">Monto (S/)</label>
                                            <input type="number" step="0.01" min="0.01" wire:model="manualAmount" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                            @error('manualAmount') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label class="mb-1 block text-[11px] font-semibold text-gray-700">Medio</label>
                                            <select wire:model="manualMethod" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                                <option value="yape">Yape</option>
                                                <option value="plin">Plin</option>
                                                <option value="transferencia">Transferencia</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-[11px] font-semibold text-gray-700">N° operación</label>
                                        <input type="text" wire:model="manualReference" class="w-full rounded-lg border border-gray-300 px-2.5 py-1.5 text-sm">
                                    </div>
                                    <div>
                                        <label class="mb-1 block text-[11px] font-semibold text-gray-700">Voucher (opcional)</label>
                                        <input type="file" wire:model="manualVoucher" accept="image/*" class="w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-gray-900 file:px-2 file:py-1 file:text-xs file:font-semibold file:text-white">
                                        @error('manualVoucher') <p class="text-[11px] text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                    <div class="flex gap-2">
                                        <button type="button" wire:click="addManualPayment" class="flex-1 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-bold text-white hover:bg-emerald-700">Guardar abono</button>
                                        <button type="button" wire:click="$set('showManualPaymentForm', false)" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-600">Cancelar</button>
                                    </div>
                                </div>
                            @endif
                        @endif
                    </section>
                @endif

            </div>

            <aside class="space-y-4 lg:sticky lg:top-6 lg:self-start">
                <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                    <h2 class="font-bold text-gray-900">
                        <flux:icon name="user" class="mr-1.5 inline size-4 text-gray-400" /> Cliente
                    </h2>
                    <div class="mt-3 space-y-1 text-sm">
                        <p class="font-semibold text-gray-900">{{ $order->customer_snapshot['name'] ?? $order->user?->name }}</p>
                        @php
                            $orderDni = data_get($order->customer_snapshot, 'dni')
                                ?? data_get($order->customer_snapshot, 'identification_number')
                                ?? data_get($order->address_snapshot, 'pickup_dni');
                            $orderEmail = data_get($order->customer_snapshot, 'email') ?? $order->user?->email;
                            $orderPhone = data_get($order->customer_snapshot, 'phone') ?? ($order->address_snapshot['phone'] ?? null);
                        @endphp
                        @if ($orderDni)
                            <p class="text-gray-500">DNI: <span class="font-semibold text-gray-900">{{ $orderDni }}</span></p>
                        @endif
                        @if ($orderPhone)
                            <p class="text-gray-500">Tel.: <span class="font-semibold text-gray-900">{{ $orderPhone }}</span></p>
                        @endif
                        @if ($orderEmail)
                            <p class="text-gray-500">Email: {{ $orderEmail }}</p>
                        @endif
                        @if ($order->user?->email)
                            <p class="text-gray-500">Cuenta: {{ $order->user->email }}</p>
                        @endif
                    </div>
                </section>

                <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                    <h2 class="font-bold text-gray-900">
                        <flux:icon name="map-pin" class="mr-1.5 inline size-4 text-gray-400" /> Recojo
                    </h2>
                    @php $pickup = $order->address_snapshot['pickup_agency'] ?? null; @endphp
                    @if (! empty($pickup))
                        <div class="mt-3 rounded-xl border border-emerald-200 bg-emerald-50/70 p-4">
                            <p class="text-xs font-bold uppercase tracking-wide text-emerald-700">Agencia Shalom · Regular</p>
                            <p class="mt-1 font-semibold text-emerald-950">{{ $pickup['address'] ?? '' }}</p>
                            <p class="text-sm text-emerald-800">{{ $pickup['district'] ?? '' }} · {{ $pickup['province'] ?? '' }}</p>
                            @if ($order->pickup_code)
                                <p class="mt-3 rounded-lg border border-emerald-200 bg-white px-3 py-2 text-center text-lg font-black tracking-[0.3em] text-emerald-950">
                                    {{ $order->pickup_code }}
                                </p>
                                <p class="mt-1 text-center text-[10px] font-semibold uppercase tracking-wide text-emerald-700">Código de recojo</p>
                            @endif
                        </div>
                    @endif
                    @if ($order->delivery_days)
                        <p class="mt-3 text-xs text-gray-500">
                            Tiempo de entrega: <strong class="text-gray-900">{{ $order->delivery_days }} {{ $order->delivery_days === 1 ? 'día hábil' : 'días hábiles' }}</strong>
                        </p>
                    @endif
                    <div class="mt-3 space-y-1 text-sm">
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Dirección de contacto</p>
                        <p class="font-semibold text-gray-900">{{ $order->address_snapshot['full_name'] ?? '' }}</p>
                        <p class="text-gray-500">{{ $order->address_snapshot['address'] ?? '' }}</p>
                        <p class="text-gray-500">{{ $order->address_snapshot['zone_name'] ?? $order->address_snapshot['location_label'] ?? '' }}</p>
                        <p class="text-gray-500">{{ $order->address_snapshot['phone'] ?? '' }}</p>
                    </div>
                </section>



                @if (! $order->isInternal())
                <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                    <h2 class="font-bold text-gray-900">
                        <flux:icon name="credit-card" class="mr-1.5 inline size-4 text-gray-400" /> Pago
                    </h2>
                    <div class="mt-3 space-y-1 text-sm">
                        @if ($order->payment)
                            <p class="text-gray-500">N.º operación: <span class="font-semibold text-gray-900">{{ $order->payment->gateway_transaction_id }}</span></p>
                            <p class="text-gray-500">Método: <span class="font-semibold text-gray-900">{{ $order->payment->method }}</span></p>
                            <p class="text-gray-500">Monto: <span class="font-semibold text-gray-900">S/ {{ number_format((float) $order->payment->amount, 2) }}</span></p>
                            <p class="text-gray-500">Fecha: {{ optional($order->payment->paid_at)->format('d/m/Y H:i') }}</p>
                        @else
                            <p class="text-gray-500">Sin pago registrado.</p>
                        @endif
                    </div>
                </section>

                @endif

                <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="font-bold text-gray-900">
                            <flux:icon name="arrow-uturn-left" class="mr-1.5 inline size-4 text-gray-400" /> Devoluciones
                        </h2>
                        <a href="{{ route('admin.refunds.index') }}"
                            class="text-xs font-semibold text-gray-500 underline underline-offset-2 transition hover:text-gray-900">
                            Validar en el panel
                        </a>
                    </div>

                    @if ($order->refunds->isNotEmpty())
                        <ul class="mt-3 space-y-2">
                            @foreach ($order->refunds->sortByDesc('id') as $refund)
                                <li wire:key="order-refund-{{ $refund->id }}" class="rounded-xl border border-gray-100 bg-gray-50 px-3 py-2">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="text-sm font-semibold text-gray-900">S/ {{ number_format((float) $refund->amount, 2) }}</span>
                                        <x-brevare.badge :color="$refund->status->badgeColor()">{{ $refund->statusLabel() }}</x-brevare.badge>
                                    </div>
                                    <p class="mt-1 text-xs text-gray-500">
                                        {{ $refund->reasonLabel() }}
                                        · {{ optional($refund->requested_at ?? $refund->created_at)->format('d/m/Y H:i') }}
                                        @if ($refund->requestedBy)
                                            · {{ $refund->requestedBy->name }}
                                        @endif
                                    </p>
                                    @if ($refund->resolution_notes && ! $refund->isPending())
                                        <p class="mt-1 text-xs text-gray-600">{{ $refund->resolution_notes }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($refundable > 0)
                        @if (! $showRefundForm)
                            <button type="button" wire:click="revealRefundForm"
                                class="mt-4 inline-flex min-h-10 w-full items-center justify-center gap-1.5 rounded-full border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50">
                                <flux:icon name="arrow-uturn-left" class="size-4" /> Solicitar devolución
                            </button>
                            <p class="mt-2 text-xs text-gray-500">
                                Disponible para devolver: S/ {{ number_format($refundable, 2) }}.
                                La solicitud queda pendiente hasta que se valide en Devoluciones.
                            </p>
                        @else
                            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50/60 p-4">
                                <p class="text-sm font-semibold text-amber-900">Solicitar devolución</p>
                                <p class="mt-1 text-xs text-amber-900/80">
                                    Se enviará a {{ $order->payment?->gateway ?? 'la pasarela' }} solo cuando un administrador la apruebe.
                                </p>

                                <label for="refund-reason" class="mt-3 block text-xs font-semibold text-gray-700">Motivo</label>
                                <select id="refund-reason" wire:model="refundReason"
                                    class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/10">
                                    @foreach (\App\Enums\RefundReason::options() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('refundReason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                                <label for="refund-amount" class="mt-3 block text-xs font-semibold text-gray-700">Monto a devolver (S/)</label>
                                <input id="refund-amount" type="number" step="0.01" min="0.01" max="{{ number_format($refundable, 2, '.', '') }}"
                                    wire:model="refundAmount"
                                    class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/10">
                                <p class="mt-1 text-xs text-gray-500">
                                    Déjalo en {{ number_format($refundable, 2) }} para devolver el saldo completo del pago.
                                </p>
                                @error('refundAmount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                                <label for="refund-notes" class="mt-3 block text-xs font-semibold text-gray-700">Detalle (opcional)</label>
                                <textarea id="refund-notes" rows="2" wire:model="refundNotes"
                                    placeholder="Ej.: el cliente reportó un producto dañado."
                                    class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/10"></textarea>
                                @error('refundNotes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <button type="button" wire:click="requestRefund"
                                        wire:loading.attr="disabled" wire:target="requestRefund"
                                        class="rounded-full bg-gray-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-gray-800 disabled:cursor-wait disabled:opacity-60">
                                        <span wire:loading.remove wire:target="requestRefund">Registrar solicitud</span>
                                        <span wire:loading wire:target="requestRefund">Registrando…</span>
                                    </button>
                                    <button type="button" wire:click="$set('showRefundForm', false)"
                                        class="rounded-full border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-600 transition hover:bg-gray-50">
                                        Cancelar
                                    </button>
                                </div>
                            </div>
                        @endif
                    @elseif ($order->refunds->isEmpty())
                        <p class="mt-3 text-sm text-gray-500">
                            Sin saldo reembolsable: el pedido no tiene un pago confirmado o ya fue devuelto por completo.
                        </p>
                    @endif
                </section>

                <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
                    <h2 class="font-bold text-gray-900">
                        <flux:icon name="chart-bar" class="mr-1.5 inline size-4 text-gray-400" /> Margen
                    </h2>
                    <dl class="mt-3 space-y-1.5 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Venta</dt>
                            <dd class="font-medium text-gray-900">S/ {{ number_format((float) $order->total, 2) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Costo (proveedores)</dt>
                            <dd class="font-medium text-gray-900">S/ {{ number_format((float) $order->cost_total, 2) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="font-semibold text-gray-900">Margen</dt>
                            <dd class="font-semibold text-emerald-700">S/ {{ number_format($order->margin(), 2) }}</dd>
                        </div>
                    </dl>
                    <p class="mt-4 border-t border-gray-100 pt-3 text-xs text-gray-500">Creado: {{ $order->created_at->format('d/m/Y H:i') }}</p>
                </section>
            </aside>
        </div>
    </div>
</div>

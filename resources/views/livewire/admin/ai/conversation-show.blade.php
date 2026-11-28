@php($contact = $conversation->contact)
<div class="space-y-6">
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <a href="{{ route('admin.ai.conversations') }}" class="text-xs font-semibold text-gray-500 transition hover:text-gray-900">← Volver a conversaciones</a>
            <h1 class="mt-1 flex items-center gap-2 text-2xl font-extrabold tracking-tight text-gray-900">
                {{ $contact?->name ?: 'Sin nombre' }}
                @if ($contact?->is_personal)
                    <span class="rounded-full bg-stone-200 px-2 py-0.5 text-[9px] font-bold uppercase text-stone-700">Personal</span>
                @endif
            </h1>
            <p class="mt-1 text-sm text-gray-500">{{ $contact?->wa_id }} · {{ $conversation->mode->label() }} · Estado: <strong>{{ $conversation->status }}</strong></p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($conversation->status !== 'handoff')
                <button type="button" wire:click="takeControl" class="rounded-full bg-amber-500 px-4 py-2 text-sm font-bold text-white transition hover:bg-amber-600">Tomar control</button>
            @else
                <button type="button" wire:click="reactivateBot" class="rounded-full bg-emerald-600 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-700">Reactivar bot</button>
            @endif
            <button type="button" wire:click="togglePersonal" class="rounded-full border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50">
                {{ $contact?->is_personal ? 'Quitar de personales' : 'Marcar personal' }}
            </button>
        </div>
    </header>

    <div class="grid gap-4 xl:grid-cols-3">
        <section class="rounded-2xl border border-gray-200 bg-white shadow-sm xl:col-span-2">
            <header class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
                <h2 class="font-bold text-gray-900">Conversación</h2>
                <span class="text-xs text-gray-500">{{ $messages->count() }} mensajes recientes</span>
            </header>
            <div class="space-y-3 overflow-y-auto p-5" style="max-height: 70vh">
                @forelse ($messages as $message)
                    @php($outbound = $message->direction->value === 'outbound')
                    <div class="flex {{ $outbound ? 'justify-end' : 'justify-start' }}">
                        <div class="max-w-[85%] rounded-2xl px-4 py-2.5 text-sm {{ $outbound ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-900' }}">
                            @if ($message->body)
                                <p class="whitespace-pre-line">{{ $message->body }}</p>
                            @else
                                <p class="italic {{ $outbound ? 'text-white/70' : 'text-gray-500' }}">[{{ $message->type }}]</p>
                            @endif

                            @if (is_array($message->media) && ! empty($message->media['path']))
                                <a href="{{ route('admin.ai.media', $message) }}" target="_blank"
                                    class="mt-2 inline-flex items-center gap-1 rounded-full bg-white/20 px-2.5 py-1 text-[11px] font-bold {{ $outbound ? 'text-white' : 'text-gray-700' }}">
                                    <flux:icon name="photo" class="size-3.5" /> Ver captura
                                </a>
                            @endif

                            <div class="mt-1 flex items-center justify-end gap-1 text-[10px] {{ $outbound ? 'text-white/60' : 'text-gray-400' }}">
                                {{ $message->created_at?->format('d/m H:i') }}
                                @if ($outbound)
                                    <span>· {{ $message->status->value }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="py-10 text-center text-sm text-gray-500">Sin mensajes.</p>
                @endforelse
            </div>
        </section>

        <aside class="space-y-4">
            <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-bold text-gray-900">Contacto</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-gray-500">Nombre</dt><dd class="text-right font-semibold text-gray-900">{{ $contact?->name ?: '—' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500">Número</dt><dd class="text-right font-semibold text-gray-900">{{ $contact?->wa_id }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500">Rol</dt><dd class="text-right font-semibold text-gray-900">{{ $contact?->role->value }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-gray-500">Ventana 24 h</dt><dd class="text-right font-semibold {{ $conversation->isWithinServiceWindow() ? 'text-emerald-700' : 'text-red-600' }}">{{ $conversation->isWithinServiceWindow() ? 'Activa' : 'Vencida' }}</dd></div>
                </dl>
                @if ($contact?->is_personal)
                    <p class="mt-3 rounded-xl bg-stone-100 px-3 py-2 text-xs text-stone-700">El agente no procesa los mensajes de este contacto.</p>
                @endif
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-bold text-gray-900">Borrador de pedido</h2>
                @if (! empty($draft['product_name']))
                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Producto</dt><dd class="text-right font-semibold text-gray-900">{{ $draft['product_name'] }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Cantidad</dt><dd class="text-right font-semibold text-gray-900">{{ $draft['quantity'] ?? 1 }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Total</dt><dd class="text-right font-semibold text-gray-900">{{ $draft['total_formatted'] ?? '—' }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">DNI</dt><dd class="text-right font-semibold text-gray-900">{{ $draft['dni'] ?? '—' }}</dd></div>
                    </dl>
                    @if (! empty($draft['missing']))
                        <p class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800">Falta: {{ implode(', ', $draft['missing']) }}</p>
                    @endif
                @else
                    <p class="mt-3 text-sm text-gray-500">Sin borrador todavía.</p>
                @endif
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="font-bold text-gray-900">Pedido</h2>
                @if ($order)
                    <dl class="mt-3 space-y-2 text-sm">
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Número</dt><dd class="text-right font-semibold text-gray-900">{{ $order->order_number }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Estado</dt><dd class="text-right font-semibold text-gray-900">{{ $order->status->label() }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Pago</dt><dd class="text-right font-semibold {{ $order->payment_status->value === 'paid' ? 'text-emerald-700' : 'text-amber-700' }}">{{ $order->payment_status->label() }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">Total</dt><dd class="text-right font-semibold text-gray-900">S/ {{ number_format((float) $order->total, 2) }}</dd></div>
                    </dl>

                    <div class="mt-4 flex flex-wrap gap-2">
                        @if ($order->payment_status->value !== 'paid')
                            <button type="button" wire:click="approvePayment" class="rounded-full bg-emerald-600 px-3.5 py-1.5 text-xs font-bold text-white transition hover:bg-emerald-700">Aprobar pago</button>
                        @endif
                        <a href="{{ route('admin.orders.show', $order) }}" class="rounded-full border border-gray-300 px-3.5 py-1.5 text-xs font-semibold text-gray-700 transition hover:bg-gray-50">Ver pedido</a>
                        <a href="{{ route('admin.orders.ticket', $order) }}" class="rounded-full border border-gray-300 px-3.5 py-1.5 text-xs font-semibold text-gray-700 transition hover:bg-gray-50">Ticket</a>
                    </div>
                @else
                    <p class="mt-3 text-sm text-gray-500">Aún no hay pedido.</p>
                @endif
            </section>
        </aside>
    </div>
</div>

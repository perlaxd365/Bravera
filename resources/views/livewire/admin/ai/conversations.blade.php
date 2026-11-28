<div class="space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.2em] text-gray-400">AI Manager · WhatsApp</p>
            <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-gray-900 sm:text-3xl">Conversaciones</h1>
            <p class="mt-1 text-sm text-gray-500">Atiende, toma el control o reactiva el bot por conversación.</p>
        </div>
        <a href="{{ route('admin.ai.dashboard') }}"
            class="inline-flex items-center gap-1.5 rounded-full border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50">
            <flux:icon name="chart-bar" class="size-4" /> Ver métricas
        </a>
    </header>

    <div class="flex flex-wrap items-center gap-3">
        <select wire:model.live="status" class="rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700">
            <option value="all">Todos los estados</option>
            <option value="open">Abiertas</option>
            <option value="handoff">En atención humana</option>
            <option value="closed">Cerradas</option>
        </select>
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Buscar por nombre o número"
            class="w-full max-w-xs rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 placeholder:text-gray-400" />
    </div>

    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
        <div class="responsive-table-scroll" role="region" aria-label="Conversaciones" tabindex="0">
            <table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50 text-left text-[11px] font-semibold uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-5 py-3">Contacto</th>
                        <th class="px-5 py-3">Modo</th>
                        <th class="px-5 py-3">Estado</th>
                        <th class="px-5 py-3">Último mensaje</th>
                        <th class="px-5 py-3 text-right">Hora</th>
                        <th class="px-5 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($conversations as $conversation)
                        @php($last = $conversation->messages()->latest('id')->first())
                        @php($contact = $conversation->contact)
                        @php($statusColor = $conversation->status === 'handoff' ? 'bg-amber-100 text-amber-800' : ($conversation->status === 'closed' ? 'bg-gray-100 text-gray-600' : 'bg-emerald-100 text-emerald-800'))
                        <tr class="transition hover:bg-gray-50">
                            <td class="px-5 py-3.5">
                                <div class="flex items-center gap-2">
                                    <div class="min-w-0">
                                        <p class="truncate font-semibold text-gray-900">{{ $contact?->name ?: 'Sin nombre' }}</p>
                                        <p class="text-xs text-gray-500">{{ $contact?->wa_id }}</p>
                                    </div>
                                    @if ($contact?->is_personal)
                                        <span class="rounded-full bg-stone-200 px-2 py-0.5 text-[9px] font-bold uppercase text-stone-700">Personal</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-5 py-3.5 text-gray-600">{{ $conversation->mode->label() }}</td>
                            <td class="px-5 py-3.5">
                                <span class="rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase {{ $statusColor }}">{{ $conversation->status }}</span>
                            </td>
                            <td class="max-w-xs px-5 py-3.5">
                                <p class="truncate text-gray-600">
                                    @if ($last?->body)
                                        {{ \Illuminate\Support\Str::limit($last->body, 70) }}
                                    @elseif ($last)
                                        [{{ $last->type }}]
                                    @else
                                        —
                                    @endif
                                </p>
                            </td>
                            <td class="px-5 py-3.5 text-right text-xs text-gray-500">{{ $conversation->last_message_at?->format('d/m H:i') }}</td>
                            <td class="px-5 py-3.5 text-right">
                                <a href="{{ route('admin.ai.conversation', $conversation) }}"
                                    class="inline-flex items-center gap-1 rounded-full bg-gray-900 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-emerald-700">
                                    Abrir
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-10 text-center text-sm text-gray-500">No hay conversaciones con esos filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div>{{ $conversations->links() }}</div>
</div>

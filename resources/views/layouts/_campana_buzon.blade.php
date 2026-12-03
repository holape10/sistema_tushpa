{{-- Campanita del Buzón SUNAT: lo que SUNAT dejó y nadie ha visto --}}
@if (!empty($notifBuzon))
    <div class="relative" x-data="{ abierto: false }" @click.outside="abierto = false" @keydown.escape.window="abierto = false">
        <button type="button" @click="abierto = !abierto" class="relative p-2 rounded-full hover:bg-gray-100 text-gray-600" title="Buzón SUNAT">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
            </svg>
            @if ($notifBuzon['total'] > 0)
                <span class="absolute -top-1 left-1/2 min-w-5 h-5 px-1.5 rounded-full text-[11px] font-bold text-white whitespace-nowrap flex items-center justify-center {{ $notifBuzon['urgentes'] ? 'bg-red-600 animate-pulse' : 'bg-sky-600' }}">
                    {{ number_format($notifBuzon['total']) }}
                </span>
            @endif
        </button>

        <div x-show="abierto" x-cloak x-transition
             class="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-xl border border-gray-100 z-50 overflow-hidden flex flex-col max-h-[calc(100vh-6rem)]">
            <div class="px-4 py-3 border-b border-gray-100 shrink-0 flex items-center gap-2">
                <p class="flex-1 font-semibold text-gray-800 text-sm">Buzón SUNAT</p>
                <a href="{{ route('sunat.buzon', ['ver' => 'nuevas']) }}" class="text-xs font-bold text-indigo-700 hover:underline">Ver todo</a>
            </div>
            @if ($notifBuzon['urgentes'])
                <p class="px-4 py-2 text-xs font-semibold text-red-700 bg-red-50 shrink-0">🔴 {{ $notifBuzon['urgentes'] }} urgente(s)</p>
            @endif
            <div class="overflow-y-auto overscroll-contain">
                @forelse ($notifBuzon['items'] as $n)
                    <a href="{{ route('sunat.buzon', ['ver' => 'nuevas']) }}" class="flex gap-2 px-4 py-2.5 hover:bg-gray-50 border-b border-gray-50 text-sm">
                        <span>{{ $n->urgente ? '🔴' : ($n->buzon === 'SUNAFIL' ? '⚖️' : ($n->buzon === 'MENSAJES' ? '📨' : '📩')) }}</span>
                        <span class="min-w-0">
                            <span class="block font-semibold text-gray-800 leading-snug line-clamp-2">{{ $n->asunto }}</span>
                            <span class="block text-xs text-gray-400">{{ \Carbon\Carbon::parse($n->fecha)->format('d/m/Y') }}@if ($notifBuzon['varias']) · {{ $n->NomEmpresa }}@endif</span>
                        </span>
                    </a>
                @empty
                    <p class="px-4 py-6 text-center text-sm text-gray-400">✔ Nada nuevo en el buzón.</p>
                @endforelse
                @if ($notifBuzon['total'] > count($notifBuzon['items']))
                    <p class="text-center text-xs text-gray-400 py-2">y {{ $notifBuzon['total'] - count($notifBuzon['items']) }} más…</p>
                @endif
            </div>
        </div>
    </div>
@endif

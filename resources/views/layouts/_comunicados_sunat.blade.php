{{-- Comunicados públicos de SUNAT: aparte del Buzón SOL (son avisos de su web, iguales para todos) --}}
@php $comunicadosSunat = auth()->check() && (auth()->user()->esAdminOCaja() || auth()->user()->esContador()) ? \App\Support\Sunat\Comunicados::recientes(8) : collect(); @endphp
@if ($comunicadosSunat->isNotEmpty())
    @php $ultimoComunicado = (int) $comunicadosSunat->max('id'); @endphp
    <div class="relative" x-data="{ abierto: false, visto: 0, previo: 0 }"
         x-init="(() => { try { visto = previo = +localStorage.getItem('comunicados_sunat_visto') || 0 } catch (e) {} })()"
         @click.outside="abierto = false" @keydown.escape.window="abierto = false">
        <button type="button" title="Comunicados de SUNAT" class="relative p-2 rounded-full hover:bg-gray-100 text-gray-600"
                @click="abierto = !abierto; if (abierto) { visto = {{ $ultimoComunicado }}; try { localStorage.setItem('comunicados_sunat_visto', visto) } catch (e) {} }">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z" />
            </svg>
            <span x-show="visto < {{ $ultimoComunicado }}" x-cloak class="absolute top-1 right-1 w-2.5 h-2.5 rounded-full bg-orange-500"></span>
        </button>
        <div x-show="abierto" x-cloak x-transition
             class="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] bg-white rounded-xl shadow-xl border border-gray-100 z-50 overflow-hidden flex flex-col max-h-[calc(100vh-6rem)]">
            <div class="px-4 py-3 border-b border-gray-100 shrink-0">
                <div class="flex items-center gap-2"><p class="flex-1 font-semibold text-gray-800 text-sm">📢 Comunicados de SUNAT</p>
                    <a href="{{ route('sunat.comunicados') }}" class="text-xs font-bold text-indigo-700 hover:underline">Ver todos</a></div>
                <p class="text-[11px] text-gray-400">Avisos públicos de su web. No son de tu buzón.</p>
            </div>
            <div class="overflow-y-auto overscroll-contain">
                {{-- Solo los nuevos (los que no había visto al abrir la pantalla); los demás quedan en «Ver todos» --}}
                <p x-show="previo >= {{ $ultimoComunicado }}" class="px-4 py-5 text-center text-sm text-gray-400">No hay comunicados nuevos.</p>
                @foreach ($comunicadosSunat as $c)
                    <a href="{{ $c->url }}" target="_blank" rel="noopener" x-show="previo < {{ (int) $c->id }}" class="flex gap-2 px-4 py-2.5 hover:bg-gray-50 border-b border-gray-50 text-sm">
                        <span>{{ $c->mantenimiento ? '🛠' : '📢' }}</span>
                        <span class="min-w-0">
                            <span class="block text-gray-800 leading-snug line-clamp-2">{{ $c->titulo }}</span>
                            <span class="block text-xs text-gray-400">{{ \Carbon\Carbon::parse($c->fecha)->format('d/m/Y') }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </div>
    </div>
@endif

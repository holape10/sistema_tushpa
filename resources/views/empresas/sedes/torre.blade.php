@extends('layouts.app')
@section('title', 'Torre de control')
@section('content')
    @include('empresas.sedes._nav')
    @php $maxHora = max(1, (float) collect($porHora)->max()); @endphp

    <div class="max-w-7xl space-y-5" x-data="torre(@js($sedes))" x-init="iniciar()">
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-sm text-gray-500">Se actualiza solo cada minuto · <span class="font-semibold" x-text="'Actualizado ' + hora"></span></p>
            <p class="text-sm font-bold text-gray-800 ml-auto">Hoy en todas: <span x-text="soles(sedes.reduce((a, s) => a + s.hoy, 0))"></span></p>
        </div>

        <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-4">
            <template x-for="s in sedes" :key="s.id">
                <div class="bg-white rounded-2xl shadow-sm p-4 border-l-8" :class="{ 'border-red-500': s.color === 'rojo', 'border-amber-400': s.color === 'ambar', 'border-emerald-500': s.color === 'verde' }">
                    <div class="flex items-start justify-between gap-2">
                        <h2 class="font-bold text-gray-800" x-text="s.nombre"></h2>
                        <span class="text-xs font-bold px-2 py-0.5 rounded-full" :class="{ 'bg-red-100 text-red-700': s.color === 'rojo', 'bg-amber-100 text-amber-700': s.color === 'ambar', 'bg-emerald-100 text-emerald-700': s.color === 'verde' }"
                              x-text="{ rojo: 'Atención', ambar: 'Ojo', verde: 'Bien' }[s.color]"></span>
                    </div>
                    <p class="text-3xl font-black mt-2" x-text="soles(s.hoy)"></p>
                    <p class="text-xs" :class="s.variacion === null ? 'text-gray-400' : (s.variacion >= 0 ? 'text-emerald-600' : 'text-red-600')"
                       x-text="s.variacion === null ? 'Sin datos de la semana pasada' : (s.variacion >= 0 ? '▲ ' : '▼ ') + Math.abs(s.variacion) + ' % vs. semana pasada'"></p>

                    <template x-if="s.meta">
                        <div class="mt-2">
                            <div class="h-2 bg-gray-100 rounded-full overflow-hidden"><div class="h-2 bg-indigo-500" :style="'width:' + Math.min(100, s.avance) + '%'"></div></div>
                            <p class="text-xs text-gray-500 mt-1" x-text="'Meta de hoy ' + soles(s.meta) + ' · ' + s.avance + ' %'"></p>
                        </div>
                    </template>

                    <div class="grid grid-cols-4 gap-2 mt-3 text-center">
                        <div><p class="text-lg font-bold" x-text="s.tickets"></p><p class="text-[11px] text-gray-500">Tickets</p></div>
                        <div><p class="text-lg font-bold" x-text="s.cajas"></p><p class="text-[11px] text-gray-500">Cajas abiertas</p></div>
                        <div><p class="text-lg font-bold" x-text="s.mesas_total ? s.mesas_ocupadas + '/' + s.mesas_total : '—'"></p><p class="text-[11px] text-gray-500">Mesas</p></div>
                        <div><p class="text-lg font-bold" :class="s.atrasados ? 'text-red-600' : ''" x-text="s.atrasados"></p><p class="text-[11px] text-gray-500">Atrasados</p></div>
                    </div>
                    <p class="text-xs text-gray-400 mt-2" x-text="s.ultima_venta ? 'Última venta ' + s.ultima_venta : 'Sin ventas hoy'"></p>
                    <ul class="mt-2 space-y-1">
                        <template x-for="m in s.motivos"><li class="text-xs font-semibold" :class="s.color === 'rojo' ? 'text-red-700' : 'text-amber-700'" x-text="'• ' + m"></li></template>
                    </ul>
                </div>
            </template>
        </div>

        @if ($porHora)
            <div class="bg-white rounded-2xl shadow-sm p-5">
                <h2 class="font-bold text-gray-800 mb-3">Hoy por hora (todas las sedes)</h2>
                <div class="flex items-end gap-1 h-32">
                    @foreach ($porHora as $h => $total)
                        <div class="flex-1 flex flex-col items-center justify-end h-full" title="S/ {{ number_format($total, 2) }}">
                            <div class="w-full bg-indigo-400 rounded-t" style="height: {{ max(2, $total / $maxHora * 100) }}%"></div>
                            <span class="text-[10px] text-gray-500">{{ \App\Support\PanelDueno::hora((int) $h) }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <script>
        function torre(inicial) {
            return {
                sedes: inicial, hora: @js(now()->format('H:i')),
                soles(n) { return 'S/ ' + Number(n || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                iniciar() {
                    setInterval(async () => {
                        try {
                            const r = await fetch(@js(route('sedes.torre.datos')), { headers: { Accept: 'application/json' } });
                            if (r.ok) { const d = await r.json(); this.sedes = d.sedes; this.hora = d.hora; }
                        } catch (e) {}
                    }, 60000);
                },
            };
        }
    </script>
@endsection

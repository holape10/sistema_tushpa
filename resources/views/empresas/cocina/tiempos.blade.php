@extends('layouts.app')
@section('title', 'Tiempos de cocina')
@section('content')
    @php
        $min = fn ($m) => $m === null ? '—' : rtrim(rtrim(number_format((float) $m, 1), '0'), '.').' min';
        $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
        $color = fn ($m) => $m > $rojo ? 'text-red-600' : ($m > $rojo * 0.6 ? 'text-amber-600' : 'text-emerald-600');
        $hoy = now()->toDateString();
        $rangos = ['Hoy' => [$hoy, $hoy], 'Últimos 7 días' => [now()->subDays(6)->toDateString(), $hoy], 'Este mes' => [now()->startOfMonth()->toDateString(), $hoy]];
        $url = fn (array $extra) => route('cocina.tiempos', array_filter(array_merge(['desde' => $desde, 'hasta' => $hasta, 'estacion' => $estacion], $extra)));
        $maxHora = max(1, (float) $horas->max('promedio'));
    @endphp
    <style>@media print { aside, header, nav, .no-print { display: none !important; } main { padding: 0 !important; } }</style>

    <div class="max-w-6xl space-y-5">
        <section class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-orange-700 via-red-700 to-rose-800 text-white shadow-lg">
            <div class="absolute -right-16 -top-16 w-64 h-64 rounded-full bg-white/10"></div>
            <div class="relative p-6 sm:p-8">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="flex-1 min-w-[240px]">
                        <p class="text-orange-100 text-sm font-semibold tracking-wide uppercase">⏱️ Tiempos de cocina</p>
                        <h1 class="text-2xl sm:text-3xl font-black mt-1">Qué platos demoran y cuándo se atrasa la cocina</h1>
                        <p class="text-orange-50 text-sm mt-1">{{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }} · tarde = más de {{ $rojo }} min</p>
                    </div>
                    <button type="button" onclick="window.print()" class="no-print px-3 py-2 rounded-xl bg-white/15 hover:bg-white/25 text-sm font-semibold">🖨 Imprimir</button>
                </div>
                <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 mt-6">
                    @foreach ([['Tiempo promedio', $min($promedio)], ['Platos despachados', $cant($despachados)], ['Salieron tarde', $porcentaje_tarde === null ? '—' : $porcentaje_tarde.' %']] as [$titulo, $valor])
                        <div class="rounded-2xl bg-white/10 backdrop-blur px-4 py-3 ring-1 ring-white/15">
                            <p class="text-xs text-orange-50">{{ $titulo }}</p>
                            <p class="text-2xl font-black">{{ $valor }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <form method="GET" class="no-print bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-xs font-semibold text-gray-500">Desde<input type="date" name="desde" value="{{ $desde }}" class="block mt-1 rounded-lg border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-500">Hasta<input type="date" name="hasta" value="{{ $hasta }}" class="block mt-1 rounded-lg border-gray-300 text-sm"></label>
            @if ($estaciones->count() > 1)
                <label class="text-xs font-semibold text-gray-500">Estación
                    <select name="estacion" class="block mt-1 rounded-lg border-gray-300 text-sm">
                        <option value="">Todas</option>
                        @foreach ($estaciones as $e)
                            <option value="{{ $e->Id }}" @selected($estacion === (int) $e->Id)>{{ $e->descripcion }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-bold">Ver</button>
            <div class="flex flex-wrap gap-1.5">
                @foreach ($rangos as $nombre => [$d, $h])
                    <a href="{{ $url(['desde' => $d, 'hasta' => $h]) }}" class="px-3 py-1.5 rounded-full text-xs font-semibold {{ $desde === $d && $hasta === $h ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">{{ $nombre }}</a>
                @endforeach
            </div>
        </form>

        @if ($despachados <= 0)
            <div class="bg-white rounded-2xl shadow-sm px-4 py-10 text-center text-gray-500">
                Aún no hay platos despachados en la pantalla de cocina en esas fechas.
            </div>
        @else
            <div class="grid lg:grid-cols-2 gap-5">
                {{-- Por hora: dónde se atrasa la cocina --}}
                <div class="bg-white rounded-2xl shadow-sm p-5">
                    <h2 class="font-bold text-gray-800 mb-3">Por hora</h2>
                    <div class="space-y-1.5">
                        @foreach ($horas as $h)
                            <div class="flex items-center gap-2 text-sm">
                                <span class="w-14 text-gray-500">{{ str_pad($h->grupo, 2, '0', STR_PAD_LEFT) }}:00</span>
                                <div class="flex-1 h-5 rounded bg-gray-100 overflow-hidden">
                                    <div class="h-full rounded {{ $h->promedio > $rojo ? 'bg-red-500' : ($h->promedio > $rojo * 0.6 ? 'bg-amber-400' : 'bg-emerald-500') }}" style="width: {{ round($h->promedio / $maxHora * 100) }}%"></div>
                                </div>
                                <span class="w-16 text-right font-semibold {{ $color($h->promedio) }}">{{ $min($h->promedio) }}</span>
                                <span class="w-16 text-right text-xs text-gray-400">{{ $cant($h->cantidad) }} platos</span>
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- Por día de la semana --}}
                <div class="bg-white rounded-2xl shadow-sm p-5">
                    <h2 class="font-bold text-gray-800 mb-3">Por día</h2>
                    <table class="w-full text-sm">
                        <thead class="text-gray-500 text-xs uppercase"><tr><th class="text-left py-1">Día</th><th class="text-right">Platos</th><th class="text-right">Promedio</th><th class="text-right">Tarde</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($dias as $d)
                                <tr>
                                    <td class="py-2 font-medium text-gray-700">{{ \App\Support\TiemposCocina::DIAS[(int) $d->grupo] ?? '' }}</td>
                                    <td class="text-right">{{ $cant($d->cantidad) }}</td>
                                    <td class="text-right font-semibold {{ $color($d->promedio) }}">{{ $min($d->promedio) }}</td>
                                    <td class="text-right">{{ $d->porcentaje_tarde }} %</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Por plato: los que más demoran arriba --}}
            <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                        <tr><th class="px-4 py-3 text-left">Plato</th><th class="px-4 py-3 text-right">Platos</th><th class="px-4 py-3 text-right">Promedio</th>
                            <th class="px-4 py-3 text-right">Más lento</th><th class="px-4 py-3 text-right">Salieron tarde</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($platos as $p)
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3 font-medium text-gray-800">{{ $p->grupo }}</td>
                                <td class="px-4 py-3 text-right">{{ $cant($p->cantidad) }}</td>
                                <td class="px-4 py-3 text-right font-bold {{ $color($p->promedio) }}">{{ $min($p->promedio) }}</td>
                                <td class="px-4 py-3 text-right text-gray-500">{{ $min($p->maximo) }}</td>
                                <td class="px-4 py-3 text-right">{{ $p->porcentaje_tarde }} %</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection

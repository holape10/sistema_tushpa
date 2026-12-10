@extends('layouts.app')
@section('title', 'Qué preparar')
@section('content')
    @php
        $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
        $dia = $fecha->locale('es')->isoFormat('dddd D [de] MMMM');
        $faltan = $insumos->where('falta', '>', 0);
    @endphp
    <style>@media print { aside, header, nav, .no-print { display: none !important; } main { padding: 0 !important; } }</style>

    <div class="max-w-6xl space-y-5">
        <section class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-emerald-700 via-teal-700 to-cyan-800 text-white shadow-lg">
            <div class="absolute -right-16 -top-16 w-64 h-64 rounded-full bg-white/10"></div>
            <div class="relative p-6 sm:p-8">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="flex-1 min-w-[240px]">
                        <p class="text-emerald-100 text-sm font-semibold tracking-wide uppercase">🍳 Qué preparar</p>
                        <h1 class="text-2xl sm:text-3xl font-black mt-1 first-letter:uppercase">{{ $dia }}</h1>
                        <p class="text-emerald-50 text-sm mt-1">Según lo vendido los últimos {{ \App\Support\PrevisionCocina::SEMANAS }} {{ $fecha->locale('es')->isoFormat('dddd') }}</p>
                    </div>
                    <button type="button" onclick="window.print()" class="no-print px-3 py-2 rounded-xl bg-white/15 hover:bg-white/25 text-sm font-semibold">🖨 Imprimir</button>
                </div>
                <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 mt-6">
                    @foreach ([['Porciones a preparar', number_format($platos->sum('preparar'))], ['Platos distintos', $platos->count()], ['Insumos que faltan', $faltan->count()]] as [$titulo, $valor])
                        <div class="rounded-2xl bg-white/10 backdrop-blur px-4 py-3 ring-1 ring-white/15">
                            <p class="text-xs text-emerald-50">{{ $titulo }}</p>
                            <p class="text-2xl font-black">{{ $valor }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <form method="GET" class="no-print bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-xs font-semibold text-gray-500">Para el día<input type="date" name="fecha" value="{{ $fecha->toDateString() }}" class="block mt-1 rounded-lg border-gray-300 text-sm"></label>
            <button class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-bold">Ver</button>
            <div class="flex gap-1.5">
                @foreach (['Hoy' => now()->toDateString(), 'Mañana' => now()->addDay()->toDateString()] as $nombre => $f)
                    <a href="{{ route('cocina.prevision', ['fecha' => $f]) }}" class="px-3 py-1.5 rounded-full text-xs font-semibold {{ $fecha->toDateString() === $f ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200' }}">{{ $nombre }}</a>
                @endforeach
            </div>
        </form>

        @if ($platos->isEmpty())
            <div class="bg-white rounded-2xl shadow-sm px-4 py-10 text-center text-gray-500">
                No hay ventas de platos esos días para calcular. Se arma solo cuando haya unas semanas de ventas.
            </div>
        @else
            <div class="grid lg:grid-cols-2 gap-5 items-start">
                <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
                    <h2 class="px-4 pt-4 font-bold text-gray-800">Platos</h2>
                    <table class="w-full text-sm">
                        <thead class="text-gray-500 text-xs uppercase"><tr><th class="px-4 py-2 text-left">Plato</th><th class="px-4 py-2 text-right">Preparar</th><th class="px-4 py-2 text-right">Lo más vendido</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($platos as $p)
                                <tr>
                                    <td class="px-4 py-2"><p class="font-medium text-gray-800">{{ $p->nombre }}</p>@if ($p->categoria)<p class="text-xs text-gray-400">{{ $p->categoria }}</p>@endif</td>
                                    <td class="px-4 py-2 text-right text-lg font-black text-emerald-700">{{ $p->preparar }}</td>
                                    <td class="px-4 py-2 text-right text-gray-500">{{ $cant($p->maximo) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
                    <h2 class="px-4 pt-4 font-bold text-gray-800">Insumos (según las recetas)</h2>
                    @if ($insumos->isEmpty())
                        <p class="px-4 py-6 text-sm text-gray-500">Esos platos aún no tienen receta. Ponles su receta para saber qué insumos se necesitan.</p>
                    @else
                        <table class="w-full text-sm">
                            <thead class="text-gray-500 text-xs uppercase"><tr><th class="px-4 py-2 text-left">Insumo</th><th class="px-4 py-2 text-right">Se necesita</th><th class="px-4 py-2 text-right">Hay</th><th class="px-4 py-2 text-right">Falta</th></tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($insumos as $i)
                                    <tr @class(['bg-red-50/60' => $i->falta > 0])>
                                        <td class="px-4 py-2 font-medium text-gray-800">{{ $i->nombre }}</td>
                                        <td class="px-4 py-2 text-right whitespace-nowrap">{{ $cant($i->necesario) }} {{ $i->unidad }}</td>
                                        <td class="px-4 py-2 text-right text-gray-500 whitespace-nowrap">{{ $cant($i->stock) }}</td>
                                        <td class="px-4 py-2 text-right font-bold whitespace-nowrap {{ $i->falta > 0 ? 'text-red-600' : 'text-emerald-600' }}">{{ $i->falta > 0 ? $cant($i->falta).' '.$i->unidad : '✔' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        @endif
    </div>
@endsection

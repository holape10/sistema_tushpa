@extends('layouts.app')
@section('title', 'Reportes de panadería')

@section('content')
@php
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $t = $totales;
    $maxDia = max(1, (float) $dias->max('producido'));
@endphp
<div class="max-w-6xl mx-auto space-y-5">
    <div class="flex flex-wrap items-end gap-3 print:hidden">
        <h1 class="flex-1 text-xl font-black text-gray-800">📊 Reportes de panadería</h1>
        <form method="GET" class="flex items-end gap-2">
            <label class="text-xs font-semibold text-gray-600">Desde<input type="date" name="desde" value="{{ $desde }}" class="mt-1 block h-9 rounded-xl border-gray-300 text-sm"></label>
            <label class="text-xs font-semibold text-gray-600">Hasta<input type="date" name="hasta" value="{{ $hasta }}" class="mt-1 block h-9 rounded-xl border-gray-300 text-sm"></label>
            <button class="px-3 h-9 rounded-xl bg-indigo-600 text-white text-sm font-semibold">Ver</button>
        </form>
        <button type="button" onclick="window.print()" class="px-3 h-9 rounded-xl bg-gray-100 text-sm font-semibold">Imprimir</button>
    </div>
    <p class="hidden print:block text-sm">Del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}</p>

    <section class="grid grid-cols-2 md:grid-cols-4 gap-3">
        @foreach ([
            ['Ventas de pan', $soles($t['ventas']), 'caja + bodegas', 'text-green-700'],
            ['Costo de insumos', $soles($t['costo']), $num($t['tandas']).' bolsas', 'text-gray-800'],
            ['Pago a panaderos', $soles($t['panaderos']), 'pagos y adelantos', 'text-gray-800'],
            ['Ganancia estimada', $soles($t['ganancia']), 'ventas − insumos − panaderos', $t['ganancia'] >= 0 ? 'text-indigo-700' : 'text-red-600'],
            ['Producido', $num($t['producido']), 'panes', 'text-gray-800'],
            ['Vendido en caja', $num($t['vendido']), 'panes', 'text-gray-800'],
            ['A bodegas', $num($t['reparto']), 'panes', 'text-sky-700'],
            ['Dado de baja', $num($t['baja']), $t['merma'].'% · '.$soles($t['costo_baja']), $t['merma'] > 5 ? 'text-red-600' : 'text-gray-800'],
        ] as [$titulo, $valor, $nota, $color])
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <p class="text-xs text-gray-500">{{ $titulo }}</p>
                <p class="text-xl font-black {{ $color }}">{{ $valor }}</p>
                <p class="text-xs text-gray-400">{{ $nota }}</p>
            </div>
        @endforeach
    </section>

    <section class="bg-white rounded-2xl shadow-sm">
        <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">Por pan</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr><th class="px-4 py-2 text-left">Pan</th><th class="px-4 py-2 text-right">Producido</th><th class="px-4 py-2 text-right">Caja</th><th class="px-4 py-2 text-right">Bodegas</th>
                        <th class="px-4 py-2 text-right">Baja</th><th class="px-4 py-2 text-right">% baja</th><th class="px-4 py-2 text-right">Costo</th><th class="px-4 py-2 text-right">Venta</th><th class="px-4 py-2 text-right">Margen</th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($panes->sortByDesc(fn ($p) => $p->venta + $p->venta_reparto) as $p)
                        @php
                            $venta = $p->venta + $p->venta_reparto;
                            $pctBaja = $p->producido > 0 ? round($p->baja / $p->producido * 100, 1) : 0;
                        @endphp
                        <tr>
                            <td class="px-4 py-2 font-medium">{{ $p->pronom }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($p->producido) }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($p->vendido) }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($p->reparto) }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($p->baja) }}</td>
                            <td class="px-4 py-2 text-right {{ $pctBaja > 5 ? 'text-red-600 font-bold' : 'text-gray-500' }}">{{ $pctBaja }}%</td>
                            <td class="px-4 py-2 text-right">{{ $soles($p->costo) }}</td>
                            <td class="px-4 py-2 text-right">{{ $soles($venta) }}</td>
                            <td class="px-4 py-2 text-right font-bold {{ $venta - $p->costo >= 0 ? 'text-green-700' : 'text-red-600' }}">{{ $soles($venta - $p->costo) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-8 text-center text-gray-400">Sin datos en esas fechas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="px-5 py-2 text-xs text-gray-400">Más de 5% de baja: conviene hacer menos de ese pan.</p>
    </section>

    <div class="grid lg:grid-cols-2 gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm">
            <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">Producción por día</h2>
            <ul class="divide-y divide-gray-100 text-sm">
                @forelse ($dias as $d)
                    <li class="flex items-center gap-3 px-5 py-1.5">
                        <span class="w-20 text-xs text-gray-500">{{ \Carbon\Carbon::parse($d->fecha)->locale('es')->isoFormat('ddd DD/MM') }}</span>
                        <span class="flex-1 h-2 rounded bg-gray-100"><span class="block h-2 rounded bg-amber-500" style="width: {{ round($d->producido / $maxDia * 100) }}%"></span></span>
                        <span class="w-20 text-right">{{ $num($d->producido) }}</span>
                        <span class="w-20 text-right text-xs text-gray-500">{{ $soles($d->costo) }}</span>
                    </li>
                @empty
                    <li class="px-5 py-6 text-center text-gray-400">Sin producción.</li>
                @endforelse
            </ul>
        </section>

        <div class="space-y-5">
            <section class="bg-white rounded-2xl shadow-sm">
                <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">Por turno</h2>
                <table class="w-full text-sm">
                    <thead class="text-xs text-gray-500"><tr><th class="px-4 py-2 text-left">Turno</th><th class="px-4 py-2 text-right">Bolsas</th><th class="px-4 py-2 text-right">Panes</th><th class="px-4 py-2 text-right">Rendimiento</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($turnos as $tu)
                            <tr><td class="px-4 py-1.5">{{ \App\Support\Panaderia::TURNOS[$tu->turno] ?? $tu->turno }}</td><td class="px-4 py-1.5 text-right">{{ $num($tu->tandas) }}</td>
                                <td class="px-4 py-1.5 text-right">{{ $num($tu->producido) }}</td>
                                <td class="px-4 py-1.5 text-right {{ $tu->producido < $tu->esperado ? 'text-red-600' : 'text-green-700' }}">{{ $tu->esperado > 0 ? round($tu->producido / $tu->esperado * 100, 1) : 0 }}%</td></tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-4 text-center text-gray-400">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <p class="px-5 py-2 text-xs text-gray-400">Rendimiento: panes que salieron frente a los que debían salir.</p>
            </section>

            <section class="bg-white rounded-2xl shadow-sm">
                <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">Pagado a panaderos</h2>
                <ul class="divide-y divide-gray-100 text-sm">
                    @forelse ($pagos as $g)
                        <li class="flex justify-between px-5 py-1.5"><span>{{ $g->nombre }} <span class="text-xs text-gray-400">({{ $g->pagos }})</span></span><b>{{ $soles($g->total) }}</b></li>
                    @empty
                        <li class="px-5 py-4 text-center text-gray-400">Sin pagos.</li>
                    @endforelse
                </ul>
            </section>

            <section class="bg-white rounded-2xl shadow-sm">
                <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">Bodegas que más compran</h2>
                <ul class="divide-y divide-gray-100 text-sm">
                    @forelse ($bodegas as $b)
                        <li class="flex justify-between px-5 py-1.5"><span>{{ $b->clinom }} <span class="text-xs text-gray-400">({{ $b->repartos }})</span></span><b>{{ $soles($b->importe) }}</b></li>
                    @empty
                        <li class="px-5 py-4 text-center text-gray-400">Sin repartos.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</div>
@endsection

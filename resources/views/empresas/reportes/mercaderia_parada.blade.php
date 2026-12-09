@extends('layouts.app')
@section('title', 'Mercadería parada')
@section('content')
    @php
        $s = fn ($n) => 'S/ '.number_format((float) $n, 2);
        $fecha = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : null;
        $url = fn (array $extra) => route('mercaderia_parada.index', array_filter(array_merge($filtros, $extra), fn ($v) => $v !== null && $v !== ''));
        $porcentaje = $inventario > 0 ? round($capital / $inventario * 100) : 0;
    @endphp
    <style>@media print { aside, header, nav, .no-print { display: none !important; } main { padding: 0 !important; } }</style>

    <div class="max-w-6xl space-y-5">
        <section class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-amber-700 via-orange-700 to-rose-700 text-white shadow-lg">
            <div class="absolute -right-16 -top-16 w-64 h-64 rounded-full bg-white/10"></div>
            <div class="relative p-6 sm:p-8">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="flex-1 min-w-[240px]">
                        <p class="text-amber-100 text-sm font-semibold tracking-wide uppercase">📦 Mercadería parada</p>
                        <h1 class="text-2xl sm:text-3xl font-black mt-1">Lo que no se vende hace {{ $filtros['dias'] }} días o más</h1>
                        <p class="text-amber-50 text-sm mt-1">Rematar, poner en oferta o dejar de comprar.</p>
                    </div>
                    <div class="no-print flex gap-2">
                        <a href="{{ route('mercaderia_parada.excel', array_filter($filtros)) }}" class="px-3 py-2 rounded-xl bg-white/15 hover:bg-white/25 text-sm font-semibold">📊 Excel</a>
                        <button type="button" onclick="window.print()" class="px-3 py-2 rounded-xl bg-white/15 hover:bg-white/25 text-sm font-semibold">🖨 Imprimir</button>
                    </div>
                </div>
                <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 mt-6">
                    @foreach ([['Plata parada (al costo)', $s($capital)], ['Productos parados', number_format($total_productos)], ['De todo tu inventario', $porcentaje.' %']] as [$titulo, $valor])
                        <div class="rounded-2xl bg-white/10 backdrop-blur px-4 py-3 ring-1 ring-white/15">
                            <p class="text-xs text-amber-50">{{ $titulo }}</p>
                            <p class="text-2xl font-black">{{ $valor }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <form method="GET" class="no-print bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-xs font-semibold text-gray-500">Sin vender
                <select name="dias" class="block mt-1 rounded-lg border-gray-300 text-sm">
                    @foreach (\App\Support\MercaderiaParada::DIAS as $d)
                        <option value="{{ $d }}" @selected($filtros['dias'] === $d)>{{ $d === 365 ? '1 año' : $d.' días' }} o más</option>
                    @endforeach
                </select>
            </label>
            @if ($almacenes->count() > 1)
                <label class="text-xs font-semibold text-gray-500">Almacén
                    <select name="almacen" class="block mt-1 rounded-lg border-gray-300 text-sm">
                        <option value="">Todos</option>
                        @foreach ($almacenes as $a)
                            <option value="{{ $a->id_almacen }}" @selected($filtros['almacen'] === (int) $a->id_almacen)>{{ $a->descripcion }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="text-xs font-semibold text-gray-500">Categoría
                <select name="categoria" class="block mt-1 rounded-lg border-gray-300 text-sm">
                    <option value="">Todas</option>
                    @foreach ($categorias as $c)
                        <option value="{{ $c->cat_id }}" @selected($filtros['categoria'] === (int) $c->cat_id)>{{ $c->cat_nom }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-500">Ordenar
                <select name="orden" class="block mt-1 rounded-lg border-gray-300 text-sm">
                    <option value="valor" @selected($filtros['orden'] === 'valor')>Más plata parada</option>
                    <option value="dias" @selected($filtros['orden'] === 'dias')>Más días sin vender</option>
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-500">Buscar
                <input name="q" value="{{ $filtros['q'] }}" placeholder="Producto o código" class="block mt-1 rounded-lg border-gray-300 text-sm">
            </label>
            <button class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-bold">Ver</button>
        </form>

        {{-- Cuánto tiempo lleva parada la plata --}}
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
            @foreach ($rangos as $nombre => $r)
                <div @class(['rounded-2xl bg-white shadow-sm px-4 py-3 border-l-4',
                    'border-amber-400' => $nombre === 'Menos de 3 meses', 'border-orange-500' => $nombre === '3 a 6 meses',
                    'border-rose-500' => $nombre === '6 meses a 1 año', 'border-red-700' => $nombre === 'Más de 1 año', 'border-gray-300' => $nombre === 'Sin movimientos'])>
                    <p class="text-xs font-semibold text-gray-500">{{ $nombre }}</p>
                    <p class="text-lg font-black text-gray-800">{{ $s($r['capital']) }}</p>
                    <p class="text-xs text-gray-500">{{ $r['cantidad'] }} {{ $r['cantidad'] === 1 ? 'producto' : 'productos' }}</p>
                </div>
            @endforeach
        </div>

        <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                    <tr>
                        <th class="px-4 py-3 text-left">Producto</th>
                        <th class="px-4 py-3 text-right">Stock</th>
                        <th class="px-4 py-3 text-right">Plata parada</th>
                        <th class="px-4 py-3 text-right">Precio</th>
                        <th class="px-4 py-3 text-left">Última venta</th>
                        <th class="px-4 py-3 text-right">Días</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($productos->take(\App\Support\MercaderiaParada::EN_PANTALLA) as $p)
                        <tr class="hover:bg-gray-50">
                            <td class="px-4 py-3">
                                <p class="font-medium text-gray-800">{{ $p->pronom }}</p>
                                <p class="text-xs text-gray-400">{{ $p->procod }}{{ $p->cat_nom ? ' · '.$p->cat_nom : '' }}</p>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">{{ \App\Support\Unidades::texto($p->stock, $p->umecod ?: 'NIU', $p->ume_equivalente, (float) $p->factor_equivalente) }}</td>
                            <td class="px-4 py-3 text-right font-bold text-gray-800 whitespace-nowrap">{{ $s($p->valor) }}</td>
                            <td class="px-4 py-3 text-right text-gray-500 whitespace-nowrap">{{ $s($p->propun) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if ($p->ultima_venta)
                                    {{ $fecha($p->ultima_venta) }}
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 text-xs font-semibold">Nunca se vendió</span>
                                @endif
                                @if ($p->ultimo_ingreso)<p class="text-xs text-gray-400">Llegó: {{ $fecha($p->ultimo_ingreso) }}</p>@endif
                            </td>
                            <td @class(['px-4 py-3 text-right font-black whitespace-nowrap',
                                'text-amber-600' => $p->dias !== null && $p->dias < 90, 'text-orange-600' => $p->dias !== null && $p->dias >= 90 && $p->dias < 180,
                                'text-red-700' => $p->dias !== null && $p->dias >= 180, 'text-gray-400' => $p->dias === null])>{{ $p->dias ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-10 text-center text-gray-500">✅ No hay mercadería parada con estos filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($total_productos > \App\Support\MercaderiaParada::EN_PANTALLA)
                <p class="px-4 py-3 text-xs text-gray-500 border-t">Se muestran los primeros {{ \App\Support\MercaderiaParada::EN_PANTALLA }} de {{ number_format($total_productos) }}. El Excel los tiene todos.</p>
            @endif
        </div>
    </div>
@endsection

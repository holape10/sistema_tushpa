@extends('layouts.app')
@section('title', 'Catálogo central')
@section('content')
    @include('empresas.sedes._nav')
    @php
        $otras = $sedes->reject(fn ($s) => (int) $s->id_empresa_negocio === $origen);
        $nombreOrigen = $sedes->firstWhere('id_empresa_negocio', $origen)->nombre_comercial ?? '';
        $estados = ['PENDIENTE' => ['Programado', 'bg-sky-100 text-sky-700'], 'APLICADO' => ['En curso', 'bg-emerald-100 text-emerald-700'],
            'HECHO' => ['Aplicado', 'bg-gray-100 text-gray-600'], 'TERMINADO' => ['Terminó', 'bg-gray-100 text-gray-600'], 'ANULADO' => ['Anulado', 'bg-red-100 text-red-700']];
    @endphp

    <div class="max-w-7xl space-y-5">
        <form method="GET" class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-sm font-semibold text-gray-600">Sede modelo
                <select name="origen" onchange="this.form.categoria.value = ''; this.form.submit()" class="block mt-1 rounded-xl border-gray-300">
                    @foreach ($sedes as $s)<option value="{{ $s->id_empresa_negocio }}" @selected((int) $s->id_empresa_negocio === $origen)>{{ $s->nombre_comercial }}</option>@endforeach
                </select></label>
            <label class="text-sm font-semibold text-gray-600">Categoría
                <select name="categoria" onchange="this.form.submit()" class="block mt-1 rounded-xl border-gray-300">
                    <option value="">Todas</option>
                    @foreach ($categorias as $c)<option value="{{ $c->cat_id }}" @selected($categoria === (int) $c->cat_id)>{{ $c->cat_nom }}</option>@endforeach
                </select></label>
            <label class="text-sm font-semibold text-gray-600 flex-1 min-w-48">Buscar
                <input name="buscar" value="{{ $buscar }}" placeholder="Nombre o código" class="block w-full mt-1 rounded-xl border-gray-300"></label>
            <button class="px-4 py-2 rounded-xl bg-gray-800 text-white font-semibold">Ver</button>
        </form>

        @if ($otras->isNotEmpty())
            <form id="copiar" method="POST" action="{{ route('sedes.catalogo.copiar') }}" class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-center gap-3"
                  onsubmit="return confirm('¿Copiar los productos marcados a las sedes elegidas?')">
                @csrf
                <input type="hidden" name="origen" value="{{ $origen }}">
                <span class="text-sm font-semibold text-gray-600">Copiar lo marcado a:</span>
                @foreach ($otras as $s)
                    <label class="text-sm flex items-center gap-1"><input type="checkbox" name="destinos[]" value="{{ $s->id_empresa_negocio }}" checked class="rounded"> {{ $s->nombre_comercial }}</label>
                @endforeach
                <label class="text-sm flex items-center gap-1 ml-2"><input type="checkbox" name="con_precio" value="1" class="rounded"> Con el mismo precio</label>
                <button class="ml-auto px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold"><i class="fas fa-copy"></i> Copiar</button>
                <p class="w-full text-xs text-gray-400">Copia nombre, categoría, foto y receta. Si la sede ya lo tiene, lo actualiza (su precio solo con "mismo precio"). Los combos no se copian.</p>
            </form>
        @endif

        <form id="precios" method="POST" action="{{ route('sedes.catalogo.precios') }}">@csrf</form>
        <div class="bg-white rounded-2xl shadow-sm overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                    <tr>
                        <th class="px-3 py-2"><input type="checkbox" class="rounded" onclick="document.querySelectorAll('.marca').forEach(c => c.checked = this.checked)"></th>
                        <th class="text-left px-3 py-2">Producto</th>
                        <th class="text-right px-3 py-2 whitespace-nowrap">{{ $nombreOrigen }}</th>
                        @foreach ($otras as $s)<th class="text-right px-3 py-2 whitespace-nowrap">{{ $s->nombre_comercial }}</th>@endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($productos as $p)
                        <tr>
                            <td class="px-3 py-2 text-center"><input type="checkbox" form="copiar" name="productos[]" value="{{ $p->IdProducto }}" class="marca rounded"></td>
                            <td class="px-3 py-2">
                                <p class="font-semibold">{{ $p->pronom }}</p>
                                <p class="text-xs text-gray-400">{{ $p->cat_nom }}{{ $p->procod ? ' · '.$p->procod : '' }}</p>
                            </td>
                            <td class="px-3 py-2 text-right"><input type="number" step="0.01" min="0" form="precios" name="precio[{{ $p->IdProducto }}]" value="{{ (float) $p->propun }}" class="w-24 rounded-lg border-gray-300 text-right text-sm"></td>
                            @foreach ($otras as $s)
                                @php $en = $p->en[(int) $s->id_empresa_negocio] ?? null; @endphp
                                <td class="px-3 py-2 text-right">
                                    @if ($en)
                                        <input type="number" step="0.01" min="0" form="precios" name="precio[{{ $en['id'] }}]" value="{{ $en['precio'] }}"
                                               class="w-24 rounded-lg text-right text-sm {{ abs($en['precio'] - (float) $p->propun) > 0.001 ? 'border-amber-400 bg-amber-50' : 'border-gray-300' }}">
                                    @else
                                        <span class="text-xs text-gray-400">No lo tiene</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ 3 + $otras->count() }}" class="px-3 py-8 text-center text-gray-500">Sin productos.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($productos->isNotEmpty())
                <div class="p-4 flex items-center gap-3">
                    <p class="text-xs text-gray-400">En ámbar: precio distinto al de {{ $nombreOrigen }}.{{ $productos->count() >= \App\Support\Sedes\CatalogoCentral::LIMITE ? ' Se muestran los primeros '.\App\Support\Sedes\CatalogoCentral::LIMITE.': usa el buscador.' : '' }}</p>
                    <button form="precios" class="ml-auto px-4 py-2 rounded-xl bg-emerald-600 text-white font-bold"><i class="fas fa-floppy-disk"></i> Guardar precios</button>
                </div>
            @endif
        </div>

        {{-- Precios programados y promociones --}}
        <div class="grid lg:grid-cols-2 gap-5 items-start">
            <form method="POST" action="{{ route('sedes.catalogo.programar') }}" class="bg-white rounded-2xl shadow-sm p-5 space-y-3">
                @csrf
                <h2 class="font-bold text-gray-800">Programar precio o promoción</h2>
                <p class="text-xs text-gray-500">Se aplica en todas las sedes que tienen el producto. Con fecha de fin, es promoción: al terminar vuelve el precio de antes.</p>
                <label class="block text-sm font-semibold text-gray-600">Producto
                    <select name="IdProducto" required class="block w-full mt-1 rounded-xl border-gray-300">
                        @foreach ($productos as $p)<option value="{{ $p->IdProducto }}">{{ $p->pronom }} (S/ {{ number_format($p->propun, 2) }})</option>@endforeach
                    </select></label>
                <div class="grid grid-cols-3 gap-2">
                    <label class="text-sm font-semibold text-gray-600">Precio<input type="number" step="0.01" min="0" name="precio" required class="block w-full mt-1 rounded-xl border-gray-300"></label>
                    <label class="text-sm font-semibold text-gray-600">Desde<input type="datetime-local" name="desde" required value="{{ now()->addDay()->startOfDay()->format('Y-m-d\TH:i') }}" class="block w-full mt-1 rounded-xl border-gray-300"></label>
                    <label class="text-sm font-semibold text-gray-600">Hasta<input type="datetime-local" name="hasta" class="block w-full mt-1 rounded-xl border-gray-300"></label>
                </div>
                <button class="px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold"><i class="fas fa-clock"></i> Programar</button>
            </form>

            <div class="bg-white rounded-2xl shadow-sm p-5">
                <h2 class="font-bold text-gray-800 mb-3">Programados</h2>
                @forelse ($programados as $g)
                    <div class="flex items-center gap-3 py-2 border-b border-gray-100 last:border-0 text-sm">
                        <div class="flex-1">
                            <p class="font-semibold">{{ $g->pronom }} · S/ {{ number_format($g->precio, 2) }}</p>
                            <p class="text-xs text-gray-500">{{ \Carbon\Carbon::parse($g->desde)->format('d/m H:i') }}{{ $g->hasta ? ' → '.\Carbon\Carbon::parse($g->hasta)->format('d/m H:i') : '' }}</p>
                        </div>
                        <span class="text-xs font-bold px-2 py-0.5 rounded-full {{ $estados[$g->estado][1] ?? '' }}">{{ $estados[$g->estado][0] ?? $g->estado }}</span>
                        @if (in_array($g->estado, ['PENDIENTE', 'APLICADO'], true))
                            <form method="POST" action="{{ route('sedes.catalogo.anular', $g->id) }}" onsubmit="return confirm('¿Anular?')">@csrf
                                <button class="text-red-600 text-xs font-semibold">{{ $g->estado === 'APLICADO' ? 'Terminar' : 'Anular' }}</button></form>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-gray-500">Nada programado.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection

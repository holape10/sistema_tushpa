@extends('layouts.app')
@section('title', 'Reparto a bodegas')

@section('content')
@php
    use App\Support\PanaderiaReparto;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $colores = ['RUTA' => 'bg-amber-100 text-amber-800', 'LIQUIDADO' => 'bg-green-100 text-green-800', 'ANULADO' => 'bg-gray-100 text-gray-500'];
@endphp
<div class="max-w-6xl mx-auto space-y-5">
    @include('empresas.partials.alert')
    @if (session('imprimir'))
        <script>window.open(@js(session('imprimir')), '_blank');</script>
    @endif

    <div class="grid lg:grid-cols-[1fr_1fr] gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm p-5" x-data="{
                panes: @js($panes),
                cliente: null, q: '', resultados: [], nuevo: false, nuevoNombre: '', nuevoDoc: '',
                cantidades: {}, precios: {}, filtro: '', todos: false,
                init() { this.panes.forEach(p => this.precios[p.id] = p.precio) },
                async buscar() {
                    if (this.q.trim().length < 2) { this.resultados = []; return; }
                    const r = await fetch(@js(route('panaderia.reparto.clientes')) + '?q=' + encodeURIComponent(this.q.trim()), { headers: { Accept: 'application/json' } });
                    this.resultados = r.ok ? await r.json() : [];
                },
                async elegir(c) {
                    this.cliente = c; this.resultados = []; this.q = '';
                    this.panes.forEach(p => this.precios[p.id] = p.precio);
                    const r = await fetch(@js(url('/panaderia/reparto/precios')) + '/' + c.clicod, { headers: { Accept: 'application/json' } });
                    if (r.ok) { Object.entries(await r.json()).forEach(([id, precio]) => this.precios[id] = precio); }
                },
                async crear() {
                    const r = await fetch(@js(route('panaderia.reparto.clientes.crear')), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                        'X-CSRF-TOKEN': @js(csrf_token()) }, body: JSON.stringify({ nombre: this.nuevoNombre, documento: this.nuevoDoc || null }) });
                    if (r.ok) { this.elegir(await r.json()); this.nuevo = false; this.nuevoNombre = ''; this.nuevoDoc = ''; } else { alert('Revisa el nombre y el documento.'); }
                },
                get visibles() {
                    const f = this.filtro.trim().toLowerCase();
                    return this.panes.filter(p => (this.todos || p.pan || this.cantidades[p.id]) && (!f || p.nombre.toLowerCase().includes(f)));
                },
                get total() { return this.panes.reduce((s, p) => s + (parseFloat(this.cantidades[p.id]) || 0) * (parseFloat(this.precios[p.id]) || 0), 0) },
                get lineas() { return this.panes.filter(p => parseFloat(this.cantidades[p.id]) > 0) },
            }">
            <h1 class="text-xl font-black text-gray-800">🚚 Cargar reparto</h1>
            <form method="POST" action="{{ route('panaderia.reparto.salida') }}" class="mt-4 space-y-3">
                @csrf
                <div class="relative" @click.outside="resultados = []">
                    <template x-if="!cliente">
                        <div class="flex gap-2">
                            <input type="search" x-model="q" @input.debounce.300ms="buscar()" @keydown.enter.prevent="resultados[0] && elegir(resultados[0])"
                                   placeholder="Bodega: nombre o RUC/DNI" class="flex-1 h-11 rounded-xl border-gray-300">
                            <button type="button" @click="nuevo = !nuevo" class="px-3 h-11 rounded-xl bg-gray-100 text-sm font-semibold">+ Nueva</button>
                        </div>
                    </template>
                    <template x-if="cliente">
                        <div class="flex items-center gap-3 h-11 px-4 rounded-xl bg-indigo-50 ring-1 ring-indigo-200">
                            <span class="flex-1 font-bold text-indigo-900 truncate" x-text="cliente.clinom"></span>
                            <button type="button" @click="cliente = null" class="text-indigo-600 text-sm font-semibold">Cambiar</button>
                        </div>
                    </template>
                    <input type="hidden" name="clicod" :value="cliente ? cliente.clicod : ''">
                    <ul x-show="resultados.length" x-cloak class="absolute z-10 mt-1 w-full bg-white rounded-xl shadow-lg ring-1 ring-gray-200 max-h-64 overflow-auto">
                        <template x-for="c in resultados" :key="c.clicod">
                            <li><button type="button" @click="elegir(c)" class="w-full text-left px-4 py-2 text-sm hover:bg-indigo-50"><span x-text="c.clinom"></span> <span class="text-xs text-gray-400" x-text="c.clinum"></span></button></li>
                        </template>
                    </ul>
                </div>
                <div x-show="nuevo && !cliente" x-cloak class="flex gap-2">
                    <input x-model="nuevoNombre" placeholder="Nombre de la bodega" class="flex-1 h-10 rounded-xl border-gray-300 text-sm uppercase">
                    <input x-model="nuevoDoc" placeholder="RUC/DNI" class="w-32 h-10 rounded-xl border-gray-300 text-sm">
                    <button type="button" @click="crear()" :disabled="!nuevoNombre.trim()" class="px-3 h-10 rounded-xl bg-indigo-600 text-white text-sm font-semibold disabled:opacity-50">Crear</button>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    <input type="date" name="fecha" value="{{ old('fecha', $fecha) }}" required class="h-10 rounded-xl border-gray-300 text-sm">
                    <select name="turno" class="h-10 rounded-xl border-gray-300 text-sm">
                        @foreach (\App\Support\Panaderia::TURNOS as $k => $v)<option value="{{ $k }}" @selected(old('turno') === $k)>{{ $v }}</option>@endforeach
                    </select>
                    <input name="repartidor" value="{{ old('repartidor') }}" list="repartidores" maxlength="80" placeholder="Repartidor" class="h-10 rounded-xl border-gray-300 text-sm uppercase">
                    <datalist id="repartidores">@foreach ($repartidores as $r)<option value="{{ $r }}">@endforeach</datalist>
                </div>

                <div class="flex items-center gap-2">
                    <input type="search" x-model="filtro" placeholder="Filtrar pan" class="flex-1 h-9 rounded-xl border-gray-300 text-sm">
                    <label class="flex items-center gap-1 text-xs text-gray-600"><input type="checkbox" x-model="todos" class="rounded"> Otros productos</label>
                </div>
                <div class="max-h-80 overflow-auto rounded-xl ring-1 ring-gray-100">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-xs text-gray-500 sticky top-0"><tr><th class="px-3 py-2 text-left">Pan</th><th class="px-3 py-2 w-24">Lleva</th><th class="px-3 py-2 w-24">Precio</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="p in visibles" :key="p.id">
                                <tr>
                                    <td class="px-3 py-1.5" x-text="p.nombre"></td>
                                    <td class="px-3 py-1.5"><input type="number" x-model="cantidades[p.id]" step="0.01" min="0" class="w-full h-8 rounded-lg border-gray-300 text-sm text-right"></td>
                                    <td class="px-3 py-1.5"><input type="number" x-model="precios[p.id]" step="0.01" min="0" class="w-full h-8 rounded-lg border-gray-300 text-sm text-right"></td>
                                </tr>
                            </template>
                            <tr x-show="!visibles.length"><td colspan="3" class="px-3 py-6 text-center text-gray-400">Arma primero las recetas o marca «Otros productos».</td></tr>
                        </tbody>
                    </table>
                </div>
                <template x-for="(p, i) in lineas" :key="p.id">
                    <span>
                        <input type="hidden" :name="'lineas[' + i + '][IdProducto]'" :value="p.id">
                        <input type="hidden" :name="'lineas[' + i + '][llevado]'" :value="cantidades[p.id]">
                        <input type="hidden" :name="'lineas[' + i + '][precio]'" :value="precios[p.id]">
                    </span>
                </template>
                <input name="observacion" value="{{ old('observacion') }}" maxlength="150" placeholder="Observación (opcional)" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                <div class="flex items-center gap-3">
                    <p class="flex-1 text-sm text-gray-600">Total <b class="text-lg text-gray-900" x-text="'S/ ' + total.toFixed(2)"></b></p>
                    <button :disabled="!cliente || !lineas.length" class="px-5 h-11 rounded-xl bg-indigo-600 text-white font-bold hover:bg-indigo-700 disabled:opacity-50">Cargar e imprimir</button>
                </div>
                <p class="text-xs text-gray-400">El pan sale del almacén. Al volver, liquida lo devuelto.</p>
            </form>
        </section>

        <section class="bg-white rounded-2xl shadow-sm">
            <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
                <h2 class="flex-1 font-bold text-gray-800">Repartos del día</h2>
                <form method="GET"><input type="date" name="fecha" value="{{ $fecha }}" onchange="this.form.submit()" class="h-9 rounded-xl border-gray-300 text-sm"></form>
                <a href="{{ route('panaderia.reparto.fijos') }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Pedidos fijos</a>
                <a href="{{ route('panaderia.reparto.bodegas') }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Bodegas y saldos</a>
            </header>
            @if ($fijosPendientes > 0)
                <form method="POST" action="{{ route('panaderia.reparto.fijos.cargar') }}" class="flex items-center gap-3 px-5 py-3 bg-amber-50 border-b border-amber-100">
                    @csrf <input type="hidden" name="fecha" value="{{ $fecha }}">
                    <p class="flex-1 text-sm text-amber-800">Hay <b>{{ $fijosPendientes }}</b> pedido(s) fijo(s) por cargar este día.</p>
                    <button class="px-4 h-9 rounded-xl bg-amber-500 text-white text-sm font-bold hover:bg-amber-600">Cargar todos</button>
                </form>
            @endif
            <ul class="divide-y divide-gray-100">
                @forelse ($repartos as $r)
                    <li class="flex items-center gap-3 px-5 py-3 text-sm">
                        <div class="flex-1 min-w-0">
                            <p class="font-semibold truncate">N° {{ $r->id }} · {{ $r->clinom }}</p>
                            <p class="text-xs text-gray-400">{{ \App\Support\Panaderia::TURNOS[$r->turno] ?? $r->turno }}{{ $r->repartidor ? ' · '.$r->repartidor : '' }} · {{ $num($r->llevado) }} panes</p>
                        </div>
                        <span class="px-2 py-0.5 rounded-full text-xs font-bold {{ $colores[$r->estado] ?? '' }}">{{ PanaderiaReparto::ESTADOS[$r->estado] ?? $r->estado }}</span>
                        <span class="w-24 text-right font-bold">{{ $soles($r->importe) }}</span>
                        <a href="{{ route('panaderia.reparto.ver', $r->id) }}" class="px-3 py-1 rounded-lg text-xs font-bold {{ $r->estado === 'RUTA' ? 'bg-green-600 text-white' : 'bg-gray-100 text-gray-700' }}">{{ $r->estado === 'RUTA' ? 'Liquidar' : 'Ver' }}</a>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-gray-400">Sin repartos este día.</li>
                @endforelse
            </ul>
            @php $activos = $repartos->where('estado', '!=', 'ANULADO'); @endphp
            <p class="px-5 py-3 border-t border-gray-100 text-sm text-gray-600">Panes llevados <b>{{ $num($activos->sum('llevado')) }}</b> · Importe <b>{{ $soles($activos->sum('importe')) }}</b></p>
        </section>
    </div>
</div>
@endsection

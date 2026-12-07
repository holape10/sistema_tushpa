@extends('layouts.app')
@section('title', 'Pedidos fijos')

@section('content')
@php
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $dias = [1 => 'Lu', 2 => 'Ma', 3 => 'Mi', 4 => 'Ju', 5 => 'Vi', 6 => 'Sá', 7 => 'Do'];
@endphp
<div class="max-w-6xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    <div class="grid lg:grid-cols-2 gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm p-5" x-data="{
                panes: @js($panes),
                cliente: @js($editar ? ['clicod' => $editar->clicod, 'clinom' => $editar->clinom] : null),
                q: '', resultados: [], filtro: '', todos: false,
                cantidades: @js((object) $cantidades->all()),
                async buscar() {
                    if (this.q.trim().length < 2) { this.resultados = []; return; }
                    const r = await fetch(@js(route('panaderia.reparto.clientes')) + '?q=' + encodeURIComponent(this.q.trim()), { headers: { Accept: 'application/json' } });
                    this.resultados = r.ok ? await r.json() : [];
                },
                get visibles() {
                    const f = this.filtro.trim().toLowerCase();
                    return this.panes.filter(p => (this.todos || p.pan || this.cantidades[p.id]) && (!f || p.nombre.toLowerCase().includes(f)));
                },
                get lineas() { return this.panes.filter(p => parseFloat(this.cantidades[p.id]) > 0) },
            }">
            <h1 class="text-xl font-black text-gray-800">📅 {{ $editar ? 'Editar pedido fijo' : 'Nuevo pedido fijo' }}</h1>
            <form method="POST" action="{{ $editar ? route('panaderia.reparto.fijos.actualizar', $editar->id) : route('panaderia.reparto.fijos.guardar') }}" class="mt-4 space-y-3">
                @csrf
                <div class="relative" @click.outside="resultados = []">
                    <template x-if="!cliente">
                        <input type="search" x-model="q" @input.debounce.300ms="buscar()" @keydown.enter.prevent="resultados[0] && (cliente = resultados[0], resultados = [])"
                               placeholder="Bodega: nombre o RUC/DNI" class="w-full h-11 rounded-xl border-gray-300">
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
                            <li><button type="button" @click="cliente = c; resultados = []" class="w-full text-left px-4 py-2 text-sm hover:bg-indigo-50" x-text="c.clinom"></button></li>
                        </template>
                    </ul>
                </div>
                <p class="text-xs text-gray-400">La bodega se crea al cargar un reparto (+ Nueva).</p>

                <div class="flex flex-wrap items-center gap-2">
                    @php $marcados = $editar ? array_keys(array_filter(str_split($editar->dias), fn ($x) => $x === '1')) : [0, 1, 2, 3, 4, 5, 6]; @endphp
                    @foreach ($dias as $n => $d)
                        <label class="cursor-pointer"><input type="checkbox" name="dias[]" value="{{ $n }}" @checked(in_array($n - 1, $marcados)) class="peer sr-only">
                            <span class="block w-10 py-1.5 text-center rounded-lg ring-1 ring-gray-200 text-xs font-bold peer-checked:bg-indigo-600 peer-checked:text-white">{{ $d }}</span></label>
                    @endforeach
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <select name="turno" class="h-10 rounded-xl border-gray-300 text-sm">
                        @foreach (\App\Support\Panaderia::TURNOS as $k => $v)<option value="{{ $k }}" @selected(($editar->turno ?? '') === $k)>{{ $v }}</option>@endforeach
                    </select>
                    <input name="repartidor" value="{{ $editar->repartidor ?? '' }}" maxlength="80" placeholder="Repartidor" class="h-10 rounded-xl border-gray-300 text-sm uppercase">
                </div>

                <div class="flex items-center gap-2">
                    <input type="search" x-model="filtro" placeholder="Filtrar pan" class="flex-1 h-9 rounded-xl border-gray-300 text-sm">
                    <label class="flex items-center gap-1 text-xs text-gray-600"><input type="checkbox" x-model="todos" class="rounded"> Otros productos</label>
                </div>
                <div class="max-h-72 overflow-auto rounded-xl ring-1 ring-gray-100">
                    <table class="w-full text-sm">
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="p in visibles" :key="p.id">
                                <tr><td class="px-3 py-1.5" x-text="p.nombre"></td>
                                    <td class="px-3 py-1.5 w-28"><input type="number" x-model="cantidades[p.id]" step="0.01" min="0" placeholder="0" class="w-full h-8 rounded-lg border-gray-300 text-sm text-right"></td></tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <template x-for="(p, i) in lineas" :key="p.id">
                    <span><input type="hidden" :name="'lineas[' + i + '][IdProducto]'" :value="p.id"><input type="hidden" :name="'lineas[' + i + '][cantidad]'" :value="cantidades[p.id]"></span>
                </template>
                <div class="flex justify-end gap-2">
                    @if ($editar)<a href="{{ route('panaderia.reparto.fijos') }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">Cancelar</a>@endif
                    <button :disabled="!cliente || !lineas.length" class="px-5 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold disabled:opacity-50">Guardar</button>
                </div>
                <p class="text-xs text-gray-400">Cada día, en Reparto, se cargan con un clic y con el precio de la bodega.</p>
            </form>
        </section>

        <section class="bg-white rounded-2xl shadow-sm">
            <header class="flex items-center gap-3 px-5 py-4 border-b border-gray-100">
                <h2 class="flex-1 font-bold text-gray-800">Pedidos fijos ({{ $fijos->where('activo', true)->count() }})</h2>
                <a href="{{ route('panaderia.reparto') }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">← Reparto</a>
            </header>
            <ul class="divide-y divide-gray-100 text-sm">
                @forelse ($fijos as $f)
                    <li @class(['px-5 py-3', 'opacity-50' => ! $f->activo])>
                        <div class="flex items-center gap-2">
                            <span class="flex-1 font-semibold">{{ $f->clinom }}</span>
                            <a href="{{ route('panaderia.reparto.fijos', ['editar' => $f->id]) }}" class="text-xs font-semibold text-indigo-600 hover:underline">Editar</a>
                            <form method="POST" action="{{ route('panaderia.reparto.fijos.pausar', $f->id) }}">@csrf
                                <button class="text-xs font-semibold {{ $f->activo ? 'text-amber-700' : 'text-green-700' }} hover:underline">{{ $f->activo ? 'Pausar' : 'Activar' }}</button></form>
                        </div>
                        <p class="text-xs text-gray-500">{{ \App\Support\Panaderia::TURNOS[$f->turno] ?? $f->turno }} ·
                            {{ collect($dias)->filter(fn ($d, $n) => ($f->dias[$n - 1] ?? '0') === '1')->implode(' ') }}{{ $f->repartidor ? ' · '.$f->repartidor : '' }}</p>
                        <p class="text-xs text-gray-600">{{ ($detalle[$f->id] ?? collect())->map(fn ($d) => $num($d->cantidad).' '.$d->pronom)->implode(', ') }}</p>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-gray-400">Sin pedidos fijos. Arma el de cada bodega.</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>
@endsection

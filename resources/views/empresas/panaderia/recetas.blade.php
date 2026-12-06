@extends('layouts.app')
@section('title', 'Recetas por bolsa')

@section('content')
@php
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $soles = fn ($n, $d = 2) => 'S/ '.number_format((float) $n, $d);
@endphp
<div class="max-w-6xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    @if ($editar)
        <section class="bg-white rounded-2xl shadow-sm p-5" x-data="{
                lineas: @js(old('lineas') ? [] : $editar['lineas']),
                rendimiento: @js(old('rendimiento', $editar['rendimiento'])),
                q: '', resultados: [],
                async buscar() {
                    if (this.q.trim().length < 2) { this.resultados = []; return; }
                    const r = await fetch(@js(route('recetas.insumos')) + '?q=' + encodeURIComponent(this.q.trim()), { headers: { Accept: 'application/json' } });
                    this.resultados = r.ok ? await r.json() : [];
                },
                agregar(i) {
                    if (!this.lineas.some(l => l.insumo === i.insumo)) {
                        this.lineas.push({ insumo: i.insumo, nombre: i.nombre, cantidad: '', umecod: i.ume_insumo, costo: i.costo, unidades: i.unidades });
                    }
                    this.q = ''; this.resultados = [];
                },
                costo(l) {
                    const u = l.unidades.find(u => u.ume === l.umecod);
                    return (parseFloat(l.cantidad) || 0) * (u ? u.factor : 1) * (parseFloat(l.costo) || 0);
                },
                get total() { return this.lineas.reduce((s, l) => s + this.costo(l), 0) },
                get porPan() { return this.rendimiento > 0 ? this.total / this.rendimiento : 0 },
            }">
            <form method="POST" action="{{ route('panaderia.recetas.guardar') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="IdProducto" value="{{ $editar['pan'] }}">
                <div class="flex flex-wrap items-end gap-3">
                    <h1 class="flex-1 text-xl font-black text-gray-800">📜 {{ $panes->firstWhere('IdProducto', $editar['pan'])?->pronom }}</h1>
                    <label class="text-sm font-semibold text-gray-700">Se hace por
                        <select name="tanda" class="mt-1 block h-10 rounded-xl border-gray-300 text-sm">
                            @foreach (['BOLSA', 'TANDA', 'LATA', 'MASA'] as $t)
                                <option @selected(old('tanda', $editar['tanda']) === $t)>{{ $t }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm font-semibold text-gray-700">Panes que salen
                        <input type="number" name="rendimiento" x-model="rendimiento" step="0.01" min="0.01" required class="mt-1 block w-32 h-10 rounded-xl border-gray-300 text-sm">
                    </label>
                </div>

                <div class="relative" @click.outside="resultados = []">
                    <input type="search" x-model="q" @input.debounce.300ms="buscar()" @keydown.enter.prevent="resultados[0] && agregar(resultados[0])"
                           placeholder="Agregar insumo: harina, manteca, levadura…" class="w-full h-11 rounded-xl border-gray-300">
                    <ul x-show="resultados.length" x-cloak class="absolute z-10 mt-1 w-full bg-white rounded-xl shadow-lg ring-1 ring-gray-200 max-h-64 overflow-auto">
                        <template x-for="r in resultados" :key="r.insumo">
                            <li><button type="button" @click="agregar(r)" class="w-full text-left px-4 py-2 text-sm hover:bg-indigo-50" x-text="r.nombre"></button></li>
                        </template>
                    </ul>
                </div>

                <table class="w-full text-sm">
                    <thead class="text-xs text-gray-500"><tr><th class="py-2 text-left">Insumo</th><th class="py-2 text-right w-32">Cantidad</th><th class="w-24"></th><th class="py-2 text-right w-28">Costo</th><th class="w-8"></th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        <template x-for="(l, i) in lineas" :key="l.insumo">
                            <tr>
                                <td class="py-2 font-medium" x-text="l.nombre"></td>
                                <td class="py-2"><input type="number" :name="'lineas[' + i + '][cantidad]'" x-model="l.cantidad" step="0.0001" min="0.0001" required class="w-full h-9 rounded-lg border-gray-300 text-sm text-right">
                                    <input type="hidden" :name="'lineas[' + i + '][insumo]'" :value="l.insumo"></td>
                                <td class="py-2 pl-2"><select :name="'lineas[' + i + '][umecod]'" x-model="l.umecod" class="w-full h-9 rounded-lg border-gray-300 text-sm">
                                    <template x-for="u in l.unidades" :key="u.ume"><option :value="u.ume" x-text="u.nombre" :selected="u.ume === l.umecod"></option></template>
                                </select></td>
                                <td class="py-2 text-right" x-text="'S/ ' + costo(l).toFixed(2)"></td>
                                <td class="py-2 text-right"><button type="button" @click="lineas.splice(i, 1)" class="text-red-500" title="Quitar">✕</button></td>
                            </tr>
                        </template>
                        <tr x-show="!lineas.length"><td colspan="5" class="py-6 text-center text-gray-400">Agrega los insumos de una bolsa.</td></tr>
                    </tbody>
                </table>

                <div class="flex flex-wrap items-center gap-4 pt-2 border-t border-gray-100">
                    <p class="text-sm text-gray-600">Costo por bolsa <b class="text-gray-900" x-text="'S/ ' + total.toFixed(2)"></b></p>
                    <p class="text-sm text-gray-600">Costo por pan <b class="text-indigo-700" x-text="'S/ ' + porPan.toFixed(4)"></b></p>
                    <span class="flex-1"></span>
                    <a href="{{ route('panaderia.recetas') }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700">Cancelar</a>
                    <button class="px-5 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold hover:bg-indigo-700">Guardar receta</button>
                </div>
                <p class="text-xs text-gray-400">El costo sale del costo de cada insumo (de tus compras).</p>
            </form>
        </section>
    @endif

    <section class="bg-white rounded-2xl shadow-sm">
        <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <h2 class="flex-1 font-bold text-gray-800">Recetas por bolsa <span class="text-gray-400 font-normal">({{ $recetas->count() }})</span></h2>
            <form method="GET" class="flex gap-2">
                <select name="pan" required class="h-9 rounded-xl border-gray-300 text-sm max-w-60">
                    <option value="">Pan…</option>
                    @foreach ($panes as $p)<option value="{{ $p->IdProducto }}">{{ $p->pronom }}</option>@endforeach
                </select>
                <button class="px-3 h-9 rounded-xl bg-indigo-600 text-white text-sm font-semibold">Nueva receta</button>
            </form>
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr><th class="px-4 py-2 text-left">Pan</th><th class="px-4 py-2 text-right">Panes x bolsa</th><th class="px-4 py-2 text-right">Costo bolsa</th>
                        <th class="px-4 py-2 text-right">Costo x pan</th><th class="px-4 py-2 text-right">Precio</th><th class="px-4 py-2 text-right">Ganancia</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($recetas as $r)
                        <tr>
                            <td class="px-4 py-2 font-medium">{{ $r->pronom }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($r->rendimiento) }} <span class="text-xs text-gray-400">x {{ mb_strtolower($r->tanda) }}</span></td>
                            <td class="px-4 py-2 text-right">{{ $soles($r->costo_tanda) }}</td>
                            <td class="px-4 py-2 text-right font-semibold">{{ $soles($r->costo_pan, 4) }}</td>
                            <td class="px-4 py-2 text-right">{{ $soles($r->precio) }}</td>
                            <td class="px-4 py-2 text-right">
                                @if ($r->ganancia !== null)
                                    <span class="font-bold {{ $r->ganancia < 30 ? 'text-red-600' : 'text-green-600' }}">{{ $num($r->ganancia) }}%</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                <a href="{{ route('panaderia.recetas', ['pan' => $r->IdProducto]) }}" class="text-xs font-semibold text-indigo-600 hover:underline">Editar</a>
                                <form method="POST" action="{{ route('panaderia.recetas.eliminar', $r->IdProducto) }}" class="inline" onsubmit="return confirm('¿Quitar esta receta?')">
                                    @csrf @method('DELETE')
                                    <button class="ml-2 text-xs font-semibold text-red-600 hover:underline">Quitar</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-8 text-center text-gray-400">Aún no hay recetas. Elige un pan y arma su receta.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection

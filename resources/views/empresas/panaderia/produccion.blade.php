@extends('layouts.app')
@section('title', 'Producción')

@section('content')
@php
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $activas = $producciones->where('estado', 'ACTIVA');
@endphp
<div class="max-w-6xl mx-auto space-y-5" x-data="{
        recetas: @js($recetas),
        lineas: @js((object) old('lineas', [])),
        init() { this.recetas.forEach(r => { this.lineas[r.id] ??= { tandas: '', producido: '' } }) },
        fila(id) { return this.lineas[id] ?? {} },
        esperado(r) { const t = parseFloat(this.fila(r.id).tandas) || 0; return t ? Math.round(r.rendimiento * t * 100) / 100 : '' },
        get total() { return this.recetas.reduce((s, r) => s + (parseFloat(this.fila(r.id).producido) || this.esperado(r) || 0), 0) },
    }">
    @include('empresas.partials.alert')

    <div class="grid lg:grid-cols-[480px_1fr] gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm p-5">
            <h1 class="text-xl font-black text-gray-800">🥖 Registrar producción</h1>
            @if ($recetas->isEmpty())
                <p class="mt-3 text-sm text-amber-700 bg-amber-50 rounded-xl p-3">
                    Primero arma la receta de cada pan.
                    @if ($esAdmin)<a href="{{ route('panaderia.recetas') }}" class="font-bold underline">Recetas por bolsa</a>@endif
                </p>
            @else
                <form method="POST" action="{{ route('panaderia.producir') }}" class="mt-4 space-y-3">
                    @csrf
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm font-semibold text-gray-700">Fecha
                            <input type="date" name="fecha" value="{{ old('fecha', $fecha) }}" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                        </label>
                        <label class="text-sm font-semibold text-gray-700">Turno
                            <select name="turno" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                                @foreach (\App\Support\Panaderia::TURNOS as $clave => $nombre)
                                    <option value="{{ $clave }}" @selected(old('turno') === $clave)>{{ $nombre }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <table class="w-full text-sm">
                        <thead class="text-xs text-gray-500"><tr><th class="py-1 text-left">Pan</th><th class="py-1 w-24">Bolsas</th><th class="py-1 w-28">Panes que salieron</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="r in recetas" :key="r.id">
                                <tr :class="fila(r.id).tandas > 0 ? 'bg-indigo-50' : ''">
                                    <td class="py-1.5 pr-2 font-medium"><span x-text="r.nombre"></span>
                                        <span class="block text-xs text-gray-400" x-text="r.rendimiento + ' panes x ' + r.tanda.toLowerCase()"></span></td>
                                    <td class="py-1.5 px-1"><input type="number" :name="'lineas[' + r.id + '][tandas]'" x-model="fila(r.id).tandas" step="0.01" min="0" class="w-full h-10 rounded-lg border-gray-300 text-center font-bold"></td>
                                    <td class="py-1.5 pl-1"><input type="number" :name="'lineas[' + r.id + '][producido]'" x-model="fila(r.id).producido" step="0.01" min="0" :placeholder="esperado(r)" class="w-full h-10 rounded-lg border-gray-300 text-center">
                                        <span x-show="fila(r.id).producido && esperado(r) && Math.abs(fila(r.id).producido - esperado(r)) >= 1" class="block text-[11px] text-center font-bold"
                                              :class="fila(r.id).producido < esperado(r) ? 'text-red-600' : 'text-green-600'"
                                              x-text="'de ' + esperado(r)"></span></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="text-xs text-gray-500">Si no escribes los panes, se toma lo que debe salir. Total <b x-text="total.toLocaleString()"></b> panes.</p>
                    @if ($panaderos->isNotEmpty())
                        <div>
                            <p class="text-sm font-semibold text-gray-700">La hicieron</p>
                            <div class="mt-1 flex flex-wrap gap-2">
                                @foreach ($panaderos as $pa)
                                    <label class="cursor-pointer"><input type="checkbox" name="panaderos[]" value="{{ $pa->id }}" @checked(in_array($pa->id, old('panaderos', []))) class="peer sr-only">
                                        <span class="block px-3 py-1.5 rounded-xl ring-1 ring-gray-200 text-xs font-semibold peer-checked:bg-indigo-600 peer-checked:text-white">{{ $pa->nombre }}</span></label>
                                @endforeach
                            </div>
                        </div>
                    @elseif ($esAdmin)
                        <p class="text-xs text-gray-400">Agrega tus <a href="{{ route('panaderia.panaderos') }}" class="underline">panaderos</a> para pagarles por lo que producen.</p>
                    @endif
                    <input name="observacion" value="{{ old('observacion') }}" maxlength="150" placeholder="Observación (opcional)" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                    <button class="w-full h-11 rounded-xl bg-indigo-600 text-white font-bold hover:bg-indigo-700">Registrar</button>
                    <p class="text-xs text-gray-400">Saca los insumos del almacén y suma los panes.</p>
                </form>
            @endif
        </section>

        <section class="bg-white rounded-2xl shadow-sm">
            <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
                <h2 class="flex-1 font-bold text-gray-800">Producción del día</h2>
                <form method="GET"><input type="date" name="fecha" value="{{ $fecha }}" onchange="this.form.submit()" class="h-9 rounded-xl border-gray-300 text-sm"></form>
                <a href="{{ route('panaderia.cuadre', ['fecha' => $fecha]) }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Cuadre</a>
            </header>
            <div class="grid grid-cols-3 divide-x divide-gray-100 border-b border-gray-100 text-center">
                <div class="p-3"><p class="text-xs text-gray-500">Bolsas</p><p class="text-lg font-black">{{ $num($activas->sum('tandas')) }}</p></div>
                <div class="p-3"><p class="text-xs text-gray-500">Panes</p><p class="text-lg font-black">{{ $num($activas->sum('producido')) }}</p></div>
                <div class="p-3"><p class="text-xs text-gray-500">Costo insumos</p><p class="text-lg font-black">{{ $soles($activas->sum('costo_insumos')) }}</p></div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-xs">
                        <tr><th class="px-4 py-2 text-left">Turno</th><th class="px-4 py-2 text-left">Pan</th><th class="px-4 py-2 text-right">Bolsas</th>
                            <th class="px-4 py-2 text-right">Panes</th><th class="px-4 py-2 text-right">Costo x pan</th><th class="px-4 py-2"></th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($producciones as $p)
                            <tr @class(['text-gray-400 line-through' => $p->estado !== 'ACTIVA'])>
                                <td class="px-4 py-2">{{ \App\Support\Panaderia::TURNOS[$p->turno] ?? $p->turno }}</td>
                                <td class="px-4 py-2 font-medium">{{ $p->pronom }}
                                    @if (isset($hechoPor[$p->id]))<span class="block text-xs text-indigo-500">{{ $hechoPor[$p->id] }}</span>@endif
                                    @if ($p->observacion)<span class="block text-xs text-gray-400">{{ $p->observacion }}</span>@endif</td>
                                <td class="px-4 py-2 text-right">{{ $num($p->tandas) }}</td>
                                <td class="px-4 py-2 text-right">{{ $num($p->producido) }}
                                    @if (abs($p->producido - $p->esperado) >= 1)
                                        <span class="block text-xs {{ $p->producido < $p->esperado ? 'text-red-600' : 'text-green-600' }}">de {{ $num($p->esperado) }}</span>
                                    @endif</td>
                                <td class="px-4 py-2 text-right">{{ $soles($p->costo_unitario) }}</td>
                                <td class="px-4 py-2 text-right">
                                    @if ($esAdmin && $p->estado === 'ACTIVA')
                                        <form method="POST" action="{{ route('panaderia.anular', $p->id) }}" onsubmit="return confirm('¿Anular esta producción?')">
                                            @csrf
                                            <button class="text-xs font-semibold text-red-600 hover:underline">Anular</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-gray-400">Sin producción este día.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($sugerencia->isNotEmpty() || $encargos->isNotEmpty())
            <div class="lg:col-start-2 grid sm:grid-cols-2 gap-5 items-start">
                @if ($sugerencia->isNotEmpty())
                    <section class="bg-white rounded-2xl shadow-sm">
                        <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">💡 Sugerido para este día</h2>
                        <ul class="divide-y divide-gray-100 text-sm">
                            @foreach ($sugerencia as $sg)
                                <li class="flex items-center gap-2 px-5 py-2">
                                    <span class="flex-1">{{ $sg['nombre'] }}
                                        <span class="block text-xs text-gray-400">{{ $num($sg['panes']) }} panes{{ $sg['stock'] > 0 ? ' · hay '.$num($sg['stock']).' en stock' : '' }}</span></span>
                                    <b>{{ $num($sg['bolsas']) }} {{ mb_strtolower($sg['tanda']) }}{{ $sg['bolsas'] == 1 ? '' : 's' }}</b>
                                    @if ($recetas->isNotEmpty())
                                        <button type="button" @click="fila({{ $sg['id'] }}).tandas = {{ $sg['bolsas'] }}" class="text-xs font-semibold text-indigo-600 hover:underline">Usar</button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <p class="px-5 py-2 text-xs text-gray-400">Promedio de lo que salió este mismo día las últimas 4 semanas.</p>
                    </section>
                @endif
                @if ($encargos->isNotEmpty())
                    <section class="bg-white rounded-2xl shadow-sm">
                        <h2 class="px-5 py-3 border-b border-gray-100 font-bold text-gray-800">🎂 Encargos para este día</h2>
                        <ul class="divide-y divide-gray-100 text-sm">
                            @foreach ($encargos as $e)
                                <li class="px-5 py-2"><b>{{ $num($e->cantidad) }} {{ $e->pronom }}</b>{{ $e->hora ? ' · '.$e->hora : '' }}
                                    <span class="block text-xs text-gray-500">{{ $e->clinom }}{{ $e->detalle ? ' · '.$e->detalle : '' }}</span></li>
                            @endforeach
                        </ul>
                        <a href="{{ route('panaderia.encargos') }}" class="block px-5 py-2 text-xs font-semibold text-indigo-600 hover:underline">Ver encargos →</a>
                    </section>
                @endif
            </div>
        @endif
    </div>
</div>
@endsection

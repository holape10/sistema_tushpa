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
        pan: @js((int) old('IdProducto')) || '',
        tandas: @js(old('tandas', '')),
        producido: @js(old('producido', '')),
        get receta() { return this.recetas.find(r => r.id == this.pan) },
        get esperado() { return this.receta && this.tandas ? Math.round(this.receta.rendimiento * this.tandas * 100) / 100 : '' },
    }">
    @include('empresas.partials.alert')

    <div class="grid lg:grid-cols-[380px_1fr] gap-5 items-start">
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
                    <label class="block text-sm font-semibold text-gray-700">Pan
                        <select name="IdProducto" x-model="pan" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                            <option value="">Elige…</option>
                            <template x-for="r in recetas" :key="r.id"><option :value="r.id" x-text="r.nombre" :selected="r.id == pan"></option></template>
                        </select>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm font-semibold text-gray-700"><span x-text="receta ? receta.tanda.charAt(0) + receta.tanda.slice(1).toLowerCase() + 's' : 'Bolsas'"></span>
                            <input type="number" name="tandas" x-model="tandas" step="0.01" min="0.01" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                        </label>
                        <label class="text-sm font-semibold text-gray-700">Panes que salieron
                            <input type="number" name="producido" x-model="producido" step="0.01" min="0.01" :placeholder="esperado" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                        </label>
                    </div>
                    <p class="text-xs text-gray-500" x-show="receta">
                        Deberían salir <b x-text="esperado || 0"></b> panes
                        <template x-if="producido && esperado && Math.abs(producido - esperado) >= 1">
                            <span :class="producido < esperado ? 'text-red-600' : 'text-green-600'" class="font-bold"
                                  x-text="'(' + (producido - esperado > 0 ? '+' : '') + Math.round((producido - esperado) * 100) / 100 + ')'"></span>
                        </template>
                    </p>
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
                                        <button type="button" @click="pan = {{ $sg['id'] }}; tandas = {{ $sg['bolsas'] }}; producido = ''" class="text-xs font-semibold text-indigo-600 hover:underline">Usar</button>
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

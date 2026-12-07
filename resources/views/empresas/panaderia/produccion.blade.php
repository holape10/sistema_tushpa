@extends('layouts.app')
@section('title', 'Producción')

@section('content')
@php
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $activas = $producciones->where('estado', 'ACTIVA');
@endphp
<div class="max-w-6xl mx-auto space-y-5" x-data="{
        panes: @js($panes),
        cantidades: @js((object) old('panes', [])),
        nuevo: false,
        get total() { return Object.values(this.cantidades).reduce((s, n) => s + (parseFloat(n) || 0), 0) },
        get costo() { return this.panes.reduce((s, p) => s + p.costo * (parseFloat(this.cantidades[p.id]) || 0), 0) },
        sugerir() { this.panes.forEach(p => { if (p.sugerido > 0) this.cantidades[p.id] = p.sugerido }) },
    }">
    @include('empresas.partials.alert')

    <div class="flex flex-wrap items-center gap-2">
        <h1 class="flex-1 text-xl font-black text-gray-800">🥖 Producción</h1>
        <form method="GET"><input type="date" name="fecha" value="{{ $fecha }}" onchange="this.form.submit()" class="h-9 rounded-xl border-gray-300 text-sm"></form>
        <a href="{{ route('panaderia.cuadre', ['fecha' => $fecha]) }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Cuadre</a>
        @if ($esAdmin)
            <a href="{{ route('panaderia.recetas') }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Recetas</a>
            <button type="button" @click="nuevo = !nuevo" class="px-3 h-9 rounded-xl bg-amber-500 text-white text-sm font-bold hover:bg-amber-600">+ Pan nuevo</button>
        @endif
    </div>

    @if ($esAdmin)
        <form x-show="nuevo" x-cloak method="POST" action="{{ route('panaderia.pan.nuevo') }}" class="flex flex-wrap items-end gap-2 bg-amber-50 rounded-2xl p-4">
            @csrf
            <label class="flex-1 min-w-48 text-xs font-semibold text-gray-600">Nombre
                <input name="nombre" required maxlength="150" placeholder="Pan francés, cachito, chancay…" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="w-28 text-xs font-semibold text-gray-600">Precio S/
                <input type="number" name="precio" required step="0.01" min="0" placeholder="0.20" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <button class="px-4 h-10 rounded-xl bg-amber-600 text-white text-sm font-bold">Agregar</button>
        </form>
    @endif

    <div class="grid lg:grid-cols-[1fr_340px] gap-5 items-start">
        <form method="POST" action="{{ route('panaderia.producir') }}" class="bg-white rounded-2xl shadow-sm">
            @csrf
            <input type="hidden" name="fecha" value="{{ $fecha }}">
            <header class="flex flex-wrap items-center gap-2 px-5 py-4 border-b border-gray-100">
                <p class="flex-1 font-bold text-gray-800">¿Cuánto salió?</p>
                <div class="inline-flex rounded-xl bg-gray-100 p-1">
                    @foreach (\App\Support\Panaderia::TURNOS as $clave => $nombre)
                        <label class="cursor-pointer"><input type="radio" name="turno" value="{{ $clave }}" @checked(old('turno', $turno) === $clave) class="peer sr-only">
                            <span class="block px-3 py-1.5 rounded-lg text-xs font-bold text-gray-500 peer-checked:bg-white peer-checked:text-indigo-700 peer-checked:shadow">{{ $nombre }}</span></label>
                    @endforeach
                </div>
            </header>

            @if ($panes->isEmpty())
                <p class="px-5 py-10 text-center text-gray-400">Agrega tus panes con <b>+ Pan nuevo</b>.</p>
            @else
                <div class="p-4 grid grid-cols-2 sm:grid-cols-3 gap-3">
                    <template x-for="p in panes" :key="p.id">
                        <label class="block rounded-2xl ring-1 p-3 cursor-text" :class="cantidades[p.id] > 0 ? 'ring-indigo-400 bg-indigo-50' : 'ring-gray-200'">
                            <span class="block font-bold text-sm text-gray-800 truncate" x-text="p.nombre"></span>
                            <span class="block text-xs text-gray-400">
                                <span x-text="'S/ ' + p.precio.toFixed(2)"></span><span x-show="p.stock > 0" x-text="' · hay ' + p.stock"></span>
                            </span>
                            <input type="number" :name="'panes[' + p.id + ']'" x-model="cantidades[p.id]" min="0" step="1" inputmode="numeric"
                                   :placeholder="p.sugerido > 0 ? 'Sug. ' + p.sugerido : '0'"
                                   class="mt-2 w-full h-12 rounded-xl border-gray-300 text-xl font-black text-center">
                            @if ($esAdmin)
                                <a x-show="!p.receta" :href="@js(route('panaderia.recetas')) + '?pan=' + p.id" class="mt-1 block text-[11px] font-semibold text-amber-600 hover:underline">Sin receta: no descuenta insumos</a>
                            @endif
                        </label>
                    </template>
                </div>

                @if ($panaderos->isNotEmpty())
                    <div class="px-5 pb-3">
                        <p class="text-xs font-semibold text-gray-500">Lo hicieron</p>
                        <div class="mt-1 flex flex-wrap gap-2">
                            @foreach ($panaderos as $pa)
                                <label class="cursor-pointer"><input type="checkbox" name="panaderos[]" value="{{ $pa->id }}" @checked(in_array($pa->id, old('panaderos', []))) class="peer sr-only">
                                    <span class="block px-3 py-1.5 rounded-xl ring-1 ring-gray-200 text-xs font-semibold peer-checked:bg-indigo-600 peer-checked:text-white">{{ $pa->nombre }}</span></label>
                            @endforeach
                        </div>
                    </div>
                @endif

                <footer class="sticky bottom-0 flex flex-wrap items-center gap-3 px-5 py-3 border-t border-gray-100 bg-white rounded-b-2xl">
                    <p class="flex-1 text-sm text-gray-600"><b class="text-lg text-gray-900" x-text="total.toLocaleString()"></b> panes
                        @if ($esAdmin)<span class="text-xs" x-show="costo > 0" x-text="' · insumos S/ ' + costo.toFixed(2)"></span>@endif</p>
                    <button type="button" x-show="panes.some(p => p.sugerido > 0)" @click="sugerir()" class="px-3 h-10 rounded-xl bg-gray-100 text-xs font-semibold text-gray-700">Poner lo sugerido</button>
                    <button :disabled="total <= 0" class="px-6 h-11 rounded-xl bg-indigo-600 text-white font-bold hover:bg-indigo-700 disabled:opacity-40">Guardar</button>
                </footer>
            @endif
        </form>

        <div class="space-y-5">
            <section class="bg-white rounded-2xl shadow-sm">
                <header class="flex items-center px-5 py-3 border-b border-gray-100">
                    <h2 class="flex-1 font-bold text-gray-800">{{ $fecha === now()->toDateString() ? 'Hoy' : \Carbon\Carbon::parse($fecha)->format('d/m/Y') }}</h2>
                    <span class="text-sm font-black">{{ $num($activas->sum('producido')) }} panes</span>
                </header>
                <ul class="divide-y divide-gray-100 text-sm">
                    @forelse ($producciones as $p)
                        <li @class(['flex items-center gap-2 px-5 py-2', 'text-gray-400 line-through' => $p->estado !== 'ACTIVA'])>
                            <span class="flex-1 min-w-0">{{ $p->pronom }}
                                <span class="block text-xs text-gray-400">{{ \App\Support\Panaderia::TURNOS[$p->turno] ?? $p->turno }}{{ isset($hechoPor[$p->id]) ? ' · '.$hechoPor[$p->id] : '' }}</span></span>
                            <b>{{ $num($p->producido) }}</b>
                            @if ($esAdmin && $p->estado === 'ACTIVA')
                                <form method="POST" action="{{ route('panaderia.anular', $p->id) }}" onsubmit="return confirm('¿Anular?')">@csrf
                                    <button class="text-red-500 text-xs" title="Anular">✕</button></form>
                            @endif
                        </li>
                    @empty
                        <li class="px-5 py-6 text-center text-gray-400">Nada todavía.</li>
                    @endforelse
                </ul>
                @if ($esAdmin && $activas->sum('costo_insumos') > 0)
                    <p class="px-5 py-2 text-xs text-gray-500 border-t border-gray-100">Insumos usados: <b>{{ $soles($activas->sum('costo_insumos')) }}</b></p>
                @endif
            </section>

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
    </div>
</div>
@endsection

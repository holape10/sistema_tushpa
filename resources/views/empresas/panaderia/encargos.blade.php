@extends('layouts.app')
@section('title', 'Encargos y tortas')

@section('content')
@php
    use App\Support\PanaderiaEncargos;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $colores = ['PENDIENTE' => 'bg-amber-100 text-amber-800', 'LISTO' => 'bg-sky-100 text-sky-800', 'ENTREGADO' => 'bg-green-100 text-green-800', 'ANULADO' => 'bg-gray-100 text-gray-500'];
    $hoy = now()->toDateString();
@endphp
<div class="max-w-6xl mx-auto space-y-5" x-data="{ cobrar: null }">
    @include('empresas.partials.alert')

    <div class="grid lg:grid-cols-[380px_1fr] gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm p-5" x-data="{
                productos: @js($productos->map(fn ($p) => ['id' => $p->IdProducto, 'nombre' => $p->pronom, 'precio' => (float) $p->propun])->values()),
                producto: @js((int) old('IdProducto')) || '', precio: @js(old('precio', '')), cantidad: @js(old('cantidad', 1)), adelanto: @js(old('adelanto', '')),
                elegir() { const p = this.productos.find(x => x.id == this.producto); if (p && !this.precio) this.precio = p.precio },
                get total() { return (parseFloat(this.cantidad) || 0) * (parseFloat(this.precio) || 0) },
            }">
            <h1 class="text-xl font-black text-gray-800">🎂 Nuevo encargo</h1>
            <form method="POST" action="{{ route('panaderia.encargos.crear') }}" class="mt-4 space-y-3">
                @csrf
                <div class="grid grid-cols-[1fr_2fr] gap-2">
                    <input name="clinum" value="{{ old('clinum') }}" required maxlength="11" placeholder="DNI o RUC" class="h-10 rounded-xl border-gray-300 text-sm">
                    <input name="clinom" value="{{ old('clinom') }}" required maxlength="200" placeholder="Nombre del cliente" class="h-10 rounded-xl border-gray-300 text-sm uppercase">
                </div>
                <input name="telefono" value="{{ old('telefono') }}" maxlength="20" placeholder="Celular (para avisarle)" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                <select name="IdProducto" x-model="producto" @change="precio = ''; elegir()" required class="w-full h-10 rounded-xl border-gray-300 text-sm">
                    <option value="">¿Qué encarga? (torta, bocaditos…)</option>
                    <template x-for="p in productos" :key="p.id"><option :value="p.id" x-text="p.nombre" :selected="p.id == producto"></option></template>
                </select>
                <div class="grid grid-cols-2 gap-2">
                    <label class="text-xs font-semibold text-gray-600">Cantidad<input type="number" name="cantidad" x-model="cantidad" step="0.01" min="0.01" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
                    <label class="text-xs font-semibold text-gray-600">Precio S/<input type="number" name="precio" x-model="precio" step="0.01" min="0.01" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
                </div>
                <textarea name="detalle" maxlength="300" rows="2" placeholder="Sabor, tamaño, dedicatoria…" class="w-full rounded-xl border-gray-300 text-sm">{{ old('detalle') }}</textarea>
                <div class="grid grid-cols-2 gap-2">
                    <label class="text-xs font-semibold text-gray-600">Entrega<input type="date" name="fecha_entrega" value="{{ old('fecha_entrega', now()->addDay()->toDateString()) }}" min="{{ $hoy }}" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
                    <label class="text-xs font-semibold text-gray-600">Hora<input type="time" name="hora" value="{{ old('hora') }}" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
                </div>
                <div class="grid grid-cols-3 gap-2 items-end">
                    <label class="text-xs font-semibold text-gray-600">Adelanto S/<input type="number" name="adelanto" x-model="adelanto" step="0.01" min="0" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
                    <select name="id_med_pag" class="h-10 rounded-xl border-gray-300 text-sm">
                        @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                    </select>
                    <select name="tdocod" class="h-10 rounded-xl border-gray-300 text-sm"><option value="03">Boleta</option><option value="01" @selected(old('tdocod') === '01')>Factura</option></select>
                </div>
                <div class="flex items-center gap-3">
                    <p class="flex-1 text-sm text-gray-600">Total <b x-text="'S/ ' + total.toFixed(2)"></b> · Saldo <b class="text-red-600" x-text="'S/ ' + Math.max(total - (parseFloat(adelanto) || 0), 0).toFixed(2)"></b></p>
                    <button class="px-5 h-11 rounded-xl bg-pink-600 text-white font-bold hover:bg-pink-700">Registrar</button>
                </div>
                <p class="text-xs text-gray-400">Sale la boleta; el saldo se cobra al entregar.</p>
            </form>
        </section>

        <section class="bg-white rounded-2xl shadow-sm">
            <header class="flex flex-wrap items-center gap-2 px-5 py-4 border-b border-gray-100">
                <h2 class="flex-1 font-bold text-gray-800">Encargos</h2>
                @foreach (['pendientes' => 'Pendientes', 'entregados' => 'Entregados', 'todos' => 'Todos'] as $k => $v)
                    <a href="{{ route('panaderia.encargos', ['ver' => $k]) }}" class="px-3 h-8 inline-flex items-center rounded-lg text-xs font-semibold {{ $filtro === $k ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-600' }}">{{ $v }}</a>
                @endforeach
            </header>
            <ul class="divide-y divide-gray-100">
                @forelse ($encargos as $e)
                    <li class="px-5 py-3 text-sm space-y-2">
                        <div class="flex flex-wrap items-start gap-2">
                            <div class="flex-1 min-w-0">
                                <p class="font-bold">N° {{ $e->numero }} · {{ $num($e->cantidad) }} {{ $e->pronom }}</p>
                                <p class="text-xs text-gray-500">{{ $e->clinom }}{{ $e->telefono ? ' · '.$e->telefono : '' }}{{ $e->comprobante ? ' · '.$e->comprobante : '' }}</p>
                                @if ($e->detalle)<p class="text-xs text-gray-700 italic">{{ $e->detalle }}</p>@endif
                            </div>
                            <div class="text-right">
                                <p class="font-bold {{ $e->fecha_entrega < $hoy && in_array($e->situacion, ['PENDIENTE', 'LISTO']) ? 'text-red-600' : ($e->fecha_entrega === $hoy ? 'text-pink-600' : '') }}">
                                    {{ $e->fecha_entrega === $hoy ? 'Hoy' : \Carbon\Carbon::parse($e->fecha_entrega)->format('d/m') }}{{ $e->hora ? ' '.$e->hora : '' }}</p>
                                <span class="px-2 py-0.5 rounded-full text-xs font-bold {{ $colores[$e->situacion] ?? '' }}">{{ PanaderiaEncargos::ESTADOS[$e->situacion] ?? $e->situacion }}</span>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-xs text-gray-600">Total {{ $soles($e->total) }} · Pagó {{ $soles($e->pagado) }}</span>
                            @if ($e->saldo > 0.009)<span class="text-xs font-bold text-red-600">Debe {{ $soles($e->saldo) }}</span>@endif
                            <span class="flex-1"></span>
                            @if (in_array($e->situacion, ['PENDIENTE', 'LISTO']))
                                @if ($e->saldo > 0.009)
                                    <button type="button" @click="cobrar = { id: {{ $e->id }}, numero: {{ $e->numero }}, saldo: {{ $e->saldo }} }" class="px-3 py-1 rounded-lg bg-green-600 text-white text-xs font-bold">Cobrar</button>
                                @endif
                                @if ($e->situacion === 'PENDIENTE')
                                    <form method="POST" action="{{ route('panaderia.encargos.estado', $e->id) }}">@csrf <input type="hidden" name="estado" value="LISTO">
                                        <button class="px-3 py-1 rounded-lg bg-sky-100 text-sky-800 text-xs font-bold">Está listo</button></form>
                                @endif
                                @if ($e->telefono)
                                    <a href="{{ route('panaderia.encargos.whatsapp', $e->id) }}" target="_blank" rel="noopener" class="px-3 py-1 rounded-lg bg-green-50 text-green-700 text-xs font-bold">💬 Avisar</a>
                                @endif
                                <form method="POST" action="{{ route('panaderia.encargos.estado', $e->id) }}" onsubmit="return confirm('¿Entregar el encargo?')">@csrf <input type="hidden" name="estado" value="ENTREGADO">
                                    <button class="px-3 py-1 rounded-lg bg-indigo-600 text-white text-xs font-bold">Entregar</button></form>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="px-5 py-8 text-center text-gray-400">Sin encargos.</li>
                @endforelse
            </ul>
            <p class="px-5 py-3 text-xs text-gray-400">Para anular un encargo, anula su venta en Ventas.</p>
        </section>
    </div>

    <div x-show="cobrar" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="cobrar = null">
        <form method="POST" :action="cobrar ? @js(url('/panaderia/encargos')) + '/' + cobrar.id + '/cobrar' : '#'" class="w-full max-w-sm bg-white rounded-2xl shadow-xl p-5 space-y-3" @click.outside="cobrar = null">
            @csrf
            <template x-if="cobrar">
                <div class="space-y-3">
                    <h3 class="text-lg font-bold" x-text="'Cobrar encargo N° ' + cobrar.numero"></h3>
                    <input type="number" name="monto" :value="Number(cobrar.saldo).toFixed(2)" step="0.01" min="0.01" required class="w-full h-11 rounded-xl border-gray-300 text-lg font-bold">
                    <select name="id_med_pag" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                        @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                    </select>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="cobrar = null" class="px-4 h-10 rounded-xl bg-gray-100 text-sm font-semibold">Cancelar</button>
                        <button class="px-5 h-10 rounded-xl bg-green-600 text-white text-sm font-bold">Cobrar</button>
                    </div>
                </div>
            </template>
        </form>
    </div>
</div>
@endsection

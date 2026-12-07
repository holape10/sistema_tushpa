@extends('layouts.app')
@section('title', 'Panaderos y pagos')

@section('content')
@php
    use App\Support\PanaderiaPagos;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $fecha = fn ($f) => \Carbon\Carbon::parse($f)->format('d/m/Y');
@endphp
<div class="max-w-6xl mx-auto space-y-5" x-data="{ editar: null, mov: null }">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm">
        <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <h1 class="flex-1 text-xl font-black text-gray-800">👨‍🍳 Panaderos</h1>
            <button type="button" @click="editar = { id: null, nombre: '', documento: '', telefono: '', cargo: 'MAESTRO', forma_pago: 'CIENTO', tarifa: '', activo: true }"
                    class="px-4 h-9 rounded-xl bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700">Nuevo panadero</button>
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr><th class="px-4 py-2 text-left">Panadero</th><th class="px-4 py-2 text-left">Cobra</th><th class="px-4 py-2 text-left">Trabajado sin pagar</th>
                        <th class="px-4 py-2 text-right">Por pagar</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($panaderos as $p)
                        @php $c = $p->pendiente; @endphp
                        <tr @class(['opacity-50' => ! $p->activo])>
                            <td class="px-4 py-2"><span class="font-semibold">{{ $p->nombre }}</span>
                                <span class="block text-xs text-gray-400">{{ PanaderiaPagos::CARGOS[$p->cargo] ?? $p->cargo }}{{ $p->activo ? '' : ' · inactivo' }}</span></td>
                            <td class="px-4 py-2">{{ $soles($p->tarifa) }} <span class="text-xs text-gray-500">{{ PanaderiaPagos::FORMAS[$p->forma_pago][1] }}</span></td>
                            <td class="px-4 py-2 text-xs text-gray-600">
                                @if ($c)
                                    desde {{ $fecha($p->desde) }} · {{ $c['detalle'] }}
                                    @if ($c['adelantos'] > 0)<span class="text-red-600">· adelantos {{ $soles($c['adelantos']) }}</span>@endif
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right font-bold">{{ $c ? $soles($c['total']) : '—' }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                <button type="button" @click="mov = { id: {{ $p->id }}, nombre: @js($p->nombre), tipo: 'ADELANTO' }" class="text-xs font-semibold text-amber-700 hover:underline">Adelanto / bono</button>
                                <button type="button" @click="editar = @js(['id' => $p->id, 'nombre' => $p->nombre, 'documento' => $p->documento, 'telefono' => $p->telefono, 'cargo' => $p->cargo, 'forma_pago' => $p->forma_pago, 'tarifa' => (float) $p->tarifa, 'activo' => (bool) $p->activo])"
                                        class="ml-2 text-xs font-semibold text-gray-600 hover:underline">Editar</button>
                                <a href="{{ route('panaderia.panaderos.pagar', $p->id) }}" class="ml-2 px-3 py-1 rounded-lg bg-green-600 text-white text-xs font-bold hover:bg-green-700">Pagar</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-400">Agrega a tus panaderos y cómo les pagas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="px-5 py-3 text-xs text-gray-400">Lo trabajado sale de la producción donde se marcó al panadero.</p>
    </section>

    <div class="grid lg:grid-cols-2 gap-5 items-start">
        <section class="bg-white rounded-2xl shadow-sm">
            <h2 class="px-5 py-4 border-b border-gray-100 font-bold text-gray-800">Adelantos, bonos y descuentos sin pagar</h2>
            <ul class="divide-y divide-gray-100 text-sm">
                @forelse ($movimientos as $m)
                    <li class="flex items-center gap-3 px-5 py-2">
                        <span class="w-20 text-xs font-bold {{ $m->tipo === 'BONO' ? 'text-green-600' : 'text-red-600' }}">{{ PanaderiaPagos::MOVIMIENTOS[$m->tipo] }}</span>
                        <span class="flex-1">{{ $m->nombre }} <span class="text-xs text-gray-400">{{ $fecha($m->fecha) }} {{ $m->nota }}</span></span>
                        <span class="font-semibold">{{ $soles($m->monto) }}</span>
                        <form method="POST" action="{{ route('panaderia.panaderos.movimiento.anular', $m->id) }}" onsubmit="return confirm('¿Anular?')">
                            @csrf <button class="text-xs text-red-600 hover:underline">Anular</button>
                        </form>
                    </li>
                @empty
                    <li class="px-5 py-6 text-center text-gray-400">Nada pendiente.</li>
                @endforelse
            </ul>
        </section>

        <section class="bg-white rounded-2xl shadow-sm">
            <h2 class="px-5 py-4 border-b border-gray-100 font-bold text-gray-800">Últimos pagos</h2>
            <ul class="divide-y divide-gray-100 text-sm">
                @forelse ($pagos as $g)
                    <li @class(['flex items-center gap-3 px-5 py-2', 'line-through text-gray-400' => $g->estado !== 'ACTIVO'])>
                        <span class="flex-1">{{ $g->nombre }} <span class="text-xs text-gray-400">{{ $fecha($g->desde) }} al {{ $fecha($g->hasta) }}</span></span>
                        <span class="font-semibold">{{ $soles($g->total) }}</span>
                        <a href="{{ route('panaderia.pagos.ver', $g->id) }}" class="text-xs font-semibold text-indigo-600 hover:underline">Ver</a>
                    </li>
                @empty
                    <li class="px-5 py-6 text-center text-gray-400">Aún no hay pagos.</li>
                @endforelse
            </ul>
        </section>
    </div>

    {{-- Panadero nuevo o editado --}}
    <div x-show="editar" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="editar = null">
        <form method="POST" :action="editar && editar.id ? @js(url('/panaderia/panaderos')) + '/' + editar.id : @js(route('panaderia.panaderos.guardar'))"
              class="w-full max-w-md bg-white rounded-2xl shadow-xl p-5 space-y-3" @click.outside="editar = null">
            @csrf
            <template x-if="editar">
                <div class="space-y-3">
                    <h3 class="text-lg font-bold" x-text="editar.id ? 'Editar panadero' : 'Nuevo panadero'"></h3>
                    <input name="nombre" x-model="editar.nombre" required maxlength="120" placeholder="Nombre" class="w-full h-10 rounded-xl border-gray-300 text-sm uppercase">
                    <div class="grid grid-cols-2 gap-3">
                        <input name="documento" x-model="editar.documento" maxlength="15" placeholder="DNI (opcional)" class="h-10 rounded-xl border-gray-300 text-sm">
                        <input name="telefono" x-model="editar.telefono" maxlength="20" placeholder="Celular (opcional)" class="h-10 rounded-xl border-gray-300 text-sm">
                    </div>
                    <label class="block text-sm font-semibold text-gray-700">Cargo
                        <select name="cargo" x-model="editar.cargo" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                            @foreach (PanaderiaPagos::CARGOS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                        </select>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm font-semibold text-gray-700">Cómo cobra
                            <select name="forma_pago" x-model="editar.forma_pago" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                                @foreach (PanaderiaPagos::FORMAS as $k => [$v])<option value="{{ $k }}">{{ $v }}</option>@endforeach
                            </select>
                        </label>
                        <label class="text-sm font-semibold text-gray-700">Monto S/
                            <input type="number" name="tarifa" x-model="editar.tarifa" step="0.01" min="0" required class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">
                        </label>
                    </div>
                    <label x-show="editar.id" class="flex items-center gap-2 text-sm"><input type="checkbox" name="activo" value="1" x-model="editar.activo" class="rounded"> Activo</label>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="editar = null" class="px-4 h-10 rounded-xl bg-gray-100 text-sm font-semibold">Cancelar</button>
                        <button class="px-5 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold">Guardar</button>
                    </div>
                </div>
            </template>
        </form>
    </div>

    {{-- Adelanto, bono o descuento --}}
    <div x-show="mov" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="mov = null">
        <form method="POST" :action="mov ? @js(url('/panaderia/panaderos')) + '/' + mov.id + '/movimiento' : '#'"
              class="w-full max-w-sm bg-white rounded-2xl shadow-xl p-5 space-y-3" @click.outside="mov = null">
            @csrf
            <template x-if="mov">
                <div class="space-y-3">
                    <h3 class="text-lg font-bold" x-text="mov.nombre"></h3>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (PanaderiaPagos::MOVIMIENTOS as $k => $v)
                            <label class="cursor-pointer"><input type="radio" name="tipo" value="{{ $k }}" x-model="mov.tipo" class="peer sr-only">
                                <span class="block text-center py-2 rounded-xl ring-1 ring-gray-200 text-sm font-semibold peer-checked:bg-indigo-600 peer-checked:text-white">{{ $v }}</span></label>
                        @endforeach
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <input type="number" name="monto" step="0.01" min="0.01" required placeholder="Monto S/" class="h-10 rounded-xl border-gray-300 text-sm">
                        <input type="date" name="fecha" value="{{ now()->toDateString() }}" required class="h-10 rounded-xl border-gray-300 text-sm">
                    </div>
                    <select name="id_med_pag" x-show="mov.tipo === 'ADELANTO'" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                        @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                    </select>
                    <input name="nota" maxlength="150" placeholder="Nota (opcional)" class="w-full h-10 rounded-xl border-gray-300 text-sm">
                    <p class="text-xs text-gray-400" x-show="mov.tipo === 'ADELANTO'">Se registra como gasto; en efectivo sale de tu caja.</p>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="mov = null" class="px-4 h-10 rounded-xl bg-gray-100 text-sm font-semibold">Cancelar</button>
                        <button class="px-5 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold">Registrar</button>
                    </div>
                </div>
            </template>
        </form>
    </div>
</div>
@endsection

@extends('layouts.app')
@section('title', 'Consumo de trabajadores')
@section('content')
    @include('empresas.partials.alert')
    @php
        $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
        $total = $trabajadores->sum('pendiente');
    @endphp

    <div class="max-w-5xl space-y-4" x-data="{ pago: null }">
        <form class="bg-white rounded-2xl shadow-sm p-4 flex flex-wrap items-end gap-3">
            <label class="text-xs font-semibold text-gray-600">Consumido hasta
                <input type="date" name="hasta" value="{{ $hasta }}" onchange="this.form.submit()" class="block mt-1 h-10 rounded-xl border-gray-300 text-sm"></label>
            <div class="mr-auto"><p class="text-xs text-gray-500">Por descontar</p><p class="text-2xl font-black text-rose-600">{{ $soles($total) }}</p></div>
            <a href="{{ route('usuarios.index') }}" class="h-10 px-4 flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700">← Usuarios</a>
        </form>

        <div class="bg-white rounded-2xl shadow-sm divide-y">
            @forelse ($trabajadores as $t)
                <div class="p-4 flex flex-wrap items-center gap-x-6 gap-y-2">
                    <div class="flex-1 min-w-52">
                        <p class="font-bold text-gray-800 uppercase">{{ $t->nombre }}</p>
                        <p class="text-xs text-gray-500">DNI {{ $t->documento }} · {{ $t->limite ? 'Límite '.$soles($t->limite).' · le queda '.$soles($t->disponible) : ($t->limite === null ? 'Sin límite' : 'Sin crédito') }}</p>
                        @if ($t->limite)
                            <div class="mt-1.5 h-1.5 w-full max-w-64 rounded-full bg-gray-100 overflow-hidden">
                                <div class="h-full {{ $t->deuda >= $t->limite ? 'bg-rose-500' : 'bg-amber-400' }}" style="width: {{ min(100, round($t->deuda / $t->limite * 100)) }}%"></div>
                            </div>
                        @endif
                    </div>
                    <div class="text-right">
                        <p class="text-lg font-black {{ $t->pendiente > 0 ? 'text-rose-600' : 'text-gray-400' }}">{{ $soles($t->pendiente) }}</p>
                        <p class="text-xs text-gray-500">{{ $t->ventas }} {{ $t->ventas === 1 ? 'consumo' : 'consumos' }}</p>
                    </div>
                    @if ($t->pendiente > 0)
                        <div class="flex gap-2">
                            <a href="{{ route('usuarios.consumos.detalle', [$t->emp_id, 'hasta' => $hasta]) }}" target="_blank" class="h-10 px-4 flex items-center rounded-xl bg-indigo-50 text-indigo-700 text-sm font-semibold">Ver detalle</a>
                            <button type="button" @click="pago = @js(['id' => $t->emp_id, 'nombre' => $t->nombre, 'debe' => $t->pendiente, 'monto' => number_format($t->pendiente, 2, '.', '')])"
                                class="h-10 px-4 rounded-xl bg-green-600 text-white text-sm font-bold">Descontar</button>
                        </div>
                    @endif
                </div>
            @empty
                <div class="p-10 text-center text-gray-500">
                    <p class="font-semibold">Nadie tiene consumos pendientes.</p>
                    <p class="text-sm mt-1">Ponle su <b>límite de crédito</b> en Usuarios › Editar y véndele al CRÉDITO con su DNI o su nombre.</p>
                </div>
            @endforelse
        </div>

        @if ($descuentos->isNotEmpty())
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <h2 class="font-bold text-gray-700 mb-2">Descuentos hechos</h2>
                <div class="divide-y text-sm">
                    @foreach ($descuentos as $d)
                        <div class="py-2 flex items-center gap-3 {{ $d->estado === 'ANULADO' ? 'text-gray-400 line-through' : '' }}">
                            <span class="w-20 text-gray-500">{{ \Carbon\Carbon::parse($d->fecha)->format('d/m/Y') }}</span>
                            <span class="flex-1 min-w-0 truncate uppercase">{{ \App\Support\ConsumoTrabajadores::nombre($d) ?: $d->documento }}</span>
                            <span class="text-xs text-gray-500">{{ $d->planilla_id ? 'Planilla '.substr((string) $d->periodo, 4, 2).'/'.substr((string) $d->periodo, 0, 4) : 'A mano' }}</span>
                            <b class="w-24 text-right">{{ $soles($d->monto) }}</b>
                            <span class="w-14 text-right">
                                @if (! $d->planilla_id && $d->estado === 'REGISTRADO')
                                    <form method="POST" action="{{ route('usuarios.consumos.anular', $d->id) }}" onsubmit="return confirm('¿Anular este descuento? Su consumo vuelve a quedar pendiente.')">@csrf
                                        <button class="text-rose-600 font-semibold">Anular</button></form>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div x-show="pago" x-cloak class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4" @click.self="pago = null" @keydown.escape.window="pago = null">
            <template x-if="pago">
                <form method="POST" :action="@js(url('/usuarios/consumos')) + '/' + pago.id + '/descontar'" class="bg-white rounded-2xl shadow-xl w-full max-w-sm p-5 space-y-3"
                    @submit="$el.querySelector('[data-enviar]').disabled = true">
                    @csrf
                    <input type="hidden" name="hasta" value="{{ $hasta }}">
                    <div><h3 class="font-black text-gray-800">Descontar de su pago</h3><p class="text-sm text-gray-500 uppercase" x-text="pago.nombre"></p></div>
                    <label class="block text-sm font-semibold text-gray-600">Monto S/
                        <input type="number" step="0.01" min="0.01" :max="pago.debe" name="monto" x-model="pago.monto" required class="block w-full mt-1 h-12 rounded-xl border-gray-300 text-lg font-bold"></label>
                    <label class="block text-sm font-semibold text-gray-600">Fecha de pago
                        <input type="date" name="fecha" value="{{ now()->toDateString() }}" required class="block w-full mt-1 h-11 rounded-xl border-gray-300"></label>
                    <p class="text-xs text-gray-500">No entra dinero a la caja: solo baja su deuda. Si cierras su pago en Planilla, ahí se descuenta solo.</p>
                    <div class="flex gap-2">
                        <button type="button" @click="pago = null" class="flex-1 h-11 rounded-xl bg-gray-100 font-semibold">Cancelar</button>
                        <button data-enviar class="flex-1 h-11 rounded-xl bg-green-600 text-white font-bold disabled:opacity-50">Descontar</button>
                    </div>
                </form>
            </template>
        </div>
    </div>
@endsection

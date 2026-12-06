@extends('layouts.app')
@section('title', 'Pagar a '.$panadero->nombre)

@section('content')
@php
    use App\Support\PanaderiaPagos;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $c = $calculo;
@endphp
<div class="max-w-3xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm p-5 space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex-1">
                <a href="{{ route('panaderia.panaderos') }}" class="text-xs text-indigo-600 hover:underline">← Panaderos</a>
                <h1 class="text-xl font-black text-gray-800">Pagar a {{ $panadero->nombre }}</h1>
                <p class="text-sm text-gray-500">{{ PanaderiaPagos::FORMAS[$panadero->forma_pago][0] }}: {{ $soles($panadero->tarifa) }} {{ PanaderiaPagos::FORMAS[$panadero->forma_pago][1] }}</p>
            </div>
            <form method="GET" class="flex items-end gap-2">
                <label class="text-xs font-semibold text-gray-600">Desde<input type="date" name="desde" value="{{ $desde }}" class="mt-1 block h-9 rounded-xl border-gray-300 text-sm"></label>
                <label class="text-xs font-semibold text-gray-600">Hasta<input type="date" name="hasta" value="{{ $hasta }}" class="mt-1 block h-9 rounded-xl border-gray-300 text-sm"></label>
                <button class="px-3 h-9 rounded-xl bg-gray-100 text-sm font-semibold">Ver</button>
            </form>
        </div>

        @if ($trabajo->isNotEmpty())
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-500 bg-gray-50"><tr><th class="px-3 py-2 text-left">Fecha</th><th class="px-3 py-2 text-left">Turno</th><th class="px-3 py-2 text-left">Pan</th>
                    <th class="px-3 py-2 text-right">Bolsas</th><th class="px-3 py-2 text-right">Panes</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($trabajo as $t)
                        <tr><td class="px-3 py-1.5">{{ \Carbon\Carbon::parse($t->fecha)->format('d/m') }}</td><td class="px-3 py-1.5">{{ \App\Support\Panaderia::TURNOS[$t->turno] ?? $t->turno }}</td>
                            <td class="px-3 py-1.5">{{ $t->pronom }}</td><td class="px-3 py-1.5 text-right">{{ PanaderiaPagos::numero((float) $t->tandas) }}</td>
                            <td class="px-3 py-1.5 text-right">{{ PanaderiaPagos::numero((float) $t->producido) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="text-sm text-gray-400">Sin producción marcada a su nombre en esas fechas.</p>
        @endif

        <dl class="max-w-sm ml-auto text-sm space-y-1">
            <div class="flex justify-between"><dt class="text-gray-500">Ganado <span class="text-xs">({{ $c['detalle'] }})</span></dt><dd class="font-semibold">{{ $soles($c['ganado']) }}</dd></div>
            @if ($c['bonos'] > 0)<div class="flex justify-between text-green-700"><dt>+ Bonos</dt><dd>{{ $soles($c['bonos']) }}</dd></div>@endif
            @if ($c['adelantos'] > 0)<div class="flex justify-between text-red-600"><dt>− Adelantos</dt><dd>{{ $soles($c['adelantos']) }}</dd></div>@endif
            @if ($c['descuentos'] > 0)<div class="flex justify-between text-red-600"><dt>− Descuentos</dt><dd>{{ $soles($c['descuentos']) }}</dd></div>@endif
            <div class="flex justify-between pt-2 border-t border-gray-200 text-lg"><dt class="font-bold">A pagar</dt><dd class="font-black">{{ $soles($c['total']) }}</dd></div>
        </dl>

        <form method="POST" action="{{ route('panaderia.panaderos.pagar.guardar', $panadero->id) }}" class="flex flex-wrap justify-end items-center gap-2"
              onsubmit="return confirm('¿Registrar el pago de {{ $soles($c['total']) }}?')">
            @csrf
            <input type="hidden" name="desde" value="{{ $desde }}"><input type="hidden" name="hasta" value="{{ $hasta }}">
            <select name="id_med_pag" class="h-10 rounded-xl border-gray-300 text-sm">
                @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
            </select>
            <button class="px-5 h-10 rounded-xl bg-green-600 text-white font-bold hover:bg-green-700">Pagar {{ $soles($c['total']) }}</button>
        </form>
        <p class="text-right text-xs text-gray-400">Queda como gasto; en efectivo sale de tu caja.</p>
    </section>
</div>
@endsection

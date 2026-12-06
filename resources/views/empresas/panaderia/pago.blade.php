@extends('layouts.app')
@section('title', 'Pago N° '.$pago->id)

@section('content')
@php
    use App\Support\PanaderiaPagos;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $fecha = fn ($f) => \Carbon\Carbon::parse($f)->format('d/m/Y');
@endphp
<div class="max-w-md mx-auto space-y-4">
    @include('empresas.partials.alert')
    <div class="flex gap-2 print:hidden">
        <a href="{{ route('panaderia.panaderos') }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">← Panaderos</a>
        <span class="flex-1"></span>
        <button type="button" onclick="window.print()" class="px-4 h-10 rounded-xl bg-indigo-600 text-white text-sm font-semibold">Imprimir</button>
        @if ($pago->estado === 'ACTIVO')
            <form method="POST" action="{{ route('panaderia.pagos.anular', $pago->id) }}" onsubmit="return confirm('¿Anular este pago? Lo trabajado vuelve a quedar por pagar.')">
                @csrf <button class="px-4 h-10 rounded-xl bg-red-50 text-red-700 text-sm font-semibold">Anular</button>
            </form>
        @endif
    </div>

    <section class="bg-white rounded-2xl shadow-sm p-6 text-sm space-y-3">
        <div class="text-center">
            <h1 class="text-lg font-black">PAGO A PANADERO N° {{ $pago->id }}</h1>
            @if ($pago->estado !== 'ACTIVO')<p class="font-bold text-red-600">ANULADO</p>@endif
        </div>
        <p><b>{{ $pago->nombre }}</b>{{ $pago->documento ? ' · DNI '.$pago->documento : '' }}<br>
            <span class="text-gray-500">{{ PanaderiaPagos::CARGOS[$pago->cargo] ?? $pago->cargo }}</span></p>
        <p>Del {{ $fecha($pago->desde) }} al {{ $fecha($pago->hasta) }}</p>
        <dl class="space-y-1 border-t border-gray-200 pt-2">
            <div class="flex justify-between"><dt>Ganado <span class="text-xs text-gray-500">({{ $pago->detalle }})</span></dt><dd>{{ $soles($pago->ganado) }}</dd></div>
            @foreach ($movimientos as $m)
                <div class="flex justify-between"><dt>{{ $m->tipo === 'BONO' ? '+' : '−' }} {{ PanaderiaPagos::MOVIMIENTOS[$m->tipo] }} {{ $fecha($m->fecha) }} <span class="text-xs text-gray-500">{{ $m->nota }}</span></dt>
                    <dd>{{ $soles($m->monto) }}</dd></div>
            @endforeach
            <div class="flex justify-between border-t border-gray-200 pt-2 text-base font-black"><dt>Pagado</dt><dd>{{ $soles($pago->total) }}</dd></div>
        </dl>
        <p class="text-gray-500">{{ $pago->nom_med_pag }} · {{ $fecha($pago->fecha) }}</p>
        <div class="pt-12 text-center"><div class="mx-auto w-48 border-t border-gray-400"></div><p class="text-xs">Firma del panadero</p></div>
    </section>
</div>
@endsection

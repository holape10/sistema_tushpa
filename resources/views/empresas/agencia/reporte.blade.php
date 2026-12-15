@extends('layouts.app')
@section('title', 'Reporte de la agencia')

@section('content')
@php $soles = fn ($n) => 'S/ '.number_format((float) $n, 2); @endphp
<div class="max-w-6xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm p-5">
        <form class="flex flex-wrap items-end gap-2">
            <h1 class="text-xl font-black text-gray-800 mr-auto"><i class="fa-solid fa-chart-line text-indigo-600"></i> Reporte de la agencia</h1>
            <input type="date" name="desde" value="{{ $desde }}" class="h-9 rounded-xl border-gray-300 text-sm">
            <input type="date" name="hasta" value="{{ $hasta }}" class="h-9 rounded-xl border-gray-300 text-sm">
            <button class="px-3 h-9 rounded-xl bg-gray-800 text-white text-sm">Ver</button>
        </form>

        <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mt-4">
            @foreach ([['Ventas', $ventas->count(), false], ['Pasajeros', $ventas->sum('pasajeros'), false], ['Vendido', $ventas->sum('total'), true],
                ['Cargos + comisión', $ventas->sum('ganancia'), true], ['Pasajes', $ventas->sum('total_pasajes'), true]] as [$t, $n, $dinero])
                <div class="rounded-xl bg-gray-50 p-3"><p class="text-xs text-gray-500">{{ $t }}</p><p class="text-lg font-black {{ $t === 'Cargos + comisión' ? 'text-green-700' : 'text-gray-800' }}">{{ $dinero ? $soles($n) : $n }}</p></div>
            @endforeach
        </div>

        <table class="w-full text-sm mt-5">
            <thead class="text-xs text-gray-500 text-left border-b"><tr><th class="py-2">Empresa</th><th class="text-center">Ventas</th><th class="text-center">Pasajeros</th><th class="text-right">Vendido</th><th class="text-right">Cargos</th><th class="text-right">Comisión</th><th class="text-right">Ganancia</th></tr></thead>
            <tbody>
                @forelse ($porEmpresa as $empresa => $e)
                    <tr class="border-b">
                        <td class="py-2 font-semibold">{{ $empresa }}</td><td class="text-center">{{ $e['ventas'] }}</td><td class="text-center">{{ $e['pasajeros'] }}</td>
                        <td class="text-right">{{ $soles($e['total']) }}</td><td class="text-right">{{ $soles($e['cargos']) }}</td><td class="text-right">{{ $soles($e['comision']) }}</td>
                        <td class="text-right text-green-700 font-semibold">{{ $soles($e['ganancia']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-6 text-center text-gray-400">Sin ventas en estas fechas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="bg-white rounded-2xl shadow-sm p-5">
        <h2 class="font-bold text-gray-700">Por pagar a las empresas</h2>
        <p class="text-xs text-gray-500">El pasaje menos la comisión, de las ventas aún no pagadas.</p>
        <table class="w-full text-sm mt-3">
            <thead class="text-xs text-gray-500 text-left border-b"><tr><th class="py-2">Empresa</th><th class="text-center">Ventas</th><th class="text-right">Debe</th><th></th></tr></thead>
            <tbody>
                @forelse ($deudas as $d)
                    <tr class="border-b">
                        <td class="py-2 font-semibold">{{ $d->proveedor }}</td><td class="text-center">{{ $d->ventas }}</td><td class="text-right font-semibold text-red-600">{{ $soles($d->deuda) }}</td>
                        <td class="text-right">
                            <form method="POST" action="{{ route('agencia.pagar') }}" class="inline-flex items-center gap-1" onsubmit="return confirm('¿Marcar como pagado a {{ $d->proveedor }}?')">
                                @csrf
                                <input type="hidden" name="proveedor_id" value="{{ $d->proveedor_id }}">
                                <input type="date" name="hasta" value="{{ now()->toDateString() }}" class="h-8 rounded-lg border-gray-300 text-xs">
                                <button class="px-3 h-8 rounded-lg bg-green-600 text-white text-xs">Pagado</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-6 text-center text-gray-400">No se debe nada.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
@endsection

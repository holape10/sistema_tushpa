@extends('layouts.app')
@section('title', 'Reparto N° '.$r->id)

@section('content')
@php
    use App\Support\PanaderiaReparto;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $enRuta = $r->estado === 'RUTA';
@endphp
<div class="max-w-4xl mx-auto space-y-5" x-data="{
        lineas: @js($detalle->mapWithKeys(fn ($d) => [$d->id => ['llevado' => (float) $d->llevado, 'precio' => (float) $d->precio, 'devuelto' => '', 'malogrado' => '']])),
        cobrado: '',
        vendido(l) { return Math.max(l.llevado - (parseFloat(l.devuelto) || 0) - (parseFloat(l.malogrado) || 0), 0) },
        get total() { return Object.values(this.lineas).reduce((s, l) => s + this.vendido(l) * l.precio, 0) },
    }">
    @include('empresas.partials.alert')

    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('panaderia.reparto', ['fecha' => $r->fecha]) }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">← Reparto</a>
        <span class="flex-1"></span>
        <a href="{{ route('panaderia.reparto.nota', $r->id) }}" target="_blank" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">Imprimir nota</a>
        <a href="{{ route('panaderia.reparto.cuenta', $r->clicod) }}" class="px-4 h-10 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold">Cuenta de la bodega</a>
        @if ($r->estado !== 'ANULADO' && auth()->user()->esAdmin())
            <form method="POST" action="{{ route('panaderia.reparto.anular', $r->id) }}" onsubmit="return confirm('¿Anular el reparto? Todo el pan vuelve al almacén.')">
                @csrf <button class="px-4 h-10 rounded-xl bg-red-50 text-red-700 text-sm font-semibold">Anular</button>
            </form>
        @endif
    </div>

    <form method="POST" action="{{ route('panaderia.reparto.liquidar', $r->id) }}" class="bg-white rounded-2xl shadow-sm p-5 space-y-4">
        @csrf
        <div class="flex flex-wrap items-start gap-3">
            <div class="flex-1">
                <h1 class="text-xl font-black text-gray-800">Reparto N° {{ $r->id }} · {{ $r->clinom }}</h1>
                <p class="text-sm text-gray-500">{{ \Carbon\Carbon::parse($r->fecha)->format('d/m/Y') }} · {{ \App\Support\Panaderia::TURNOS[$r->turno] ?? $r->turno }}{{ $r->repartidor ? ' · '.$r->repartidor : '' }}</p>
            </div>
            <span class="px-3 py-1 rounded-full text-sm font-bold bg-gray-100">{{ PanaderiaReparto::ESTADOS[$r->estado] }}</span>
        </div>

        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500"><tr><th class="px-3 py-2 text-left">Pan</th><th class="px-3 py-2 text-right">Llevó</th>
                <th class="px-3 py-2 text-right w-28">Devuelto bueno</th><th class="px-3 py-2 text-right w-28">Malogrado</th>
                <th class="px-3 py-2 text-right">Vendió</th><th class="px-3 py-2 text-right">Precio</th><th class="px-3 py-2 text-right">Importe</th></tr></thead>
            <tbody class="divide-y divide-gray-100">
                @foreach ($detalle as $d)
                    <tr>
                        <td class="px-3 py-2 font-medium">{{ $d->pronom }}</td>
                        <td class="px-3 py-2 text-right">{{ $num($d->llevado) }}</td>
                        @if ($enRuta)
                            <td class="px-3 py-2"><input type="number" name="lineas[{{ $d->id }}][devuelto]" x-model="lineas[{{ $d->id }}].devuelto" step="0.01" min="0" max="{{ (float) $d->llevado }}" class="w-full h-8 rounded-lg border-gray-300 text-sm text-right"></td>
                            <td class="px-3 py-2"><input type="number" name="lineas[{{ $d->id }}][malogrado]" x-model="lineas[{{ $d->id }}].malogrado" step="0.01" min="0" max="{{ (float) $d->llevado }}" class="w-full h-8 rounded-lg border-gray-300 text-sm text-right"></td>
                            <td class="px-3 py-2 text-right font-semibold" x-text="vendido(lineas[{{ $d->id }}])"></td>
                            <td class="px-3 py-2 text-right">{{ $soles($d->precio) }}</td>
                            <td class="px-3 py-2 text-right" x-text="'S/ ' + (vendido(lineas[{{ $d->id }}]) * {{ (float) $d->precio }}).toFixed(2)"></td>
                        @else
                            <td class="px-3 py-2 text-right">{{ $num($d->devuelto) }}</td>
                            <td class="px-3 py-2 text-right text-red-600">{{ $num($d->malogrado) }}</td>
                            <td class="px-3 py-2 text-right font-semibold">{{ $num($d->llevado - $d->devuelto - $d->malogrado) }}</td>
                            <td class="px-3 py-2 text-right">{{ $soles($d->precio) }}</td>
                            <td class="px-3 py-2 text-right">{{ $soles($d->importe) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if ($enRuta)
            <div class="flex flex-wrap items-center justify-end gap-3 pt-3 border-t border-gray-100">
                <p class="text-sm text-gray-600">Vendido <b class="text-lg text-gray-900" x-text="'S/ ' + total.toFixed(2)"></b></p>
                <input type="number" name="cobrado" x-model="cobrado" step="0.01" min="0" placeholder="Cobró S/" class="w-32 h-10 rounded-xl border-gray-300 text-sm">
                <button type="button" @click="cobrado = total.toFixed(2)" class="px-3 h-10 rounded-xl bg-gray-100 text-xs font-semibold">Todo</button>
                <select name="id_med_pag" class="h-10 rounded-xl border-gray-300 text-sm">
                    @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                </select>
                <button class="px-5 h-10 rounded-xl bg-green-600 text-white font-bold hover:bg-green-700">Liquidar</button>
            </div>
            <p class="text-right text-xs text-gray-400">Lo devuelto bueno vuelve al stock; lo malogrado sale como merma. Lo que no pagó queda en su saldo.</p>
        @else
            <div class="flex flex-wrap justify-end gap-6 pt-3 border-t border-gray-100 text-sm">
                <p>Vendido <b>{{ $soles($r->importe) }}</b></p>
                <p>Cobrado en este reparto <b>{{ $soles($cobros->where('estado', 'ACTIVO')->sum('monto')) }}</b></p>
                <p>Saldo de la bodega <b class="{{ $saldo > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $soles($saldo) }}</b></p>
            </div>
        @endif
    </form>

    @if ($cpe)
        <p class="bg-white rounded-2xl shadow-sm px-5 py-4 text-sm">🧾 Comprobante <b>{{ $cpe->serdoc }}-{{ $cpe->numdoc }}</b> emitido. Si fue al crédito, se cobra en <a href="{{ route('cuentas.index', 'cobrar') }}" class="font-semibold text-indigo-600 hover:underline">Cuentas por cobrar</a>.</p>
    @elseif ($r->estado === 'LIQUIDADO' && $cobros->where('estado', 'ACTIVO')->isEmpty() && (float) $r->importe > 0)
        <form method="POST" action="{{ route('panaderia.reparto.comprobante', $r->id) }}" class="bg-white rounded-2xl shadow-sm p-5 space-y-3" x-data="{ tdocod: @js(old('tdocod', strlen((string) $r->clinum) === 11 ? '01' : '03')), forma: @js(old('forma', 'CREDITO')) }">
            @csrf
            <h2 class="font-bold text-gray-800">🧾 Emitir boleta o factura</h2>
            <div class="flex flex-wrap gap-2">
                <select name="tdocod" x-model="tdocod" class="h-10 rounded-xl border-gray-300 text-sm"><option value="03">Boleta</option><option value="01">Factura</option></select>
                <input name="clinum" value="{{ old('clinum', $r->clinum) }}" maxlength="11" placeholder="RUC o DNI" class="w-36 h-10 rounded-xl border-gray-300 text-sm">
                <input name="clinom" value="{{ old('clinom', $r->clinom) }}" required maxlength="200" class="flex-1 min-w-48 h-10 rounded-xl border-gray-300 text-sm uppercase">
                <input name="clidir" value="{{ old('clidir', $r->clidir !== '--' ? $r->clidir : '') }}" maxlength="200" placeholder="Dirección" class="flex-1 min-w-48 h-10 rounded-xl border-gray-300 text-sm">
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <select name="forma" x-model="forma" class="h-10 rounded-xl border-gray-300 text-sm"><option value="CREDITO">Al crédito (paga después)</option><option value="CONTADO">Ya pagó</option></select>
                <select name="id_med_pag" x-show="forma === 'CONTADO'" class="h-10 rounded-xl border-gray-300 text-sm">
                    @foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach
                </select>
                <label x-show="forma === 'CREDITO'" class="text-sm text-gray-600">Vence <input type="date" name="fecVen" value="{{ old('fecVen', now()->addDays(7)->toDateString()) }}" class="h-10 rounded-xl border-gray-300 text-sm"></label>
                <span class="flex-1"></span>
                <button class="px-5 h-10 rounded-xl bg-indigo-600 text-white text-sm font-bold hover:bg-indigo-700">Emitir {{ 'S/ '.number_format((float) $r->importe, 2) }}</button>
            </div>
            <p class="text-xs text-gray-400">Pasa a ser una venta: al crédito se cobra por caja en Cuentas por cobrar y sale del saldo de la bodega.</p>
        </form>
    @endif
</div>
@endsection

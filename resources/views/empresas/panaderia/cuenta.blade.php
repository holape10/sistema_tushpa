@extends('layouts.app')
@section('title', 'Cuenta de '.$cliente->clinom)

@section('content')
@php
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $esAdmin = auth()->user()->esAdmin();
@endphp
<div class="max-w-4xl mx-auto space-y-5" x-data="{ cobrar: null }">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm">
        <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <div class="flex-1">
                <a href="{{ route('panaderia.reparto.bodegas') }}" class="text-xs text-indigo-600 hover:underline">← Bodegas</a>
                <h1 class="text-xl font-black text-gray-800">{{ $cliente->clinom }}</h1>
            </div>
            <p class="text-sm">Saldo <b class="text-lg {{ $saldo > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $soles($saldo) }}</b></p>
            @if ($saldo > 0)
                <button type="button" @click="cobrar = { id: {{ $cliente->clicod }}, nombre: @js($cliente->clinom), saldo: {{ $saldo }} }"
                        class="px-4 h-9 rounded-xl bg-green-600 text-white text-sm font-bold">Cobrar</button>
            @endif
        </header>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
                <tr><th class="px-4 py-2 text-left">Fecha</th><th class="px-4 py-2 text-left">Detalle</th><th class="px-4 py-2 text-right">Cargo</th>
                    <th class="px-4 py-2 text-right">Abono</th><th class="px-4 py-2 text-right">Saldo</th><th class="px-4 py-2"></th></tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($movimientos as $m)
                    <tr @class(['text-gray-400 line-through' => $m->estado === 'ANULADO'])>
                        <td class="px-4 py-2">{{ \Carbon\Carbon::parse($m->fecha)->format('d/m/Y') }}</td>
                        <td class="px-4 py-2">
                            @if ($m->tipo === 'REPARTO')<a href="{{ route('panaderia.reparto.ver', $m->id) }}" class="text-indigo-600 hover:underline">{{ $m->texto }}</a>
                            @else {{ $m->texto }} @endif
                        </td>
                        <td class="px-4 py-2 text-right">{{ $m->cargo > 0 ? $soles($m->cargo) : '' }}</td>
                        <td class="px-4 py-2 text-right text-green-700">{{ $m->abono > 0 ? $soles($m->abono) : '' }}</td>
                        <td class="px-4 py-2 text-right font-semibold">{{ $soles($m->saldo) }}</td>
                        <td class="px-4 py-2 text-right">
                            @if ($m->tipo === 'COBRO' && $m->estado === 'ACTIVO' && $esAdmin)
                                <form method="POST" action="{{ route('panaderia.reparto.cobro.anular', $m->id) }}" onsubmit="return confirm('¿Anular este cobro?')">
                                    @csrf <button class="text-xs text-red-600 hover:underline">Anular</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-gray-400">Sin movimientos.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    @include('empresas.panaderia.partials.cobrar')
</div>
@endsection

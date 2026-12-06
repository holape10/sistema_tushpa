@extends('layouts.app')
@section('title', 'Bodegas y saldos')

@section('content')
@php $soles = fn ($n) => 'S/ '.number_format((float) $n, 2); @endphp
<div class="max-w-5xl mx-auto space-y-5" x-data="{ cobrar: null }">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm">
        <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <h1 class="flex-1 text-xl font-black text-gray-800">🏪 Bodegas y saldos</h1>
            <a href="{{ route('panaderia.reparto') }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">← Reparto</a>
        </header>
        <div class="grid grid-cols-2 divide-x divide-gray-100 border-b border-gray-100 text-center">
            <div class="p-3"><p class="text-xs text-gray-500">Por cobrar</p><p class="text-lg font-black text-red-600">{{ $soles($bodegas->where('saldo', '>', 0)->sum('saldo')) }}</p></div>
            <div class="p-3"><p class="text-xs text-gray-500">Bodegas que deben</p><p class="text-lg font-black">{{ $bodegas->where('saldo', '>', 0)->count() }}</p></div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr><th class="px-4 py-2 text-left">Bodega</th><th class="px-4 py-2 text-right">Vendido</th><th class="px-4 py-2 text-right">Cobrado</th>
                        <th class="px-4 py-2 text-right">Saldo</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($bodegas as $b)
                        <tr>
                            <td class="px-4 py-2"><span class="font-semibold">{{ $b->clinom }}</span>
                                <span class="block text-xs text-gray-400">{{ $b->ultimo ? 'Último reparto '.\Carbon\Carbon::parse($b->ultimo)->format('d/m') : '' }}{{ $b->en_ruta ? ' · '.$b->en_ruta.' en ruta' : '' }}</span></td>
                            <td class="px-4 py-2 text-right">{{ $soles($b->vendido) }}</td>
                            <td class="px-4 py-2 text-right">{{ $soles($b->cobrado) }}</td>
                            <td class="px-4 py-2 text-right font-bold {{ $b->saldo > 0 ? 'text-red-600' : 'text-green-700' }}">{{ $soles($b->saldo) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                <a href="{{ route('panaderia.reparto.cuenta', $b->clicod) }}" class="text-xs font-semibold text-indigo-600 hover:underline">Cuenta</a>
                                @if ($b->saldo > 0)
                                    <button type="button" @click="cobrar = { id: {{ $b->clicod }}, nombre: @js($b->clinom), saldo: {{ $b->saldo }} }"
                                            class="ml-2 px-3 py-1 rounded-lg bg-green-600 text-white text-xs font-bold">Cobrar</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-400">Aún no hay repartos liquidados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @include('empresas.panaderia.partials.cobrar')
</div>
@endsection

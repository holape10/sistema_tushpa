@extends('layouts.app')
@section('title', 'Cuadre del día')

@section('content')
@php
    $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
@endphp
<div class="max-w-6xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm">
        <header class="flex flex-wrap items-center gap-3 px-5 py-4 border-b border-gray-100">
            <h1 class="flex-1 text-xl font-black text-gray-800">⚖️ Cuadre del día</h1>
            <form method="GET"><input type="date" name="fecha" value="{{ $fecha }}" onchange="this.form.submit()" class="h-9 rounded-xl border-gray-300 text-sm"></form>
            <a href="{{ route('panaderia.produccion', ['fecha' => $fecha]) }}" class="px-3 h-9 inline-flex items-center rounded-xl bg-gray-100 text-sm font-semibold text-gray-700 hover:bg-gray-200">Producción</a>
        </header>
        <div class="grid grid-cols-2 sm:grid-cols-5 divide-x divide-gray-100 border-b border-gray-100 text-center">
            <div class="p-3"><p class="text-xs text-gray-500">Producido</p><p class="text-lg font-black">{{ $num($filas->sum('producido')) }}</p></div>
            <div class="p-3"><p class="text-xs text-gray-500">Vendido</p><p class="text-lg font-black text-green-700">{{ $num($filas->sum('vendido')) }}</p></div>
            <div class="p-3"><p class="text-xs text-gray-500">Reparto</p><p class="text-lg font-black text-sky-700">{{ $num($filas->sum('reparto')) }}</p></div>
            <div class="p-3"><p class="text-xs text-gray-500">Sobra</p><p class="text-lg font-black text-amber-600">{{ $num($filas->sum('sobra')) }}</p></div>
            <div class="p-3"><p class="text-xs text-gray-500">Venta − costo</p><p class="text-lg font-black">{{ $soles($filas->sum('venta') - $filas->sum('costo')) }}</p></div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr><th class="px-4 py-2 text-left">Pan</th><th class="px-4 py-2 text-right">Producido</th><th class="px-4 py-2 text-right">Vendido</th><th class="px-4 py-2 text-right">Reparto</th>
                        <th class="px-4 py-2 text-right">De baja</th><th class="px-4 py-2 text-right">Sobra</th><th class="px-4 py-2 text-right">Stock</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($filas as $f)
                        <tr x-data="{ abrir: false }">
                            <td class="px-4 py-2 font-medium">{{ $f->pronom }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($f->producido) }}</td>
                            <td class="px-4 py-2 text-right text-green-700">{{ $num($f->vendido) }}</td>
                            <td class="px-4 py-2 text-right text-sky-700">{{ $num($f->reparto) }}</td>
                            <td class="px-4 py-2 text-right text-gray-500">{{ $num($f->baja) }}</td>
                            <td class="px-4 py-2 text-right font-bold {{ $f->sobra > 0 ? 'text-amber-600' : ($f->sobra < 0 ? 'text-red-600' : 'text-gray-400') }}">{{ $num($f->sobra) }}</td>
                            <td class="px-4 py-2 text-right">{{ $num($f->stock) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                @if ($f->stock > 0)
                                    <button type="button" x-show="!abrir" @click="abrir = true" class="text-xs font-semibold text-red-600 hover:underline">Dar de baja</button>
                                    <form x-show="abrir" x-cloak method="POST" action="{{ route('panaderia.baja') }}" class="inline-flex gap-1">
                                        @csrf
                                        <input type="hidden" name="IdProducto" value="{{ $f->IdProducto }}">
                                        <input type="number" name="cantidad" value="{{ $num(max(min($f->sobra, $f->stock), 0) ?: $f->stock) }}" step="0.01" min="0.01" max="{{ $f->stock }}" required class="w-20 h-8 rounded-lg border-gray-300 text-sm text-right">
                                        <select name="motivo" class="h-8 rounded-lg border-gray-300 text-xs">
                                            <option value="MALOGRADO">Se malogró</option>
                                            <option value="PERSONAL">Personal</option>
                                            <option value="OTRO">Otro</option>
                                        </select>
                                        <button class="px-2 h-8 rounded-lg bg-red-600 text-white text-xs font-bold">OK</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-4 py-8 text-center text-gray-400">Sin producción ni ventas de pan este día.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="px-5 py-3 text-xs text-gray-400">Sobra = producido − vendido − reparto − de baja. Lo que se queda para mañana sigue en stock.</p>
    </section>
</div>
@endsection

@extends('layouts.app')
@section('title', 'Diseño A4')

@section('content')
{{-- Impresora A4: se elige el diseño de la hoja (Moderno o Simple) mirando un comprobante real; las demás opciones del A4 están en Editar sucursal --}}
<div class="max-w-7xl mx-auto" x-data="{ diseno: @js($disenoA4), ejemplo: @js(array_key_first($ejemplos) ? $ejemplos[array_key_first($ejemplos)]['id'] : null) }">
    <div class="flex flex-wrap items-center gap-3 mb-4">
        <a href="{{ route('impresion.index') }}" class="h-9 px-3 rounded-xl bg-white shadow-sm text-sm font-semibold flex items-center">← Impresoras</a>
        <div class="flex-1">
            <h1 class="text-xl font-bold text-gray-800">Diseño A4 · {{ $imp->descripcion }}</h1>
            <p class="text-sm text-gray-500">Mira cómo sale la hoja <b>sin imprimir nada</b>.</p>
        </div>
    </div>

    <div class="grid lg:grid-cols-[320px_1fr] gap-5 items-start">
        <form method="POST" action="{{ route('impresion.diseno_a4.guardar', $imp->Id) }}" class="bg-white rounded-2xl shadow-sm p-4 space-y-3">
            @csrf
            <p class="text-sm font-semibold text-gray-600">Diseño de la hoja</p>
            @foreach (['MODERNO' => ['Moderno', 'Con colores y fondos.'], 'SIMPLE' => ['Simple (blanco y negro)', 'Solo líneas negras: gasta menos tinta.']] as $v => [$t, $d])
                <label class="block cursor-pointer rounded-xl border-2 px-4 py-3 transition" :class="diseno === '{{ $v }}' ? 'border-indigo-500 bg-indigo-50/50' : 'border-gray-200 hover:border-gray-300'">
                    <input type="radio" name="diseno_a4" value="{{ $v }}" x-model="diseno" class="sr-only">
                    <span class="font-bold text-gray-800">{{ $t }}</span><span class="block text-xs text-gray-500">{{ $d }}</span>
                </label>
            @endforeach
            @if ($ejemplos)
                <label class="block text-sm font-semibold text-gray-600">Ver con
                    <select x-model.number="ejemplo" class="mt-1 block w-full rounded-xl border-gray-300 text-sm">
                        @foreach ($ejemplos as $e)<option value="{{ $e['id'] }}">Última {{ mb_strtolower($e['nombre']) }}</option>@endforeach
                    </select></label>
            @endif
            <button class="w-full py-2 rounded-xl bg-indigo-600 text-white font-semibold">Guardar diseño</button>
            <a href="{{ route('sucursales.edit', auth()->user()->id_empresa_negocio) }}#impresion" class="block text-center text-xs text-indigo-600 hover:underline">Más opciones del A4 (líneas de cabecera, giro…) en Editar sucursal</a>
        </form>

        <div class="bg-white rounded-2xl shadow-sm overflow-hidden">
            @if ($ejemplos)
                <iframe :src="@js(route('cobros.voucher', ['id' => '__ID__'])).replace('__ID__', ejemplo) + '?formato=A4&embed=1&diseno_a4=' + diseno" class="w-full h-[80vh] border-0" title="Vista previa A4"></iframe>
            @else
                <p class="p-10 text-center text-sm text-gray-500">Haz una venta en esta sucursal para ver la vista previa con un comprobante real.</p>
            @endif
        </div>
    </div>
</div>
@endsection

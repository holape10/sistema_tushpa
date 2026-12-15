@extends('layouts.app')
@section('title', 'Empresas y comisiones')

@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
@php use App\Support\AgenciaViajes; @endphp
<div class="max-w-5xl mx-auto space-y-5" x-data="{ editar: null }">
    @include('empresas.partials.alert')

    <section class="bg-white rounded-2xl shadow-sm p-5">
        <h1 class="text-xl font-black text-gray-800"><i class="fa-solid fa-building text-indigo-600"></i> Empresas y comisiones</h1>
        <form method="POST" action="{{ route('agencia.proveedores.guardar') }}" class="mt-4 grid sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
            @csrf
            <label class="text-xs font-semibold text-gray-600 lg:col-span-2">Empresa<input name="nombre" required maxlength="100" placeholder="LATAM, Sky, Cruz del Sur…" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm uppercase"></label>
            <label class="text-xs font-semibold text-gray-600">Tipo
                <select name="tipo" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">@foreach (AgenciaViajes::TIPOS as $c => [$n]) <option value="{{ $c }}">{{ $n }}</option> @endforeach</select>
            </label>
            <label class="text-xs font-semibold text-gray-600">¿Cómo lo consigue?
                <select name="emision" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">@foreach (AgenciaViajes::EMISION as $c => $n) <option value="{{ $c }}">{{ $n }}</option> @endforeach</select>
            </label>
            <label class="text-xs font-semibold text-gray-600">Comisión
                <select name="comision_tipo" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm">@foreach (AgenciaViajes::COMISIONES as $c => $n) <option value="{{ $c }}">{{ $n }}</option> @endforeach</select>
            </label>
            <label class="text-xs font-semibold text-gray-600">Valor<input type="number" name="comision_valor" step="0.01" min="0" value="0" class="mt-1 w-full h-10 rounded-xl border-gray-300 text-sm"></label>
            <div class="lg:col-span-6 flex justify-end"><button class="px-5 h-10 rounded-xl bg-indigo-600 text-white font-semibold">Agregar</button></div>
        </form>
    </section>

    <section class="bg-white rounded-2xl shadow-sm p-5">
        <table class="w-full text-sm">
            <thead class="text-xs text-gray-500 text-left border-b"><tr><th class="py-2">Empresa</th><th>Tipo</th><th>¿Cómo lo consigue?</th><th>Comisión</th><th>Estado</th><th></th></tr></thead>
            <tbody>
                @forelse ($proveedores as $p)
                    <tr class="border-b" x-show="editar !== {{ $p->id }}">
                        <td class="py-2 font-semibold">{{ $p->nombre }}</td>
                        <td>{{ AgenciaViajes::TIPOS[$p->tipo][0] ?? $p->tipo }}</td>
                        <td>{{ AgenciaViajes::EMISION[$p->emision] ?? $p->emision }}</td>
                        <td>{{ match ($p->comision_tipo) { 'PORCENTAJE' => rtrim(rtrim(number_format($p->comision_valor, 2), '0'), '.').' %', 'MONTO' => 'S/ '.number_format($p->comision_valor, 2).' c/u', default => '—' } }}</td>
                        <td>{!! $p->activo ? '<span class="text-green-700">Activa</span>' : '<span class="text-gray-400">Inactiva</span>' !!}</td>
                        <td class="text-right"><button type="button" @click="editar = {{ $p->id }}" class="text-indigo-600 px-2"><i class="fa-solid fa-pen"></i></button></td>
                    </tr>
                    <tr class="border-b bg-indigo-50/40" x-show="editar === {{ $p->id }}" x-cloak>
                        <td colspan="6" class="py-2">
                            <form method="POST" action="{{ route('agencia.proveedores.actualizar', $p->id) }}" class="grid sm:grid-cols-3 lg:grid-cols-7 gap-2 items-center">
                                @csrf
                                <input name="nombre" value="{{ $p->nombre }}" required maxlength="100" class="lg:col-span-2 h-9 rounded-lg border-gray-300 text-sm uppercase">
                                <select name="tipo" class="h-9 rounded-lg border-gray-300 text-sm">@foreach (AgenciaViajes::TIPOS as $c => [$n]) <option value="{{ $c }}" @selected($p->tipo === $c)>{{ $n }}</option> @endforeach</select>
                                <select name="emision" class="h-9 rounded-lg border-gray-300 text-sm">@foreach (AgenciaViajes::EMISION as $c => $n) <option value="{{ $c }}" @selected($p->emision === $c)>{{ $n }}</option> @endforeach</select>
                                <select name="comision_tipo" class="h-9 rounded-lg border-gray-300 text-sm">@foreach (AgenciaViajes::COMISIONES as $c => $n) <option value="{{ $c }}" @selected($p->comision_tipo === $c)>{{ $n }}</option> @endforeach</select>
                                <input type="number" name="comision_valor" step="0.01" min="0" value="{{ (float) $p->comision_valor }}" class="h-9 rounded-lg border-gray-300 text-sm">
                                <div class="flex items-center gap-2">
                                    <input type="hidden" name="activo" value="0">
                                    <label class="text-xs flex items-center gap-1"><input type="checkbox" name="activo" value="1" @checked($p->activo) class="rounded"> Activa</label>
                                    <button class="px-3 h-9 rounded-lg bg-indigo-600 text-white text-sm">Guardar</button>
                                    <button type="button" @click="editar = null" class="text-gray-500 text-sm">×</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-6 text-center text-gray-400">Aún no hay empresas.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
@endsection

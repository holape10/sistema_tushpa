@extends('layouts.app')
@section('title', 'Configurar agencia')

@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
@php use App\Support\AgenciaViajes; @endphp
<div class="max-w-2xl mx-auto space-y-5">
    @include('empresas.partials.alert')

    <form method="POST" action="{{ route('agencia.configuracion.guardar') }}" class="bg-white rounded-2xl shadow-sm p-5 space-y-4">
        @csrf
        <h1 class="text-xl font-black text-gray-800"><i class="fa-solid fa-gear text-indigo-600"></i> Configurar agencia</h1>

        <div>
            <p class="text-sm font-semibold text-gray-700 mb-2">¿Cómo factura?</p>
            @php
                $ejemplos = [
                    'TOTAL' => 'Una línea por pasajero con el pasaje y el cargo.',
                    'DETALLADO' => 'El pasaje de cada pasajero y el cargo por servicio en otra línea.',
                    'SERVICIO' => 'El pasaje lo factura la aerolínea; usted solo factura su cargo.',
                ];
            @endphp
            <div class="space-y-2">
                @foreach (AgenciaViajes::MODOS as $cod => $nom)
                    <label class="flex gap-3 p-3 rounded-xl border cursor-pointer has-[:checked]:border-indigo-500 has-[:checked]:bg-indigo-50">
                        <input type="radio" name="modo_factura" value="{{ $cod }}" @checked($config->modo_factura === $cod) class="mt-1">
                        <span><b class="text-sm">{{ $nom }}</b><br><span class="text-xs text-gray-500">{{ $ejemplos[$cod] }}</span></span>
                    </label>
                @endforeach
            </div>
            <p class="text-xs text-gray-500 mt-2">Confírmalo con tu contador.</p>
        </div>

        <label class="block text-sm font-semibold text-gray-700">Cargo por servicio por pasajero (S/)
            <input type="number" name="cargo_defecto" step="0.01" min="0" value="{{ (float) $config->cargo_defecto }}" class="mt-1 w-40 h-10 rounded-xl border-gray-300 text-sm">
        </label>

        <div class="flex justify-end"><button class="px-5 h-10 rounded-xl bg-indigo-600 text-white font-semibold">Guardar</button></div>
    </form>
</div>
@endsection

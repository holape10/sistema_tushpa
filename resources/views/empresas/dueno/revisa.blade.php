@extends('layouts.app')
@section('title', 'Revisa esto')
@section('content')
<div class="max-w-3xl mx-auto space-y-4">
    <div class="bg-white rounded-2xl shadow-sm p-5 flex flex-wrap items-center gap-3">
        <div class="flex-1 min-w-56">
            <h1 class="text-xl font-extrabold text-gray-800">🔎 Revisa esto</h1>
            <p class="text-sm text-gray-500">{{ $negocio }} · lo raro {{ $noche ? 'de la noche' : 'del día' }}. Puede tener explicación: pregunta antes de sacar conclusiones.</p>
        </div>
        <form class="flex items-center gap-2">
            <input type="date" name="fecha" value="{{ $fecha->toDateString() }}" max="{{ now()->toDateString() }}" onchange="this.form.submit()" class="h-10 rounded-xl border-gray-300 text-sm">
        </form>
    </div>

    @forelse ($cosas as $c)
        <div class="bg-white rounded-2xl shadow-sm border-l-4 border-amber-400 p-4 flex items-start gap-3">
            <span class="text-2xl">{{ $c['icono'] }}</span>
            <div><p class="font-bold text-gray-800">{{ $c['titulo'] }}</p><p class="text-sm text-gray-600">{{ $c['detalle'] }}</p></div>
        </div>
    @empty
        <p class="bg-white rounded-2xl shadow-sm p-8 text-center text-gray-500">✔ Nada raro ese día.</p>
    @endforelse

    <div class="flex flex-wrap gap-2 text-sm">
        <a href="{{ route('avisos_telegram.index') }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-sky-50 text-sky-800 ring-1 ring-sky-200 font-bold">✈️ Recibirlo por Telegram</a>
        <a href="{{ route('dueno.index', ['ver' => 'alertas']) }}" class="h-10 px-4 inline-flex items-center rounded-xl bg-white ring-1 ring-gray-200 text-gray-700 font-bold">Alertas del mes</a>
    </div>
</div>
@endsection

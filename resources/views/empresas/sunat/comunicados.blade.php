@extends('layouts.app')
@section('title', 'Comunicados SUNAT')

@section('content')
<div class="max-w-4xl mx-auto space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-xl font-black text-slate-800 flex-1">📢 Comunicados de SUNAT</h1>
        <span class="text-xs text-slate-500">Avisos públicos de la web de SUNAT, iguales para todos. No son de tu Buzón SOL.</span>
    </div>
    <section class="bg-white rounded-2xl shadow-sm divide-y divide-slate-100">
        @forelse ($comunicados as $c)
            <div class="px-4 py-3 flex items-start gap-3">
                <span class="text-xl">{{ $c->mantenimiento ? '🛠' : '📢' }}</span>
                <div class="flex-1 min-w-0">
                    <p class="text-xs text-slate-500">{{ \Carbon\Carbon::parse($c->fecha)->format('d/m/Y') }}
                        @if ($c->mantenimiento && $c->desde)
                            · <span class="font-bold {{ \Carbon\Carbon::parse($c->hasta)->isPast() ? 'text-slate-400' : 'text-orange-700' }}">Mantenimiento:
                                {{ \Carbon\Carbon::parse($c->desde)->locale('es')->isoFormat('ddd DD/MM HH:mm') }} a {{ \Carbon\Carbon::parse($c->hasta)->locale('es')->isoFormat(\Carbon\Carbon::parse($c->hasta)->isSameDay(\Carbon\Carbon::parse($c->desde)) ? 'HH:mm' : 'ddd DD/MM HH:mm') }}</span>
                        @endif
                    </p>
                    <p class="text-sm text-slate-800 leading-snug">{{ $c->resumen }}</p>
                </div>
                <a href="{{ $c->url }}" target="_blank" rel="noopener" class="shrink-0 h-8 px-3 inline-flex items-center rounded-lg bg-slate-100 text-slate-700 text-xs font-bold hover:bg-slate-200">Ver en SUNAT ↗</a>
            </div>
        @empty
            <p class="p-8 text-center text-slate-400">Aún no hay comunicados.</p>
        @endforelse
    </section>
</div>
@endsection

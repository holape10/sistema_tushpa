@extends('pasajes.layout')
@section('titulo', 'Salidas')
@section('contenido')
    {{-- Se escribe la ciudad (de salida o de llegada) y quedan solo esas rutas: sin leer una lista larga --}}
    <div x-data="{ ciudad: '', rutas: @js($salidas->map(fn ($s) => $s->origen.' '.$s->destino)->unique()->values()), limpio(t) { return String(t).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim(); },
            ve(t) { return !this.ciudad.trim() || this.limpio(t).includes(this.limpio(this.ciudad)); },
            get ninguna() { return this.ciudad.trim() !== '' && !this.rutas.some((t) => this.ve(t)); } }" class="space-y-4">
        <div class="bg-white rounded-2xl shadow-sm p-4">
            <h1 class="text-xl font-black text-gray-800">Compra tu pasaje</h1>
            <div class="mt-3 flex gap-2">
                <input x-model="ciudad" type="search" placeholder="¿A dónde vas? Escribe la ciudad" class="flex-1 min-w-0 h-11 rounded-xl border-gray-300">
                <button type="button" x-show="ciudad" @click="ciudad = ''" class="h-11 px-4 rounded-xl bg-slate-100 text-sm font-bold text-slate-700">Ver todas</button>
            </div>
        </div>
        @forelse ($salidas as $s)
            <a href="{{ route('pasajes.salida', [$negocio->id_empresa_negocio, $s->id]) }}" x-show="ve(@js($s->origen.' '.$s->destino))"
               class="flex items-center gap-4 bg-white rounded-2xl shadow-sm p-4 hover:ring-2 hover:ring-indigo-300">
                <div class="text-center w-16">
                    <p class="text-2xl font-black text-gray-800">{{ \Carbon\Carbon::parse($s->salida)->format('H:i') }}</p>
                    <p class="text-xs font-bold text-gray-500">{{ \Carbon\Carbon::parse($s->salida)->isToday() ? 'Hoy' : \Carbon\Carbon::parse($s->salida)->translatedFormat('D d/m') }}</p>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="font-black text-gray-800">{{ $s->origen }} → {{ $s->destino }}</p>
                    <p class="text-sm text-gray-500"><i class="fas {{ \App\Support\Transportes::TIPOS[$s->tipo][1] ?? 'fa-bus' }}"></i> {{ $s->unidad }}</p>
                </div>
                <p class="font-black text-indigo-700 whitespace-nowrap">S/ {{ number_format($s->precio, 2) }}</p>
            </a>
        @if ($salidas->isNotEmpty())
            <p x-show="ninguna" x-cloak
               class="bg-white rounded-2xl shadow-sm p-8 text-center text-gray-400">No hay salidas para esa ciudad.</p>
        @endif
        @empty
            <p class="bg-white rounded-2xl shadow-sm p-10 text-center text-gray-400">Por ahora no hay salidas a la venta.</p>
        @endforelse
    </div>
@endsection

{{-- SUNAT anunció un mantenimiento: aviso arriba en las pantallas donde se emite o se envía a SUNAT --}}
@if (auth()->check() && auth()->user()->esAdminOCaja() && (request()->routeIs('inicio', 'pv.*', 'pos.*', 'comandas.*', 'sunat.*', 'ventas.*')) && ($mant = \App\Support\Sunat\Comunicados::mantenimientoVigente()))
    @php
        $desde = \Carbon\Carbon::parse($mant->desde)->locale('es');
        $hasta = \Carbon\Carbon::parse($mant->hasta)->locale('es');
        $ahora = $desde->isPast();
    @endphp
    <div class="mb-3 flex flex-wrap items-center gap-2 rounded-xl px-4 py-2.5 text-sm {{ $ahora ? 'bg-orange-600 text-white' : 'bg-orange-50 text-orange-900 ring-1 ring-orange-200' }}">
        <span class="font-bold">🛠 {{ $ahora ? 'SUNAT está en mantenimiento ahora' : 'SUNAT anunció mantenimiento' }}:</span>
        <span>{{ $desde->isoFormat('dddd DD/MM HH:mm') }} a {{ $hasta->isoFormat($hasta->isSameDay($desde) ? 'HH:mm' : 'dddd DD/MM HH:mm') }}.</span>
        <span class="{{ $ahora ? 'text-white/90' : 'text-orange-800' }}">Puedes seguir vendiendo; los comprobantes se envían a SUNAT cuando termine.</span>
        <a href="{{ $mant->url }}" target="_blank" rel="noopener" class="ml-auto font-bold underline">Ver comunicado</a>
    </div>
@endif

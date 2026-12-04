{{-- SUNAT anunció un mantenimiento: aviso arriba en las pantallas donde se emite o se envía a SUNAT --}}
@if (auth()->check() && auth()->user()->esAdminOCaja() && (request()->routeIs('inicio', 'pv.*', 'pos.*', 'comandas.*', 'sunat.*', 'ventas.*')) && ($mant = \App\Support\Sunat\Comunicados::mantenimientoVigente()))
    @php
        $desde = \Carbon\Carbon::parse($mant->desde)->locale('es');
        $hasta = \Carbon\Carbon::parse($mant->hasta)->locale('es');
        $ahora = $desde->isPast();
        // Cerrado con la ✕ no vuelve a salir en este equipo; sí una vez más cuando el mantenimiento empieza
        $claveAviso = $mant->id.'-'.($ahora ? 'ahora' : 'antes');
    @endphp
    <div x-data="{ oculto: (() => { try { return localStorage.getItem('sunat_mantenimiento_oculto') === @js($claveAviso) } catch (e) { return false } })() }" x-show="!oculto"
         class="mb-3 flex flex-wrap items-center gap-2 rounded-xl px-4 py-2.5 text-sm {{ $ahora ? 'bg-orange-600 text-white' : 'bg-orange-50 text-orange-900 ring-1 ring-orange-200' }}">
        <span class="font-bold">🛠 {{ $ahora ? 'SUNAT está en mantenimiento ahora' : 'SUNAT anunció mantenimiento' }}:</span>
        <span>{{ $desde->isoFormat('dddd DD/MM HH:mm') }} a {{ $hasta->isoFormat($hasta->isSameDay($desde) ? 'HH:mm' : 'dddd DD/MM HH:mm') }}.</span>
        <span class="{{ $ahora ? 'text-white/90' : 'text-orange-800' }}">Puedes seguir vendiendo; los comprobantes se envían a SUNAT cuando termine.</span>
        <a href="{{ $mant->url }}" target="_blank" rel="noopener" class="ml-auto font-bold underline">Ver comunicado</a>
        <button type="button" title="Ya lo vi" class="ml-1 px-1.5 text-lg leading-none opacity-70 hover:opacity-100"
                @click="oculto = true; try { localStorage.setItem('sunat_mantenimiento_oculto', @js($claveAviso)) } catch (e) {}">✕</button>
    </div>
@endif

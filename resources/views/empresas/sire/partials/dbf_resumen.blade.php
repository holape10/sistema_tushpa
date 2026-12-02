{{--
    Lo que se va a descargar al .dbf (y, debajo de cada monto, lo que no se lleva y lo que dice SUNAT). Usa `totales`
    y `filtro` del x-data de la pantalla. Variables: $compras, $comprobantes
--}}
@php
    $tarjetas = [['base', $compras ? 'Base imponible' : 'Gravada', ''], ['igv', 'IGV', ''],
        ['no_gravado', $compras ? 'No gravado' : 'Exonerado / inafecto', ''], ['total', 'Total', 'text-indigo-700']];
@endphp
@php
    // En franja: las celdas van dentro de la barra de la pantalla (una sola línea); si no, en tarjetas
    $enLinea = $enLinea ?? false;
    $caja = $enLinea ? 'flex-1 min-w-[7.5rem] px-3 py-1.5 text-left' : 'bg-white rounded-xl shadow-sm px-3 py-2 text-left';
@endphp
<div class="{{ $enLinea ? 'contents' : 'grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2' }}">
    <div class="{{ $caja }}" title="Comprobantes que van al .dbf">
        <p class="text-[11px] font-semibold text-slate-500 leading-tight">A descargar</p>
        <p class="text-lg font-extrabold leading-tight" x-text="totales.registros"></p>
        <p class="text-[10px] leading-tight" :class="totales.excluidos ? 'font-semibold text-amber-700' : 'text-slate-400'"
           x-text="totales.excluidos ? totales.excluidos + ' no se llevan' : 'de {{ count($comprobantes) }}'"></p>
        <p x-show="totales.en_dolares" class="text-[10px] leading-tight font-semibold text-amber-700" x-text="totales.en_dolares + ' en dólares (con su TC)'"></p>
    </div>
    @foreach ($tarjetas as [$campo, $texto, $color])
        <div class="{{ $caja }}">
            <p class="text-[11px] font-semibold text-slate-500 leading-tight">{{ $texto }}</p>
            <p class="text-lg font-extrabold leading-tight whitespace-nowrap {{ $color }}" x-text="soles(totales.{{ $campo }})"></p>
            <template x-if="totales.no_llevan && totales.no_llevan.{{ $campo }}">
                <div class="text-[10px] leading-tight">
                    <p class="font-semibold text-amber-700" x-text="'− ' + soles(totales.no_llevan.{{ $campo }}) + ' no se llevan'"></p>
                    <p class="text-slate-400" x-text="'SUNAT: ' + soles(totales.{{ $campo }} + totales.no_llevan.{{ $campo }})"></p>
                </div>
            </template>
        </div>
    @endforeach
    <button type="button" @click="filtro = filtro === 'descuadre' ? 'todos' : 'descuadre'" class="{{ $caja }} {{ $enLinea ? '' : 'ring-2' }}" title="Clic para ver solo esos"
            :class="filtro === 'descuadre' ? '{{ $enLinea ? 'bg-indigo-50 shadow-[inset_0_-3px_0_#6366f1]' : 'ring-rose-500' }}' : '{{ $enLinea ? 'hover:bg-slate-50' : 'ring-transparent' }}'">
        <p class="text-[11px] font-semibold text-slate-500 leading-tight">No cuadran / IGV mal</p>
        <p class="text-lg font-extrabold leading-tight" :class="totales.descuadrados ? 'text-rose-600' : 'text-emerald-600'" x-text="totales.descuadrados || '✔ 0'"></p>
    </button>
</div>

{{--
    Títulos de las columnas de la lista (fijos arriba al bajar): cada comprobante ya no repite sus títulos en pantallas
    grandes. Las columnas son las mismas de dbf_fila (si cambia una, cambiar la otra). Variable: $compras
--}}
@php
    $titulos = $compras
        ? ['B.I. gravadas', 'IGV 1', 'B.I. grav. y no grav.', 'IGV 2', 'B.I. no gravadas', 'IGV 3', 'No gravado', 'Otros / ISC', 'Total', 'F. pago', 'Cta. cargo', 'C. costo', 'Cta. abono']
        : ['Gravada', 'IGV', 'Exonerada', 'Inafecta', 'Exportación', 'ISC', 'ICBPER', 'Otros', 'Total', 'Cta. cargo', 'Cta. abono', 'Cta. cancelación'];
@endphp
<div class="hidden lg:block sticky top-0 z-20 pt-1 bg-gray-100">
    <div class="grid {{ $compras ? 'lg:grid-cols-[repeat(9,minmax(0,1fr))_minmax(6.5rem,1.2fr)_repeat(3,minmax(0,1fr))]' : 'lg:grid-cols-[repeat(12,minmax(0,1fr))]' }} gap-2 px-4 py-2 rounded-xl bg-slate-800 text-[11px] font-semibold text-white shadow">
        @foreach ($titulos as $t)<span class="truncate" title="{{ $t }}">{{ $t }}</span>@endforeach
    </div>
</div>

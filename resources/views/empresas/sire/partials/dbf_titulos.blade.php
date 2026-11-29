{{--
    Títulos de las columnas de la lista (fijos arriba al bajar): cada comprobante ya no repite sus títulos en pantallas
    grandes. Las columnas son las mismas de dbf_fila (si cambia una, cambiar la otra). Variable: $compras
--}}
@php
    $titulos = $compras
        ? \App\Support\Contabilidad\SireDbf::TITULOS['compras']
        : \App\Support\Contabilidad\SireDbf::TITULOS['ventas'];
@endphp
<div class="hidden lg:block sticky lg:-top-6 z-20 pb-1 bg-gray-100">
    <div class="grid {{ $compras ? 'lg:grid-cols-[repeat(9,minmax(0,1fr))_minmax(4.75rem,0.8fr)_repeat(3,minmax(0,1fr))]' : 'lg:grid-cols-[repeat(12,minmax(0,1fr))]' }} gap-2 px-4 py-1.5 rounded-b-xl bg-slate-800 text-[11px] font-semibold leading-tight text-white shadow items-end">
        @foreach ($titulos as $t)<span>{{ $t }}</span>@endforeach
    </div>
</div>

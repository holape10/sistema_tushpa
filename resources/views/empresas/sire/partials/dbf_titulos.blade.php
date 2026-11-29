{{--
    Títulos de las columnas de la lista (fijos arriba al bajar): cada comprobante ya no repite sus títulos en pantallas
    grandes. Las columnas son las mismas de dbf_fila (si cambia una, cambiar la otra). Variable: $compras
    Compras: como el Registro de Compras, cada destino del crédito fiscal con su B.I. e I.G.V debajo.
--}}
<div class="hidden lg:block sticky lg:-top-6 z-20 pb-1 bg-gray-100">
    @if ($compras)
        <div class="grid lg:grid-cols-[repeat(9,minmax(0,1fr))_minmax(4.75rem,0.8fr)_repeat(3,minmax(0,1fr))] gap-x-2 gap-y-1 px-4 py-1.5 rounded-b-xl bg-slate-800 text-[10px] font-semibold leading-tight text-white text-center shadow">
            @foreach (\App\Support\Contabilidad\SireDbf::TITULOS['compras_destinos'] as $destino)
                <span class="col-span-2 flex items-center justify-center border-b border-white/30 pb-1">{{ $destino }}</span>
            @endforeach
            @foreach (\App\Support\Contabilidad\SireDbf::TITULOS['compras'] as $t)
                <span class="row-span-2 flex items-center justify-center">{{ $t }}</span>
            @endforeach
            @for ($i = 0; $i < 3; $i++)<span>B.I.</span><span>I.G.V</span>@endfor
        </div>
    @else
        <div class="grid lg:grid-cols-[repeat(12,minmax(0,1fr))] gap-2 px-4 py-1.5 rounded-b-xl bg-slate-800 text-[11px] font-semibold leading-tight text-white shadow items-end">
            @foreach (\App\Support\Contabilidad\SireDbf::TITULOS['ventas'] as $t)<span>{{ $t }}</span>@endforeach
        </div>
    @endif
</div>

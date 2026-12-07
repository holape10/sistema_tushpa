@extends('layouts.app')
@section('title', 'Ventas con detalle')

@php
    $tipos = ['01' => 'Factura', '03' => 'Boleta', '07' => 'N. Crédito', '08' => 'N. Débito', '12' => 'Ticket'];
    $nombrePeriodo = \Carbon\Carbon::createFromFormat('!Ym', $periodo)->locale('es')->translatedFormat('F Y');
    $compras = false;
    $total = count($dbf);
    $faltan = $total - $conDetalle;
@endphp

@section('content')
<div class="w-full space-y-4" x-data="Object.assign(sireDbf(@js($totales)), { subiendo: false })">

    {{-- Pestañas del SIRE --}}
    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('sire.index', ['ventas', 'periodo' => $periodo]) }}" class="px-4 h-10 inline-flex items-center rounded-xl text-sm font-bold bg-white text-slate-600 hover:bg-slate-50">Ventas (RVIE)</a>
        <a href="{{ route('sire.index', ['compras', 'periodo' => $periodo]) }}" class="px-4 h-10 inline-flex items-center rounded-xl text-sm font-bold bg-white text-slate-600 hover:bg-slate-50">Compras (RCE)</a>
        <a href="{{ route('sire.detalle', ['periodo' => $periodo]) }}" class="px-4 h-10 inline-flex items-center rounded-xl text-sm font-bold bg-white text-slate-600 hover:bg-slate-50">Compras con detalle</a>
        <span class="px-4 h-10 inline-flex items-center rounded-xl text-sm font-bold bg-indigo-600 text-white">Ventas con detalle</span>
        {{-- Contabilidad (DBF): ya no se usa (todo se revisa y descarga en Compras y Ventas con detalle)
        <a href="{{ route('sire.dbf', ['periodo' => $periodo]) }}" class="px-4 h-10 inline-flex items-center rounded-xl text-sm font-bold bg-white text-slate-600 hover:bg-slate-50">Contabilidad (DBF)</a>
        --}}
    </div>

    {{-- Periodo, subir XML y descargas --}}
    <section class="bg-white rounded-2xl shadow-sm p-3 space-y-3">
        <div class="flex flex-wrap items-end gap-3">
            <form method="GET">
                <label class="text-xs font-semibold text-slate-500">Periodo
                    <input type="month" value="{{ substr($periodo, 0, 4) }}-{{ substr($periodo, 4, 2) }}"
                           onchange="this.form.periodo.value = this.value.replace('-', ''); this.form.submit()" class="block mt-1 h-9 rounded-lg border-slate-300 text-sm">
                    <input type="hidden" name="periodo" value="{{ $periodo }}">
                </label>
            </form>
            <form method="POST" action="{{ route('sire.ventas.detalle.subir', ['periodo' => $periodo]) }}" enctype="multipart/form-data" class="flex flex-1 flex-wrap items-end gap-2 min-w-[280px]"
                  @submit="subiendo = true">
                @csrf
                <label class="flex-1 min-w-[240px] text-xs font-semibold text-slate-500">XML de tus ventas (sueltos o en un .zip) <span class="font-normal text-slate-400">· opcional</span>
                    <input type="file" name="archivos[]" multiple accept=".xml,.zip" required
                           class="block w-full mt-1 text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:font-semibold file:text-indigo-700">
                </label>
                <button class="h-9 px-4 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-bold disabled:opacity-50" :disabled="subiendo">
                    <span x-text="subiendo ? 'Leyendo XML…' : 'Subir XML'"></span>
                </button>
            </form>
        </div>

        @if ($propuesta)
            <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                <a href="{{ route('sire.dbf.descargar', ['ventas', 'periodo' => $periodo]) }}"
                   @click="if (totales.descuadrados) { $event.preventDefault(); tushpaAviso('Hay ' + totales.descuadrados + ' comprobante(s) que no cuadran o tienen el IGV en otra casilla: corrígelos o no los lleves.', false); }"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white">⬇ tienfact.dbf</a>
                <a href="{{ route('sire.dbf.asientos', ['ventas', 'periodo' => $periodo, 'archivo' => 'voucher.dbf']) }}"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100">⬇ voucher.dbf</a>
                <a href="{{ route('sire.dbf.asientos', ['ventas', 'periodo' => $periodo, 'archivo' => 'voucher.fpt']) }}"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100" title="Va junto con voucher.dbf (guarda la glosa)">⬇ voucher.fpt</a>
                <a href="{{ route('sire.dbf.asientos', ['ventas', 'periodo' => $periodo, 'archivo' => 'asiento5.dbf']) }}"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100">⬇ asiento5.dbf</a>
                <a href="{{ route('sire.dbf.asientos', ['ventas', 'periodo' => $periodo]) }}"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-indigo-600 hover:bg-indigo-700 text-white" title="tienfact + voucher + asiento5">📒 Todo en ZIP</a>
                <span class="hidden sm:block w-px h-6 bg-slate-200"></span>
                <a href="{{ route('sire.dbf.excel', ['ventas', 'periodo' => $periodo]) }}"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-white border border-emerald-600 text-emerald-700 hover:bg-emerald-50">⬇ Excel (DBF)</a>
                <a href="{{ route('sire.dbf.imprimir', ['ventas', 'periodo' => $periodo]) }}" target="_blank"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-white border border-slate-400 text-slate-700 hover:bg-slate-50">🖨 Imprimir</a>
                <a href="{{ route('sire.ventas.pdf_mes', ['periodo' => $periodo]) }}" title="Todas las ventas con XML del mes en un solo PDF"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-white border border-red-300 text-red-700 hover:bg-red-50">📄 PDF del mes</a>
                <a href="{{ route('sire.ventas.pdf_mes', ['periodo' => $periodo, 'zip' => 1]) }}" title="Un PDF por cada venta con XML, en un ZIP"
                   class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-white border border-red-300 text-red-700 hover:bg-red-50">🗂 ZIP de PDFs</a>
                @if (\App\Http\Controllers\SireDbfController::puedeRegistrar('ventas'))
                    {{-- Lo revisado pasa a la Contabilidad del sistema, con el mismo asiento de «Ver asiento» (lo ya registrado no se repite) --}}
                    <form method="POST" action="{{ route('sire.dbf.registrar', ['ventas', 'periodo' => $periodo]) }}" class="flex sm:ml-auto"
                          onsubmit="return confirm('¿Pasar los comprobantes revisados al Registro de Ventas de tu Contabilidad, con su asiento? Los que ya están registrados no se repiten.')">
                        @csrf
                        <button class="h-9 px-3 inline-flex items-center rounded-lg text-xs font-bold bg-white border border-indigo-600 text-indigo-700 hover:bg-indigo-50"
                                @click="if (totales.descuadrados) { $event.preventDefault(); tushpaAviso('Hay ' + totales.descuadrados + ' comprobante(s) que no cuadran: corrígelos o no los lleves.', false); }">📒 Pasar a mi Contabilidad</button>
                    </form>
                @endif
            </div>
        @endif
    </section>

    @unless ($propuesta)
        <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 text-sm">
            Primero trae la propuesta de ventas de <strong>{{ $nombrePeriodo }}</strong> desde SUNAT.
            <a href="{{ route('sire.index', ['ventas', 'periodo' => $periodo]) }}" class="font-bold underline">Ir a Ventas (RVIE)</a>
        </div>
    @else
        {{-- Todo el resumen en una franja: cuántos hay, con detalle, sin XML y lo que va al .dbf --}}
        <div class="bg-white rounded-xl shadow-sm flex flex-wrap divide-x divide-slate-100 overflow-hidden">
            <button type="button" @click="filtro = 'todos'" title="Comprobantes de la propuesta de SUNAT · clic para ver todos" class="flex-1 min-w-[7.5rem] px-3 py-1.5 text-left" :class="filtro === 'todos' ? 'bg-indigo-50 shadow-[inset_0_-3px_0_#6366f1]' : 'hover:bg-slate-50'">
            <p class="text-[11px] font-semibold text-slate-500 leading-tight">En SUNAT</p>
            <p class="text-lg font-extrabold leading-tight ">{{ $total }}</p>
        </button>
            <div class="flex-1 min-w-[7.5rem] px-3 py-1.5 text-left" title="Tienen su XML con el detalle de lo vendido">
            <p class="text-[11px] font-semibold text-slate-500 leading-tight">Con detalle</p>
            <p class="text-lg font-extrabold leading-tight text-emerald-600">{{ $conDetalle }}</p>
        </div>
            <button type="button" @click="filtro = 'sinxml'" title="No es obligatorio: el XML sirve para ver qué se vendió · clic para verlos" class="flex-1 min-w-[7.5rem] px-3 py-1.5 text-left" :class="filtro === 'sinxml' ? 'bg-indigo-50 shadow-[inset_0_-3px_0_#6366f1]' : 'hover:bg-slate-50'">
            <p class="text-[11px] font-semibold text-slate-500 leading-tight">Sin XML</p>
            <p class="text-lg font-extrabold leading-tight {{ $faltan ? 'text-amber-600' : 'text-emerald-600' }}">{{ $faltan }}</p>
            <p class="text-[10px] leading-tight text-slate-400">no obligatorio</p>
        </button>
            @include('empresas.sire.partials.dbf_resumen', ['comprobantes' => $dbf, 'enLinea' => true])
        </div>
        @include('empresas.sire.partials.correlativos_faltantes', ['comprobantes' => $dbf])
        @include('empresas.sire.partials.dbf_cuentas_todos')

        <div class="flex flex-wrap items-center gap-2 text-sm">
            @foreach (['todos' => 'Todos', 'descuadre' => 'No cuadran / IGV mal', 'excluidos' => 'No se llevan', 'sinxml' => 'Sin detalle (XML)'] as $valor => $texto)
                <button type="button" @click="filtro = '{{ $valor }}'" class="px-3 h-8 rounded-full font-semibold"
                        :class="filtro === '{{ $valor }}' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600'">{{ $texto }}</button>
            @endforeach
            @include('empresas.sire.partials.agregar_comprobante', ['libro' => 'ventas'])
            <span class="text-xs text-slate-400 ml-auto">Los cambios se guardan solos · desmarca «Llevar» lo que no va al .dbf.</span>
        </div>

        @include('empresas.sire.partials.dbf_titulos')
        <div class="space-y-1">
            @forelse ($dbf as $c)
                @include('empresas.sire.partials.dbf_fila')
            @empty
                <div class="bg-white rounded-2xl shadow-sm p-8 text-center text-slate-500">La propuesta de {{ $nombrePeriodo }} no tiene comprobantes.</div>
            @endforelse
        </div>
    @endunless
</div>

@include('empresas.sire.partials.dbf_js')
@endsection

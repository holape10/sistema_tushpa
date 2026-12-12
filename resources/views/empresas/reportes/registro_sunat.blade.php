@extends('layouts.app')
@section('title', $formato)
@section('content')
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    {{-- Registro de Ventas (14.1) o de Compras (8.1): las mismas columnas que el PDF y el Excel --}}
    @php
        [$arriba, $abajo] = \App\Support\Contabilidad\RegistrosSunat::cabecera($columnas);
        $monto = fn ($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2);
        $meses = collect(range(0, 23))->map(fn ($n) => now()->startOfMonth()->subMonthsNoOverflow($n));
    @endphp

    <nav class="flex gap-1 overflow-x-auto bg-white rounded-2xl shadow-sm p-1 mb-4">
        @foreach ($otros as $k => [$t, $g, $d, $i])
            <a href="{{ route('reportes.ver', $k) }}"
               class="flex items-center gap-2 px-3 py-2 rounded-xl text-xs font-semibold whitespace-nowrap {{ $k === $clave ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-indigo-50' }}"><i class="fas {{ $i }}"></i>{{ $t }}</a>
        @endforeach
    </nav>

    <form method="GET" class="bg-white rounded-2xl shadow-sm p-4 mb-4 flex flex-wrap items-end gap-3">
        <label class="text-sm">Periodo
            <select name="mes" onchange="this.form.submit()" class="block rounded-lg border-gray-300 text-sm">
                @foreach ($meses as $m)<option value="{{ $m->format('Y-m') }}" @selected($mes === $m->format('Y-m'))>{{ mb_strtoupper($m->locale('es')->translatedFormat('F Y')) }}</option>@endforeach
            </select></label>
        <div class="flex gap-2 ml-auto">
            <a href="{{ request()->fullUrlWithQuery(['mes' => $mes, 'formato' => 'excel']) }}" class="px-4 py-2 rounded-xl bg-green-600 text-white text-sm font-semibold hover:bg-green-700"><i class="fas fa-file-excel"></i> Excel</a>
            <a href="{{ request()->fullUrlWithQuery(['mes' => $mes, 'formato' => 'pdf']) }}" class="px-4 py-2 rounded-xl bg-rose-600 text-white text-sm font-semibold hover:bg-rose-700"><i class="fas fa-file-pdf"></i> PDF</a>
        </div>
    </form>

    <div class="bg-white rounded-2xl shadow-sm overflow-hidden">
        <div class="px-4 py-3 border-b text-xs text-gray-600 space-y-0.5">
            <p class="font-bold text-gray-800 text-sm">{{ $formato }}</p>
            <p>PERIODO: {{ $periodo }} · RUC: {{ $empresa->IdEmpresa ?? '' }} · {{ $empresa->NomEmpresa ?? '' }} · {{ $registros }} registro(s)</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-[11px]">
                <thead class="bg-gray-50 text-gray-600 uppercase">
                    <tr>@foreach ($arriba as [$t, $col, $fil])<th colspan="{{ $col }}" rowspan="{{ $fil }}" class="px-2 py-1.5 border text-center font-semibold">{{ $t }}</th>@endforeach</tr>
                    <tr>@foreach ($abajo as $t)<th class="px-2 py-1 border text-center font-semibold">{{ $t }}</th>@endforeach</tr>
                </thead>
                <tbody>
                    @forelse ($bloques as $bloque)
                        @foreach ($bloque['filas'] as $f)
                            <tr class="border-b hover:bg-gray-50">
                                @foreach ($columnas as $k => [, , $esMonto])
                                    <td class="px-2 py-1 whitespace-nowrap {{ $esMonto ? 'text-right' : '' }} {{ $k === 'nombre' && $f['anulado'] ? 'tracking-widest text-gray-400' : '' }}">{{ $esMonto ? $monto($f[$k] ?? null) : ($f[$k] ?? '') }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                        @if ($bloque['titulo'] !== '')
                            <tr class="bg-gray-50 font-bold border-y-2">
                                @foreach ($columnas as $k => [, , $esMonto])<td class="px-2 py-1.5 text-right whitespace-nowrap">{{ $k === 'nombre' ? $bloque['titulo'] : ($esMonto ? $monto($bloque['totales'][$k] ?: '') : '') }}</td>@endforeach
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="{{ count($columnas) }}" class="px-4 py-10 text-center text-gray-400">Sin comprobantes en el periodo.</td></tr>
                    @endforelse
                </tbody>
                @if ($registros)
                    <tfoot class="bg-indigo-50 font-black">
                        <tr>@foreach ($columnas as $k => [, , $esMonto])<td class="px-2 py-2 text-right whitespace-nowrap">{{ $k === 'nombre' ? ($tipo === 'ventas' ? 'Total Venta S/.' : 'Total Compra S/.') : ($esMonto ? $monto($totales[$k] ?: '') : '') }}</td>@endforeach</tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
@endsection

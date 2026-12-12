{{-- Registro de Ventas (14.1) o de Compras (8.1) en A4 horizontal, como el formato impreso: cabecera en cada página --}}
@php
    [$arriba, $abajo] = \App\Support\Contabilidad\RegistrosSunat::cabecera($columnas);
    $monto = fn ($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $formato }}</title>
    <style>
        @page { margin: 30mm 8mm 10mm 8mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 6.3px; color: #000; }
        .cab { position: fixed; top: -24mm; left: 0; right: 0; font-size: 9px; }
        .cab p { margin: 0 0 2px; }
        .pag { position: absolute; right: 0; top: 0; }
        .pag:after { content: "Pág. " counter(page); }
        table { width: 100%; border-collapse: collapse; }
        thead th { border: 0.6px solid #000; padding: 2px 1px; font-weight: normal; text-align: center; text-transform: uppercase; font-size: 5.8px; }
        td { padding: 1.5px 2px; white-space: nowrap; }
        .r { text-align: right; }
        .sub td { border-top: 0.8px solid #000; border-bottom: 0.8px solid #000; padding: 4px 2px; }
        .anulado { letter-spacing: 2px; }
    </style>
</head>
<body>
    <div class="cab">
        <span class="pag"></span>
        <p>{{ $formato }}</p>
        <p>PERIODO: {{ $periodo }}</p>
        <p>RUC: {{ $empresa->IdEmpresa ?? '' }}</p>
        <p>APELLIDOS Y NOMBRES, DENOMINACIÓN O RAZÓN SOCIAL: {{ mb_strtoupper($empresa->NomEmpresa ?? '') }}</p>
    </div>
    <table>
        <thead>
            <tr>@foreach ($arriba as [$t, $col, $fil])<th colspan="{{ $col }}" rowspan="{{ $fil }}">{{ $t }}</th>@endforeach</tr>
            <tr>@foreach ($abajo as $t)<th>{{ $t }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @if (! $registros)
                <tr><td colspan="{{ count($columnas) }}" style="text-align:center; letter-spacing:3px; padding:6px">SIN OPERACIONES</td></tr>
            @endif
            @foreach ($bloques as $bloque)
                @foreach ($bloque['filas'] as $f)
                    <tr>@foreach ($columnas as $k => [, , $esMonto])<td class="{{ $esMonto ? 'r' : '' }} {{ $k === 'nombre' && $f['anulado'] ? 'anulado' : '' }}">{{ $esMonto ? $monto($f[$k] ?? null) : ($k === 'nombre' ? mb_substr((string) $f[$k], 0, 30) : ($f[$k] ?? '')) }}</td>@endforeach</tr>
                @endforeach
                @if ($bloque['titulo'] !== '')
                    <tr class="sub">@foreach ($columnas as $k => [, , $esMonto])<td class="r">{{ $k === 'nombre' ? $bloque['titulo'] : ($esMonto ? $monto($bloque['totales'][$k] ?: '') : '') }}</td>@endforeach</tr>
                @endif
            @endforeach
            <tr class="sub">@foreach ($columnas as $k => [, , $esMonto])<td class="r">{{ $k === 'nombre' ? $etiqueta_total : ($esMonto ? $monto($totales[$k] ?: ($k === 'total' ? 0 : '')) : '') }}</td>@endforeach</tr>
        </tbody>
    </table>
</body>
</html>

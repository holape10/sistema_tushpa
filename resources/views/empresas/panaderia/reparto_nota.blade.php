<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reparto N° {{ $r->id }}</title>
    <style>
        @page { margin: 4mm; }
        body { font-family: Arial, sans-serif; font-size: 12px; width: 72mm; margin: 0 auto; color: #000; }
        h1 { font-size: 14px; text-align: center; margin: 4px 0; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { padding: 3px 0; text-align: left; }
        th { border-bottom: 1px dashed #000; font-size: 11px; }
        .d { text-align: right; }
        .total { border-top: 1px dashed #000; font-weight: bold; font-size: 13px; }
        .firma { margin-top: 36px; border-top: 1px solid #000; text-align: center; font-size: 11px; padding-top: 2px; }
        @media print { .no { display: none; } }
    </style>
</head>
<body onload="window.print()">
    @php
        $num = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
        $liquidado = $r->estado === 'LIQUIDADO';
    @endphp
    <p style="text-align:center;font-weight:bold">{{ $empresa->nombre_comercial ?? '' }}</p>
    @if (! empty($empresa->direccion))<p style="text-align:center">{{ $empresa->direccion }}</p>@endif
    <h1>NOTA DE REPARTO N° {{ $r->id }}</h1>
    @if ($r->estado === 'ANULADO')<p style="text-align:center;font-weight:bold">ANULADO</p>@endif
    <p><b>Bodega:</b> {{ $r->clinom }}</p>
    @if ($r->clidir && $r->clidir !== '--')<p>{{ $r->clidir }}</p>@endif
    <p><b>Fecha:</b> {{ \Carbon\Carbon::parse($r->fecha)->format('d/m/Y') }} · {{ \App\Support\Panaderia::TURNOS[$r->turno] ?? $r->turno }}</p>
    @if ($r->repartidor)<p><b>Repartidor:</b> {{ $r->repartidor }}</p>@endif
    <table>
        <thead><tr><th>Pan</th><th class="d">Cant.</th>@if ($liquidado)<th class="d">Dev.</th>@endif<th class="d">P.U.</th><th class="d">Total</th></tr></thead>
        <tbody>
            @foreach ($detalle as $d)
                @php $cantidad = $liquidado ? $d->llevado - $d->devuelto - $d->malogrado : $d->llevado; @endphp
                <tr><td>{{ $d->pronom }}</td><td class="d">{{ $num($d->llevado) }}</td>
                    @if ($liquidado)<td class="d">{{ $num($d->devuelto + $d->malogrado) }}</td>@endif
                    <td class="d">{{ number_format((float) $d->precio, 2) }}</td><td class="d">{{ number_format($cantidad * (float) $d->precio, 2) }}</td></tr>
            @endforeach
            <tr><td class="total" colspan="{{ $liquidado ? 4 : 3 }}">TOTAL S/</td><td class="total d">{{ number_format((float) $r->importe, 2) }}</td></tr>
        </tbody>
    </table>
    @if ($r->observacion)<p style="margin-top:6px">{{ $r->observacion }}</p>@endif
    <div class="firma">Recibí conforme</div>
    <p class="no" style="text-align:center;margin-top:12px"><button onclick="window.print()">Imprimir</button></p>
</body>
</html>

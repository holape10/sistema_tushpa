@php
    $f = fn ($n) => number_format((float) $n, 2);
    $total = $ventas->sum('saldo');
    $fecha = \Carbon\Carbon::parse($hasta)->format('d/m/Y');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consumos de {{ $nombre }}</title>
    <style>
        @page { size: A4; margin: 12mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #111827; background: #e5e7eb; margin: 0; padding: 16px; }
        .hoja { max-width: 190mm; margin: 0 auto; background: #fff; padding: 10mm; border: 1px solid #d1d5db; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { background: #f3f4f6; text-align: left; padding: 6px; font-size: 11px; border-bottom: 1px solid #9ca3af; }
        td { padding: 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .r { text-align: right; white-space: nowrap; }
        .tot td { font-weight: bold; font-size: 14px; border-top: 2px solid #111827; }
        .firma { margin: 60px auto 0; width: 60%; text-align: center; border-top: 1px solid #111; padding-top: 4px; }
        .acciones { text-align: center; margin-bottom: 14px; }
        .acciones button { padding: 10px 20px; border: 0; border-radius: 6px; background: #4f46e5; color: #fff; font-weight: bold; cursor: pointer; }
        @media print { body { background: #fff; padding: 0; } .acciones { display: none; } .hoja { border: 0; max-width: none; padding: 0; } }
    </style>
</head>
<body>
<div class="acciones"><button onclick="window.print()">IMPRIMIR</button></div>
<div class="hoja">
    <p>{{ $empresa }}</p>
    <h1>CONSUMOS AL CRÉDITO</h1>
    <p><b>{{ mb_strtoupper($nombre) }}</b> · DNI {{ $trabajador->emp_num_doc }}</p>
    <p>Pendiente al {{ $fecha }}</p>
    <table>
        <tr><th>Fecha</th><th>Comprobante</th><th>Consumo</th><th class="r">Total</th><th class="r">Por descontar</th></tr>
        @forelse ($ventas as $v)
            <tr>
                <td>{{ \Carbon\Carbon::parse($v->fecha)->format('d/m/Y') }}</td>
                <td>{{ $v->serdoc }}-{{ $v->numdoc }}<br><small>{{ $v->sucursal }}</small></td>
                <td>{{ $v->productos }}</td>
                <td class="r">{{ $f($v->total) }}</td>
                <td class="r">{{ $f($v->saldo) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" style="text-align:center">Sin consumos pendientes.</td></tr>
        @endforelse
        <tr class="tot"><td colspan="4">TOTAL POR DESCONTAR</td><td class="r">S/ {{ $f($total) }}</td></tr>
    </table>
    <p style="margin-top:16px">Autorizo que S/ {{ $f($total) }} se descuente de mi pago.</p>
    <div class="firma">{{ mb_strtoupper($nombre) }}<br>DNI {{ $trabajador->emp_num_doc }}</div>
</div>
</body>
</html>

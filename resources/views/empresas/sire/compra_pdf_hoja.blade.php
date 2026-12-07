{{--
    Comprobante de compra en PDF (Dompdf), armado con lo que dice su XML. Mismo diseño que el A4 de ventas (cabecera,
    recuadro azul con RUC y número, adquiriente, detalle, SON + QR y totales), con el proveedor como emisor.
    Variables: $x (compras_xml o ventas_xml), $lineas, $numero y, o $comprador (Empresa: es una compra), o $emisor y $receptor (una venta)
--}}
@php
    $tdodes = ['01' => 'FACTURA ELECTRÓNICA', '03' => 'BOLETA DE VENTA ELECTRÓNICA', '07' => 'NOTA DE CRÉDITO ELECTRÓNICA',
        '08' => 'NOTA DE DÉBITO ELECTRÓNICA'][$x->tipo] ?? 'COMPROBANTE '.$x->tipo;
    $mon = $x->moneda === 'USD' ? '$' : 'S/';
    $gravada = round($lineas->filter(fn ($l) => (float) $l->igv != 0)->sum('base'), 2);
    $noGravada = round($lineas->filter(fn ($l) => (float) $l->igv == 0)->sum('base'), 2);
    $cant = fn ($n) => rtrim(rtrim(number_format($n, 3), '0'), '.');
    // Compra: emite el proveedor y recibe la empresa. Venta: emite la empresa y recibe su cliente
    $emisor ??= ['ruc' => (string) $x->ruc_emisor, 'nombre' => $x->razon_emisor ?: 'RUC '.$x->ruc_emisor, 'nota' => 'Proveedor · comprobante recibido'];
    $receptor ??= ['doc' => (string) $x->IdEmpresa, 'nombre' => (string) ($comprador->NomEmpresa ?? ''), 'direccion' => (string) ($comprador->DirEmpresa ?? '')];
    $tipoDocReceptor = strlen($receptor['doc']) === 11 ? 'RUC' : 'DOC.';
    $qr = \App\Support\Sunat\CodigoQr::svg((object) ['IdEmpresa' => $emisor['ruc'], 'tdocod' => $x->tipo, 'serdoc' => $x->serie, 'numdoc' => $x->numero,
        'ccaigv' => $x->igv, 'ccaitv' => $x->total, 'ccafem' => $x->fecha, 'tdicod' => strlen($receptor['doc']) === 11 ? '6' : '1', 'ccandi' => $receptor['doc']], 110);
@endphp
<div class="a4">
    <table class="cab">
        <tr>
            <td style="width:64%">
                <div class="empresa">{{ $emisor['nombre'] }}</div>
                <div class="info">{{ $emisor['nota'] }}</div>
            </td>
            <td style="width:36%">
                <div class="numeracion">
                    <div class="ruc">RUC {{ $emisor['ruc'] }}</div>
                    <div class="tipo">{{ $tdodes }}</div>
                    <div class="num">{{ $numero }}</div>
                </div>
            </td>
        </tr>
    </table>

    <div class="cliente">
        <span class="lbl">Razón Social:</span> {{ $receptor['nombre'] ?: '-' }}<br>
        <span class="lbl">{{ $tipoDocReceptor }}:</span> {{ $receptor['doc'] ?: '-' }}<br>
        <span class="lbl">Dirección:</span> {{ $receptor['direccion'] ?: '-' }}
    </div>

    <div class="caja">
        <table>
            <tr><th>Fecha Emisión</th><th>Moneda</th><th>Líneas</th></tr>
            <tr>
                <td>{{ $x->fecha ? \Carbon\Carbon::parse($x->fecha)->format('d-m-Y') : '-' }}</td>
                <td>{{ $x->moneda === 'USD' ? 'DÓLARES' : 'SOLES' }}</td>
                <td>{{ $lineas->count() }}</td>
            </tr>
        </table>
    </div>

    <table class="det">
        <thead><tr><th style="width:10%">CANT.</th><th style="width:48%">DESCRIPCIÓN</th><th style="width:10%">U.D.M</th><th style="width:16%">V. UNIT.</th><th style="width:16%">VALOR</th></tr></thead>
        <tbody>
            @foreach ($lineas as $i => $l)
                <tr class="{{ $i % 2 ? 'par' : '' }}">
                    <td class="c">{{ $cant($l->cantidad) }}</td>
                    <td>{{ $l->descripcion }}@if ($l->codigo)<br><span style="color:#6b7280">Cód. {{ $l->codigo }}</span>@endif</td>
                    <td class="c">{{ $l->unidad }}</td>
                    <td class="r">{{ number_format($l->precio, 2) }}</td>
                    <td class="r">{{ number_format($l->base, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @php
        $filas = [];
        if ($gravada) { $filas[] = ['OP. GRAVADA', $gravada]; }
        if ($noGravada) { $filas[] = ['OP. NO GRAVADA', $noGravada]; }
        $filas[] = ['IGV', (float) $x->igv];
        $n = count($filas) + 1;
    @endphp
    <table class="tot">
        @foreach ($filas as $k => [$etiqueta, $monto])
            <tr>
                @if ($k === 0)
                    <td rowspan="{{ $n }}" style="width:28%; border-right:2px solid #8f969e; vertical-align:top; padding:10px">
                        <div class="letras">{{ \App\Support\Sunat\NumeroLetras::convertir((float) $x->total) }}</div>
                        <div class="c"><img src="data:image/svg+xml;base64,{{ base64_encode($qr) }}" style="width:85px; height:85px"></div>
                    </td>
                    <td rowspan="{{ $n }}" style="width:40%; border-right:2px solid #8f969e; vertical-align:middle; padding:10px" class="c">
                        <div class="representacion">REPRESENTACIÓN DE LA {{ $tdodes }} SEGÚN SU XML</div>
                    </td>
                @endif
                <td class="tt lbl" style="width:14%; white-space:nowrap; padding-left:10px">{{ $etiqueta }}</td>
                <td class="tt" style="width:6%">{{ $mon }}</td>
                <td class="tt r" style="width:12%; padding-right:10px">{{ number_format($monto, 2) }}</td>
            </tr>
        @endforeach
        <tr class="final">
            <td class="tt" style="white-space:nowrap; padding-left:10px">IMPORTE TOTAL</td>
            <td class="tt">{{ $mon }}</td>
            <td class="tt r" style="padding-right:10px">{{ number_format($x->total, 2) }}</td>
        </tr>
    </table>

    <div class="pie">
        Documento generado por {{ config('marca.nombre') }} con los datos del XML que el proveedor envió a SUNAT. No reemplaza al comprobante original del emisor.<br>
        Consúltalo en SUNAT: RUC {{ $emisor['ruc'] }} · {{ $numero }}
    </div>
</div>

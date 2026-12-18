{{--
    Comprobante A4 con el diseño del sistema antiguo (logo, empresa, recuadro azul con RUC y número, cliente, fechas,
    detalle, SON + QR, totales y pie). Lo usan el PDF (Dompdf) y la vista A4 del navegador, para que salgan iguales.
    Solo tablas, colores sólidos y bordes: lo que Dompdf dibuja bien.
    Variables: $cab, $detalle, $empresa, $negocio, $tdodes, $paraPdf (true = rutas de archivo para Dompdf)
--}}
@php
    $numero = $cab->serdoc . '-' . str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT);
    $electronico = in_array($cab->tdocod, ['01', '03', '07', '08'], true);
    $esNota = in_array($cab->tdocod, ['07', '08'], true);
    $ruta = function (?string $archivo) use ($paraPdf) {
        if (!$archivo || !is_file(public_path($archivo))) {
            return null;
        }
        return $paraPdf ? public_path($archivo) : asset($archivo);
    };
    // A4: el logo a color de la empresa; el de la sucursal (a veces en blanco y negro para la ticketera) solo si la empresa no tiene
    $logo = $ruta($empresa->LogEmpresa ?? null) ?? $ruta($negocio->logo_suc ?? null);
    // QR de pago (Yape/Plin/banco) que la empresa sube en Editar empresa › QR de pago
    $qrPago = $ruta(\App\Support\QrPago::ruta((string) $cab->IdEmpresa));
    // Grande y legible en el espacio libre, con su forma (afiche alto o QR cuadrado): Moderno 260x230, Simple 220x170
    $qrMedidas = $qrPago ? \App\Support\QrPago::medidas((string) $cab->IdEmpresa, 260, 230) : null;
    $qrMedidasSimple = $qrPago ? \App\Support\QrPago::medidas((string) $cab->IdEmpresa, 220, 170) : null;
    $tipoDoc = \Illuminate\Support\Facades\DB::table('tipo_documento_identidad')->where('tdicod', $cab->tdicod)->value('tdides') ?: 'DOC.';
    $motivoNota = $esNota ? ($cab->tdocod === '07'
        ? \Illuminate\Support\Facades\DB::table('tipo_nota_credito')->where('nccod', $cab->tipnot)->value('ncdes')
        : \Illuminate\Support\Facades\DB::table('tipo_nota_debito')->where('ndcod', $cab->tipnot)->value('nddes')) : null;
    $qr = $electronico ? \App\Support\Sunat\CodigoQr::svg($cab, 110) : null;
    $cant = fn($n) => rtrim(rtrim(number_format($n, 3), '0'), '.');
    $mon = ($cab->moncod ?? 'PEN') === 'USD' ? '$' : 'S/';
    $fecha = fn($f) => $f ? \Carbon\Carbon::parse($f)->format('d-m-Y') : '-';
    // Con qué pagó (YAPE, PLIN, EFECTIVO…), debajo de la condición de pago; con varios medios, el monto de cada uno
    $mediosA4 = \Illuminate\Support\Facades\DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
        ->where('v.IdCpe_cabecera', $cab->IdCpe_cabecera)->whereNotNull('m.nom_med_pag')->get(['m.nom_med_pag', 'v.monto']);
    $mediosA4 = $mediosA4->count() > 1
        ? $mediosA4->map(fn ($m) => mb_strtoupper($m->nom_med_pag).' '.$mon.' '.number_format((float) $m->monto, 2))->implode(' · ')
        : mb_strtoupper((string) ($mediosA4->first()->nom_med_pag ?? ''));
@endphp
@if (($negocio->diseno_a4 ?? 'MODERNO') === 'SIMPLE')
    {{-- Diseño simple en blanco y negro (elegido en la sucursal) --}}
    @include('empresas.cobros.partials.a4_simple')
@else
<style>
    /* print-color-adjust: el navegador imprime los fondos (cabecera oscura, recuadro azul) aunque no esté marcado
       "Gráficos de fondo"; sin esto, en blanco y negro el comprobante sale casi vacío. Bordes oscuros para que se noten. */
    .a4, .a4 * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .a4 { font-family: 'DejaVu Sans', 'Segoe UI', Tahoma, sans-serif; color: #1f2937; font-size: 9px; }
    .a4 table { width: 100%; border-collapse: collapse; }
    .a4 .r { text-align: right; } .a4 .c { text-align: center; }
    .a4 .cab { background: #eef0f3; border-bottom: 3px solid #007bff; }
    .a4 .cab td { vertical-align: middle; padding: 10px; }
    .a4 .empresa { font-size: 17px; font-weight: bold; color: #2c3e50; }
    .a4 .razon { font-size: 10px; font-weight: bold; color: #4b5563; margin-top: 2px; }
    .a4 .info { font-size: 8.5px; color: #4b5563; line-height: 1.45; margin-top: 4px; }
    .a4 .numeracion { background: #fff; border: 2px solid #007bff; border-radius: 12px; text-align: center; padding: 10px 8px; }
    .a4 .numeracion .ruc { font-size: 11px; font-weight: bold; color: #495057; }
    .a4 .numeracion .tipo { background: #007bff; color: #fff; font-size: 11.5px; font-weight: bold; border-radius: 6px; padding: 8px 4px; margin: 7px 0; }
    .a4 .numeracion .num { font-size: 13px; font-weight: bold; color: #007bff; }
    .a4 .cliente { background: #f8f9fa; border-left: 4px solid #007bff; padding: 9px 12px; margin-top: 12px; line-height: 1.6; }
    .a4 .lbl { font-weight: bold; color: #2c3e50; }
    .a4 .caja { border: 2px solid #8f969e; border-radius: 10px; padding: 8px; margin-top: 10px; }
    .a4 .caja th { background: #6c757d; color: #fff; font-size: 8.5px; padding: 7px 6px; }
    .a4 .caja td { text-align: center; padding: 7px 6px; font-size: 8.5px; }
    .a4 .nc { border: 2px solid #8f969e; border-left: 5px solid #dc3545; border-radius: 10px; padding: 8px 12px; margin-top: 10px; }
    .a4 .nc .titulo { color: #dc3545; font-weight: bold; font-size: 8.5px; text-transform: uppercase; border-bottom: 1px solid #f1f3f5; padding-bottom: 4px; margin-bottom: 4px; }
    .a4 .nc .k { display: block; color: #6c757d; font-size: 7.5px; font-weight: bold; text-transform: uppercase; }
    .a4 .nc .v { font-weight: bold; font-size: 9px; }
    .a4 .det { margin-top: 12px; border: 2px solid #8f969e; }
    .a4 .det th { background: #495057; color: #fff; font-size: 9.5px; padding: 9px 6px; text-align: center; }
    .a4 .det td { padding: 8px 6px; font-size: 8.5px; border-right: 1px solid #aeb5bd; border-bottom: 1px solid #aeb5bd; }
    .a4 .det tr.par td { background: #f8f9fa; }
    .a4 .tot { margin-top: 14px; border: 2px solid #8f969e; }
    .a4 .letras { background: #f8f9fa; border-left: 4px solid #007bff; border-radius: 6px; padding: 7px; font-size: 8px; margin-bottom: 8px; }
    .a4 .tot td.tt { background: #f1f3f5; padding: 6px 4px; font-size: 9px; border-bottom: 1px solid #aeb5bd; vertical-align: middle; }
    .a4 .tot tr.final td.tt { border-bottom: 2px solid #007bff; font-weight: bold; color: #007bff; font-size: 10.5px; }
    .a4 .representacion { background: #6c757d; color: #fff; font-weight: bold; font-size: 8px; border-radius: 6px; padding: 7px; text-align: center; margin-top: 8px; }
    .a4 .pie { background: #f1f3f5; border-radius: 6px; padding: 10px; text-align: center; font-size: 7.5px; color: #4b5563; margin-top: 14px; }
    .a4 .pie a { color: #007bff; font-weight: bold; text-decoration: none; }
    .a4 .anulado { border: 2px solid #dc3545; color: #dc3545; font-weight: bold; text-align: center; padding: 6px; margin-top: 10px; border-radius: 6px; }
</style>

<div class="a4">
    {{-- Cabecera --}}
    <table class="cab">
        <tr>
            <td style="width:23%">@if ($logo)<img src="{{ $logo }}" style="max-width:140px; max-height:90px">@endif</td>
            <td style="width:45%" class="c">
                @if (!empty($negocio->nombre_comercial) && $negocio->nombre_comercial !== ($empresa->NomEmpresa ?? ''))
                    <div class="empresa">{{ $negocio->nombre_comercial }}</div>
                    <div class="razon">{{ $empresa->NomEmpresa ?? '' }}</div>
                @else
                    <div class="empresa">{{ $empresa->NomEmpresa ?? '' }}</div>
                @endif
                <div class="info">
                    @if (!empty($negocio->cabecera_a4)){!! nl2br(e($negocio->cabecera_a4)) !!}<br>@endif
                    {{-- Si las líneas extra ya traen la dirección de la sucursal, no se repite --}}
                    @unless (!empty($negocio->cabecera_a4) && !empty($negocio->direccion) && str_contains(mb_strtoupper($negocio->cabecera_a4), mb_strtoupper($negocio->direccion))){{ $negocio->direccion ?? '' }}<br>@endunless
                    @if (!empty($negocio->departamento)){{ $negocio->departamento }} - {{ $negocio->provincia }} - {{ $negocio->distrito }}<br>@endif
                    @if (!empty($negocio->telefono)){{ $negocio->telefono }}@endif
                    @if (!empty($negocio->correo)) &nbsp; {{ $negocio->correo }}@endif
                </div>
                @if (!empty($negocio->giro_a4))<div class="info" style="font-style:italic">{!! nl2br(e($negocio->giro_a4)) !!}</div>@endif
            </td>
            <td style="width:32%">
                <div class="numeracion">
                    <div class="ruc">RUC {{ $cab->IdEmpresa }}</div>
                    <div class="tipo">{{ $tdodes }}</div>
                    <div class="num">{{ $numero }}</div>
                </div>
            </td>
        </tr>
    </table>

    {{-- Cliente --}}
    <div class="cliente">
        <span class="lbl">Razón Social:</span> {{ $cab->ccanom }}
        @if (!empty($cab->clicorcli)) &nbsp;&nbsp;&nbsp; <span class="lbl">Correo:</span> {{ $cab->clicorcli }}@endif<br>
        <span class="lbl">{{ $tipoDoc }}:</span> {{ $cab->ccandi }}<br>
        <span class="lbl">Dirección:</span> {{ $cab->direccion && $cab->direccion !== '--' ? $cab->direccion : '-' }}
        @if (!empty($cab->placa)) &nbsp;&nbsp;&nbsp; <span class="lbl">Placa:</span> {{ $cab->placa }}@endif
    </div>

    @if ($esNota)
        <div class="nc">
            <div class="titulo">Información de la nota y comprobante afectado</div>
            <table>
                <tr>
                    <td style="width:22%"><span class="k">Fecha emisión</span><span class="v">{{ $fecha($cab->ccafem) }}</span></td>
                    <td style="width:38%"><span class="k">Motivo</span><span class="v">{{ $cab->tipnot }} - {{ $motivoNota }}</span></td>
                    <td style="width:22%"><span class="k">Comprobante afectado</span><span class="v">{{ $cab->serie_ref }}-{{ $cab->num_ref ? str_pad($cab->num_ref, 8, '0', STR_PAD_LEFT) : '' }}</span></td>
                    <td style="width:18%"><span class="k">Fecha emisión ref.</span><span class="v">{{ $fecha($cab->ccafem_ref ?? null) }}</span></td>
                </tr>
            </table>
        </div>
    @else
        <div class="caja">
            <table>
                <tr><th>Fecha Emisión</th><th>Fecha Vencimiento</th><th>Condición Pago</th><th>Número Guía</th></tr>
                <tr>
                    <td>{{ $fecha($cab->ccafem) }}</td>
                    <td>{{ $fecha($cab->ccafve ?: $cab->ccafem) }}</td>
                    <td>{{ $cab->estadopago ?: '-' }}@if ($mediosA4)<br><span style="font-size:90%">{{ $mediosA4 }}</span>@endif</td>
                    <td>{{ !empty($cab->guia_remision) ? $cab->guia_remision : '-' }}</td>
                </tr>
            </table>
        </div>
    @endif

    @if (!empty($cab->anulado_nc))
        <div class="anulado">ANULADO CON NOTA DE CRÉDITO {{ $cab->anulado_nc }}</div>
    @elseif (!empty($cab->ccabaj))
        <div class="anulado">{{ $cab->ccabaj }}</div>
    @endif

    {{-- Detalle --}}
    <table class="det">
        <thead><tr><th style="width:10%">CANT.</th><th style="width:50%">DESCRIPCIÓN</th><th style="width:10%">U.D.M</th><th style="width:15%">P.U</th><th style="width:15%">TOTAL</th></tr></thead>
        <tbody>
        @if (!empty($cab->consumo))
            <tr><td class="c">1</td><td>POR CONSUMO</td><td class="c">NIU</td><td class="r">{{ number_format($cab->ccaitv, 2) }}</td><td class="r">{{ number_format($cab->ccaitv, 2) }}</td></tr>
        @else
            @foreach ($detalle as $i => $d)
                @php
                    $linea = \App\Support\Descuentos::linea($d);
                    // Bonificación: toda la línea en rojo y en el total dice BONIFICACIÓN (como el sistema anterior)
                    $bonificada = \App\Support\Descuentos::esBonificacion($d);
                @endphp
                <tr class="{{ $i % 2 ? 'par' : '' }}" @if ($bonificada) style="color:#dc2626;font-weight:bold" @endif>
                    <td class="c">{{ $cant($d->cdecan) }}</td>
                    <td>{!! nl2br(e(($d->descripcion_impresa ?? null) ?: $d->cdedes)) !!}@if (!empty($negocio->ticket_codigo) && trim((string) ($d->procod ?? '')) !== '')<br><small>Cód: {{ $d->procod }}</small>@endif @if ($linea->cortesia && ! $bonificada)<br><b style="color:#c2410c">CORTESÍA (operación gratuita)</b>@endif @if (!empty($d->lotes))<br><span style="color:#0f766e">Lote: {{ $d->lotes }}</span>@endif @if (!empty($d->series))<br><span style="color:#0369a1">S/N: {{ $d->series }}</span>@endif</td>
                    <td class="c">{{ $d->umecod }}</td>
                    <td class="r">{{ number_format($linea->precio, 2) }}</td>
                    <td class="r">{{ $bonificada ? 'BONIFICACIÓN' : number_format($linea->total, 2) }}</td>
                </tr>
            @endforeach
        @endif
        </tbody>
    </table>
    @php $atencionA4 = \App\Support\Impresion\Impresion::atencion($cab); @endphp
    @if ($atencionA4)<p style="margin:6px 0 0">@foreach ($atencionA4 as [$etiqueta, $nombreAtencion])<span class="lbl">{{ $etiqueta }}:</span> {{ $nombreAtencion }}@if (! $loop->last) &nbsp;·&nbsp; @endif @endforeach</p>@endif
    @if ($cab->ccaobs)<p style="margin:6px 0 0"><span class="lbl">Observación:</span> {{ $cab->ccaobs }}</p>@endif
    @include('empresas.cobros.partials.a4_cuotas', ['simple' => false])

    {{-- SON + QR | QR de pago | totales (una sola tabla con rowspan: Dompdf corta las tablas anidadas) --}}
    @php
        $filas = [];
        if (empty($cab->consumo) && ((float) ($cab->descuento ?? 0) > 0 || (float) ($cab->promo_descuento ?? 0) > 0)) {
            $filas[] = ['CONSUMO', $cab->ccaitv + $cab->descuento + ($cab->promo_descuento ?? 0)];
            foreach (\App\Support\PromocionesVenta::delComprobante($cab) as $pr) { $filas[] = ['PROMO '.mb_strtoupper($pr->nombre), -$pr->ahorro]; }
            if ((float) ($cab->descuento ?? 0) > 0) { $filas[] = ['DESCUENTO', -$cab->descuento]; }
        }
        $filas[] = ['SUBTOTAL', $cab->ccatexo + $cab->ccatvg];
        if ((float) ($cab->ccagra ?? 0) > 0) { $filas[] = ['OP. GRATUITAS', $cab->ccagra]; }
        if ($cab->ccatvg > 0) { $filas[] = ['OP. GRAVADA', $cab->ccatvg]; }
        if ($cab->ccatexo > 0) { $filas[] = ['OP. EXONERADA', $cab->ccatexo]; }
        $filas[] = ['IGV', $cab->ccaigv];
        if ((float) ($cab->icbper ?? 0) > 0) {
            $filas[] = ['ICBPER', $cab->icbper];
        }
        $n = count($filas) + 1;
    @endphp
    <table class="tot">
        @foreach ($filas as $k => [$etiqueta, $monto])
            <tr>
                @if ($k === 0)
                    <td rowspan="{{ $n }}" style="width:28%; border-right:2px solid #8f969e; vertical-align:top; padding:10px">
                        <div class="letras"><span class="lbl">SON:</span> {{ \App\Support\Sunat\NumeroLetras::convertir((float) $cab->ccaitv) }}</div>
                        @include('empresas.cobros.partials._detraccion')
                        @if ($qr)<div class="c"><img src="data:image/svg+xml;base64,{{ base64_encode($qr) }}" style="width:85px; height:85px"></div>@endif
                    </td>
                    <td rowspan="{{ $n }}" style="width:40%; border-right:2px solid #8f969e; vertical-align:top; padding:10px" class="c">
                        @if ($qrPago && $qrMedidas && !$esNota)<img src="{{ $qrPago }}" style="width:{{ $qrMedidas[0] }}px; height:{{ $qrMedidas[1] }}px">@endif
                        <div class="representacion">REPRESENTACIÓN IMPRESA DE LA {{ $tdodes }}</div>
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
            <td class="tt r" style="padding-right:10px">{{ number_format($cab->ccaitv, 2) }}</td>
        </tr>
    </table>

    @php $fid = \App\Support\Fidelizacion::delComprobante((int) $cab->IdCpe_cabecera); @endphp
    @if ($fid)
        <div style="margin-top:10px; border:2px dashed #7c3aed; color:#5b21b6; border-radius:8px; padding:7px; text-align:center; font-weight:bold; font-size:9.5px;">
            ★ Tus puntos: tenías {{ $fid['antes'] }}
            @if ($fid['ganados']) · ganaste +{{ $fid['ganados'] }}@endif
            @if ($fid['premio']) · canjeaste −{{ $fid['canjeados'] }}@endif
            · te quedan {{ $fid['saldo'] }} ★
            @if ($fid['premio'])<br><span style="font-size:11px; color:#b45309;">🎁 PREMIO ENTREGADO: {{ $fid['cantidad'] ? rtrim(rtrim(number_format($fid['cantidad'], 3), '0'), '.').' × ' : '' }}{{ $fid['premio'] }}</span>@endif
        </div>
    @endif

    @include('empresas.cobros.partials.a4_cuentas', ['simple' => false])
    @include('empresas.cobros.partials.a4_pie')
    @include('empresas.cobros.partials.a4_firmas')

    <div class="pie">
        @if (\App\Support\Impresion\Impresion::leyendaAmazonia($cab))<strong>"BIENES TRANSFERIDOS EN LA AMAZONÍA PARA SER CONSUMIDOS EN LA MISMA" - "SERVICIOS PRESTADOS EN LA AMAZONÍA"</strong><br>@endif
        {{-- La consulta y los datos del sistema en una sola línea --}}
        @if ($electronico)Representación impresa del comprobante electrónico · Consúltelo en <strong>{{ \App\Support\ConsultaCpe::direccion() }}</strong> &nbsp;·&nbsp; @endif
        <span style="font-size:8px; color:#9ca3af;">{{ config('soporte.firma_comprobante') }}</span>
    </div>
</div>
@endif

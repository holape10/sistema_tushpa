{{-- Texto propio de la sucursal al pie del comprobante A4 (PDF y vista del navegador): pie_comprobante --}}
@if ($pie = \App\Support\Impresion\Impresion::pieComprobante($cab))
    <div style="margin-top:12px; text-align:center; font-weight:bold; font-size:9.5px; line-height:1.4; page-break-inside:avoid">{!! nl2br(e($pie)) !!}</div>
@endif

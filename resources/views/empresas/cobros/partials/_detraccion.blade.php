{{-- Leyenda de la detracción (SPOT) en el comprobante impreso. $cab = cabecera; $estilo opcional --}}
@if ((float) ($cab->detraccion_monto ?? 0) > 0)
    @php $cuentaBn = \App\Models\Empresa::where('IdEmpresa', $cab->IdEmpresa)->value('detraccion_cuenta'); @endphp
    <div style="{{ $estilo ?? 'margin-top:4px;font-size:10px;' }}">
        <b>Operación sujeta al Sistema de Pago de Obligaciones Tributarias (SPOT).</b>
        Bien/servicio: {{ \App\Support\Detracciones::nombre($cab->detraccion_codigo) }} · {{ rtrim(rtrim(number_format((float) $cab->detraccion_porcentaje, 2), '0'), '.') }}% ·
        Detracción: S/ {{ number_format((float) $cab->detraccion_monto, 2) }}@if ($cuentaBn) · Cta. Banco de la Nación N° {{ $cuentaBn }}@endif.
        @if (($cab->estadopago ?? '') === 'CREDITO') Neto a pagar: S/ {{ number_format((float) $cab->ccaitv - (float) $cab->detraccion_monto, 2) }}.@endif
    </div>
@endif

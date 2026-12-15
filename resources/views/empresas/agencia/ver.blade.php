@php
    use App\Support\AgenciaViajes;
    use Carbon\Carbon;
    $soles = fn ($n) => 'S/ '.number_format((float) $n, 2);
    $nombreNegocio = ($negocio->nombre_comercial ?? null) ?: ($empresa->NomEmpresa ?? '');
    $comprobante = $v->serdoc ? $v->serdoc.'-'.str_pad($v->numdoc, 8, '0', STR_PAD_LEFT) : null;
    $mensaje = "*{$nombreNegocio}*\n"
        .'✈️ '.mb_strtoupper($v->origen).' → '.mb_strtoupper($v->destino)."\n"
        .'Salida: '.Carbon::parse($v->salida)->format('d/m/Y H:i').($v->numero ? ' · '.$v->numero : '')."\n"
        .($v->regreso ? 'Regreso: '.Carbon::parse($v->regreso)->format('d/m/Y H:i').($v->numero_regreso ? ' · '.$v->numero_regreso : '')."\n" : '')
        .'Empresa: '.$v->proveedor."\n"
        .($v->reserva ? 'Reserva: '.$v->reserva."\n" : '')
        ."\nPasajeros:\n".$v->pasajeros->map(fn ($p, $i) => ($i + 1).'. '.$p->nombre.($p->doc ? ' ('.$p->doc.')' : '').($p->boleto ? ' · Boleto '.$p->boleto : ''))->implode("\n")
        ."\n\nTotal: ".$soles($v->total)
        .($v->saldo_pasaje > 0 && ! $v->anulada ? "\nSaldo del pasaje: ".$soles($v->saldo_pasaje) : '');
    $telefono = preg_replace('/\D/', '', (string) $v->telefono);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Itinerario {{ $v->codigo }}</title>
    <style>
        body { font-family: Arial, sans-serif; font-size: 13px; color: #222; background: #f3f4f6; margin: 0; }
        .hoja { max-width: 760px; margin: 16px auto; background: #fff; padding: 22px; border-radius: 10px; }
        .cab { display: flex; justify-content: space-between; border-bottom: 2px solid #111; padding-bottom: 8px; margin-bottom: 14px; }
        .cab b { font-size: 17px; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 11px; color: #666; text-transform: uppercase; border-bottom: 1px solid #ddd; padding: 6px 4px; }
        td { padding: 6px 4px; border-bottom: 1px solid #f0f0f0; }
        .etq { color: #666; font-size: 11px; text-transform: uppercase; }
        .r { text-align: right; }
        .grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 14px; }
        .anulado { background: #fee2e2; color: #b91c1c; padding: 8px; border-radius: 6px; text-align: center; font-weight: bold; margin-bottom: 10px; }
        .btns { text-align: center; margin: 12px 0; }
        .btns a, .btns button { display: inline-block; padding: 8px 14px; border-radius: 8px; border: none; background: #4f46e5; color: #fff; text-decoration: none; font-size: 13px; cursor: pointer; margin: 2px; }
        .btns .wa { background: #16a34a; } .btns .gris { background: #6b7280; } .btns .rojo { background: #dc2626; }
        .ok { background: #ecfdf5; color: #047857; padding: 8px; border-radius: 6px; text-align: center; max-width: 760px; margin: 8px auto; }
        .err { background: #fee2e2; color: #b91c1c; padding: 8px; border-radius: 6px; text-align: center; max-width: 760px; margin: 8px auto; }
        @media print { body { background: #fff; } .hoja { margin: 0; max-width: none; } .btns, .ok, .err { display: none; } }
    </style>
</head>
<body>
@if (session('success'))<div class="ok">{{ session('success') }}</div>@endif
@if (session('error'))<div class="err">{{ session('error') }}</div>@endif
<div class="btns">
    <button onclick="window.print()">Imprimir</button>
    <a class="wa" target="_blank" rel="noopener" href="https://wa.me/{{ strlen($telefono) === 9 ? '51'.$telefono : $telefono }}?text={{ rawurlencode($mensaje) }}">WhatsApp</a>
    @if ($v->IdCpe_cabecera)<a class="gris" target="_blank" href="{{ route('ventas.pdf', $v->IdCpe_cabecera) }}">Comprobante</a>@endif
    <a class="gris" href="{{ route('agencia.index') }}">Volver</a>
    @if (! $v->anulada && ! $v->IdCpe_cabecera)
        <form method="POST" action="{{ route('agencia.anular', $v->id) }}" style="display:inline" onsubmit="return confirm('¿Anular esta venta?')">@csrf<button class="rojo">Anular</button></form>
    @endif
</div>
@if (! $v->anulada && $v->saldo_pasaje > 0)
    <form method="POST" action="{{ route('agencia.cobrar', $v->id) }}" class="btns">
        @csrf
        <b>Debe del pasaje {{ $soles($v->saldo_pasaje) }}</b>
        <input type="number" name="monto" step="0.01" min="0.01" max="{{ $v->saldo_pasaje }}" value="{{ $v->saldo_pasaje }}" required style="width:90px; padding:7px">
        <select name="id_med_pag" style="padding:7px">@foreach ($medios as $m)<option value="{{ $m->id_med_pag }}">{{ $m->nom_med_pag }}</option>@endforeach</select>
        <input name="operacion" maxlength="30" placeholder="N° operación" style="width:110px; padding:7px">
        <button>Cobrar</button>
    </form>
@endif
@if ($v->anulada && $v->cobrado_pasaje > 0)
    <div class="err">Pasaje cobrado: {{ $soles($v->cobrado_pasaje) }}. Si lo devuelves, regístralo como salida en Caja.</div>
@endif
<div class="hoja">
    @if ($v->anulada)<div class="anulado">ANULADO</div>@endif
    <div class="cab">
        <div><b>{{ $nombreNegocio }}</b><br>@if ($empresa)RUC {{ $empresa->IdEmpresa }} · @endif{{ $negocio->direccion ?? '' }}@if (! empty($negocio->telefono)) · {{ $negocio->telefono }}@endif</div>
        <div class="r"><span class="etq">Código</span><br><b>{{ $v->codigo }}</b></div>
    </div>
    <h1>{{ mb_strtoupper($v->origen) }} → {{ mb_strtoupper($v->destino) }}</h1>
    <div class="grid">
        <div><div class="etq">Salida</div><b>{{ Carbon::parse($v->salida)->format('d/m/Y H:i') }}</b>@if ($v->numero) · {{ $v->numero }}@endif</div>
        <div><div class="etq">Regreso</div><b>{{ $v->regreso ? Carbon::parse($v->regreso)->format('d/m/Y H:i') : '—' }}</b>@if ($v->numero_regreso) · {{ $v->numero_regreso }}@endif</div>
        <div><div class="etq">Empresa</div><b>{{ $v->proveedor }}</b></div>
        <div><div class="etq">Código de reserva</div><b>{{ $v->reserva ?: '—' }}</b></div>
        <div><div class="etq">Cliente</div><b>{{ $v->clinom }}</b>@if ($v->clinum) · {{ $v->clinum }}@endif</div>
        <div><div class="etq">Comprobante</div><b>{{ $comprobante ?? '—' }}</b></div>
    </div>
    <table>
        <thead><tr><th>#</th><th>Pasajero</th><th>Documento</th><th>Tipo</th><th>Boleto</th><th class="r">Precio</th></tr></thead>
        <tbody>
            @foreach ($v->pasajeros as $i => $p)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td><b>{{ $p->nombre }}</b>@if ($p->fecha_nac)<br><small>Nac. {{ Carbon::parse($p->fecha_nac)->format('d/m/Y') }}</small>@endif</td>
                    <td>{{ AgenciaViajes::DOCUMENTOS[$p->tdicod] ?? '' }} {{ $p->doc }}</td>
                    <td>{{ AgenciaViajes::PASAJEROS[$p->tipo] ?? $p->tipo }}</td>
                    <td>{{ $p->boleto ?: '—' }}</td>
                    <td class="r">{{ $soles($p->tarifa + $p->tasas + $p->cargo) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr><td colspan="5" class="r"><b>Total</b></td><td class="r"><b>{{ $soles($v->total) }}</b></td></tr>
            @if (! $v->anulada && $v->saldo_pasaje > 0)
                <tr><td colspan="5" class="r">Saldo del pasaje</td><td class="r">{{ $soles($v->saldo_pasaje) }}</td></tr>
            @endif
        </tfoot>
    </table>
    @if ($v->observacion)<p><span class="etq">Observación:</span> {{ $v->observacion }}</p>@endif
    <p style="font-size:11px; color:#666; margin-top:16px">Presentarse con su documento de identidad. Los menores viajan con su partida de nacimiento o DNI.</p>
</div>
</body>
</html>

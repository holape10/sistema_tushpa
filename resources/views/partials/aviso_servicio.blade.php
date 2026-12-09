{{--
    Advertencia de pago que deja el panel admin.tushpa.app (antes de suspender): barra fija abajo en todas las pantallas
    del sistema de la empresa, con los días que faltan y los datos para pagar. Se puede ocultar por un rato; vuelve al recargar.
--}}
{{-- Anuncio general del panel (en el layout ya salió arriba; en las pantallas de venta sale flotando) --}}
@include('partials.anuncio_general', ['flotante' => true])
@php
    $clienteTenancy = \App\Support\Tenancy\Tenancy::cliente();
    $pago = config('soporte.pago');
    $soporteWa = config('soporte.whatsapp');
    $qrPago = is_file(public_path((string) $pago['qr'])) ? asset($pago['qr']) : null;
    // Las empresas de una marca le pagan a su revendedor: sus cuentas (o solo su contacto si aún no puso ninguna)
    if ($clienteTenancy && $clienteTenancy->marca_id) {
        $pago = \App\Support\Tenancy\DatosCobro::para($clienteTenancy);
        $soporteWa = $pago['whatsapp'];
        $qrPago = $pago['qr'];
    }
    // Pago en línea (Culqi): paga y se renueva solo, sin mandar captura
    $enLinea = $clienteTenancy && ($clienteTenancy->aviso_mensaje || $clienteTenancy->enPrueba()) && \Illuminate\Support\Facades\Route::has('sitio.pagar') && \App\Support\Tenancy\PagosOnline::disponiblePara($clienteTenancy)
        ? \Illuminate\Support\Facades\URL::signedRoute('sitio.pagar', $clienteTenancy) : null;
@endphp
@php
    // Prueba gratis (registro desde la web): aviso propio mientras no haya una advertencia de pago del panel
    $enPrueba = $clienteTenancy && $clienteTenancy->enPrueba() && ! $clienteTenancy->aviso_mensaje;
@endphp
@if ($enPrueba)
    @php
        $diasPrueba = $clienteTenancy->diasPrueba();
        $precioPlan = $clienteTenancy->planContratado?->precio;
    @endphp
    <div id="aviso-servicio" style="position:fixed;left:12px;right:12px;bottom:12px;z-index:2147481000;font-family:system-ui,-apple-system,'Segoe UI',sans-serif">
        <div style="max-width:880px;margin:0 auto;background:{{ $diasPrueba <= 3 ? '#7c2d12' : '#312e81' }};color:#fff;border-radius:18px;box-shadow:0 18px 40px -10px rgba(0,0,0,.45);padding:12px 16px;display:flex;gap:14px;align-items:center;flex-wrap:wrap">
            <div style="flex:0 0 42px;height:42px;border-radius:50%;background:#818cf8;display:flex;align-items:center;justify-content:center;font-size:20px">🎁</div>
            <div style="flex:1;min-width:220px">
                <p style="margin:0;font-weight:800;font-size:15px">
                    @if ($diasPrueba > 1) Prueba gratis: te quedan {{ $diasPrueba }} días
                    @elseif ($diasPrueba === 1) Prueba gratis: te queda 1 día
                    @else Prueba gratis: hoy es tu último día
                    @endif
                </p>
                <p style="margin:2px 0 0;font-size:13px;color:#c7d2fe">
                    Hasta el {{ $clienteTenancy->prueba_hasta->format('d/m/Y') }}{{ $clienteTenancy->plan ? ' · plan '.$clienteTenancy->plan.($precioPlan ? ' S/ '.rtrim(rtrim(number_format($precioPlan, 2), '0'), '.').' al mes' : '') : '' }}.
                    Los comprobantes van a SUNAT en modo de prueba.
                </p>
            </div>
            <div style="display:flex;gap:8px;align-items:center">
                @if ($enLinea)
                    <a href="{{ $enLinea }}" target="_blank" rel="noopener" style="border-radius:12px;background:#fff;color:#312e81;font-weight:800;padding:10px 14px;text-decoration:none">💳 Activar mi plan</a>
                @else
                    <button type="button" onclick="document.getElementById('pago-servicio').style.display='flex'" style="border:0;border-radius:12px;background:#fff;color:#312e81;font-weight:800;padding:10px 14px;cursor:pointer">Activar mi plan</button>
                @endif
                <button type="button" onclick="document.getElementById('aviso-servicio').style.display='none'" title="Ocultar" style="border:0;background:transparent;color:#c7d2fe;font-size:24px;cursor:pointer;line-height:1">&times;</button>
            </div>
        </div>
    </div>
@elseif ($clienteTenancy && $clienteTenancy->aviso_mensaje)
    @php
        $limite = $clienteTenancy->aviso_fecha ? \Illuminate\Support\Carbon::parse($clienteTenancy->aviso_fecha) : null;
        $dias = $limite ? (int) now()->startOfDay()->diffInDays($limite, false) : null;
    @endphp
    <div id="aviso-servicio" style="position:fixed;left:12px;right:12px;bottom:12px;z-index:2147481000;font-family:system-ui,-apple-system,'Segoe UI',sans-serif">
        <div style="max-width:880px;margin:0 auto;background:#7c2d12;color:#fff;border-radius:18px;box-shadow:0 18px 40px -10px rgba(0,0,0,.45);padding:14px 16px;display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap">
            <div style="flex:0 0 42px;height:42px;border-radius:50%;background:#f59e0b;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:900">!</div>
            <div style="flex:1;min-width:220px">
                <p style="margin:0;font-weight:800;font-size:15px">
                    @if ($dias === null) Aviso importante sobre tu servicio
                    @elseif ($dias > 1) Tu servicio se suspenderá en {{ $dias }} días ({{ $limite->format('d/m/Y') }})
                    @elseif ($dias === 1) Tu servicio se suspenderá MAÑANA ({{ $limite->format('d/m/Y') }})
                    @elseif ($dias === 0) Tu servicio se suspenderá HOY
                    @else Fecha límite vencida ({{ $limite->format('d/m/Y') }})
                    @endif
                </p>
                <p style="margin:4px 0 0;font-size:14px;line-height:1.45;color:#fde68a">{{ $clienteTenancy->aviso_mensaje }}</p>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                @if ($enLinea)
                    <a href="{{ $enLinea }}" target="_blank" rel="noopener" style="border-radius:12px;background:#f59e0b;color:#451a03;font-weight:800;padding:10px 14px;text-decoration:none">💳 Pagar en línea</a>
                @endif
                <button type="button" onclick="document.getElementById('pago-servicio').style.display='flex'" style="border:0;border-radius:12px;background:{{ $enLinea ? 'transparent' : '#f59e0b' }};color:{{ $enLinea ? '#fde68a' : '#451a03' }};font-weight:800;padding:10px 14px;cursor:pointer{{ $enLinea ? ';text-decoration:underline' : '' }}">{{ $enLinea ? 'Otras formas de pago' : 'Ver cómo pagar' }}</button>
                <button type="button" onclick="document.getElementById('aviso-servicio').style.display='none'" title="Ocultar" style="border:0;background:transparent;color:#fed7aa;font-size:24px;cursor:pointer;line-height:1">&times;</button>
            </div>
        </div>
    </div>
@endif
@if ($enPrueba || ($clienteTenancy && $clienteTenancy->aviso_mensaje))
    <div id="pago-servicio" onclick="if (event.target === this) this.style.display='none'" style="display:none;position:fixed;inset:0;z-index:2147481500;background:rgba(15,23,42,.65);align-items:center;justify-content:center;padding:16px;font-family:system-ui,-apple-system,'Segoe UI',sans-serif">
        <div style="background:#fff;border-radius:22px;max-width:380px;width:100%;padding:20px;text-align:center;max-height:92vh;overflow:auto">
            <p style="margin:0 0 4px;font-weight:800;font-size:18px;color:#0f172a">Paga tu servicio {{ config('marca.nombre') }}</p>
            @if ($enLinea)
                <a href="{{ $enLinea }}" target="_blank" rel="noopener" style="display:block;margin:10px 0 14px;background:linear-gradient(135deg,#2563eb,#4f46e5);color:#fff;font-weight:800;border-radius:14px;padding:13px;text-decoration:none">💳 Pagar en línea (tarjeta, Yape o QR)
                    <span style="display:block;font-weight:500;font-size:12px;color:#dbeafe">Se renueva solo apenas se confirma el pago</span></a>
                <p style="margin:0 0 10px;font-size:12px;color:#94a3b8">O por transferencia y nos envías la captura:</p>
            @endif
            <p style="margin:0 0 12px;font-size:13px;color:#64748b">Yape, Plin o transferencia a {{ $pago['titular'] }}</p>
            @if ($qrPago)<img src="{{ $qrPago }}" alt="QR de pago" style="width:100%;border-radius:14px">@endif
            @if ($pago['cuenta'])<p style="margin:12px 0 2px;font-size:13px;color:#334155">Cuenta {{ $pago['banco'] }}: <b>{{ $pago['cuenta'] }}</b></p>@endif
            @if ($pago['cci'])<p style="margin:0 0 12px;font-size:13px;color:#334155">CCI: <b>{{ $pago['cci'] }}</b></p>@endif
            @if (! $qrPago && ! $pago['cuenta'])<p style="margin:12px 0;font-size:13px;color:#334155">Escríbenos por WhatsApp y te enviamos los datos para pagar.</p>@endif
            <a href="https://wa.me/{{ $soporteWa }}?text={{ rawurlencode('Hola, soy de '.($clienteTenancy->nombre_comercial ?: $clienteTenancy->razon_social).' (RUC '.$clienteTenancy->ruc.'). Ya pagué el servicio '.config('marca.nombre').', les envío el comprobante.') }}"
               target="_blank" rel="noopener" style="display:block;background:#16a34a;color:#fff;font-weight:800;border-radius:14px;padding:12px;text-decoration:none">Ya pagué · enviar comprobante</a>
            <button type="button" onclick="document.getElementById('pago-servicio').style.display='none'" style="margin-top:8px;border:0;background:#f1f5f9;border-radius:12px;padding:10px;width:100%;font-weight:700;color:#475569;cursor:pointer">Cerrar</button>
        </div>
    </div>
@endif
@php
    // Contrato de servicio pendiente de firma (o con observación): solo lo ve el administrador de la empresa
    $contratoPendiente = $clienteTenancy && auth()->check() && auth()->user()->esAdmin() && \Illuminate\Support\Facades\Route::has('sitio.contrato')
        ? \App\Support\Tenancy\Contratos::deCliente($clienteTenancy->id) : null;
    $contratoPendiente = $contratoPendiente && \App\Support\Tenancy\Contratos::editable($contratoPendiente) ? $contratoPendiente : null;
    $hayBarraPago = $enPrueba || ($clienteTenancy && $clienteTenancy->aviso_mensaje);
@endphp
@if ($contratoPendiente)
    {{-- Sale una sola vez al día (no en cada pantalla ni al recargar): la firma puede esperar --}}
    <div id="aviso-contrato" style="display:none;position:fixed;left:12px;right:12px;bottom:{{ $hayBarraPago ? '108px' : '12px' }};z-index:2147480900;font-family:system-ui,-apple-system,'Segoe UI',sans-serif">
        <div style="max-width:880px;margin:0 auto;background:{{ $contratoPendiente->estado === 'OBSERVADO' ? '#92400e' : '#1e3a8a' }};color:#fff;border-radius:16px;box-shadow:0 14px 34px -10px rgba(0,0,0,.45);padding:10px 14px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <div style="font-size:22px">📄</div>
            <div style="flex:1;min-width:200px">
                <p style="margin:0;font-weight:800;font-size:14px">{{ $contratoPendiente->estado === 'OBSERVADO' ? 'Tu contrato tiene una observación' : 'Firma tu contrato de servicio' }}</p>
                <p style="margin:2px 0 0;font-size:12px;color:#c7d2fe">{{ $contratoPendiente->estado === 'OBSERVADO' ? $contratoPendiente->observacion : 'Sube tu DNI y fírmalo desde tu celular, tablet o PC. Toma 2 minutos.' }}</p>
            </div>
            <a href="{{ route('sitio.contrato', $contratoPendiente->token) }}" target="_blank" rel="noopener" style="border-radius:12px;background:#fff;color:#1e3a8a;font-weight:800;padding:9px 14px;text-decoration:none">Firmar contrato</a>
            <button type="button" onclick="document.getElementById('aviso-contrato').style.display='none'" title="Ocultar" style="border:0;background:transparent;color:#c7d2fe;font-size:22px;cursor:pointer;line-height:1">&times;</button>
        </div>
    </div>
    <script>
        (function () {
            const clave = 'tushpa_aviso_contrato_{{ $contratoPendiente->id }}_{{ $contratoPendiente->estado }}';
            const hoy = new Date().toISOString().slice(0, 10);
            let visto = null;
            try { visto = localStorage.getItem(clave); } catch (e) { /* sin almacenamiento: se muestra */ }
            if (visto === hoy) return;
            document.getElementById('aviso-contrato').style.display = '';
            try { localStorage.setItem(clave, hoy); } catch (e) { /* sin almacenamiento */ }
        })();
    </script>
@endif
@php
    // Certificado digital por vencer (15 días) o vencido: solo el administrador, una vez al día
    $venceCert = auth()->check() && auth()->user()->esAdmin()
        ? \App\Support\Sunat\Certificado::venceParaCliente(\Illuminate\Support\Facades\DB::table('empresa')->where('IdEmpresa', auth()->user()->IdEmpresa)->value('fec_fin_cer'), (string) auth()->user()->IdEmpresa) : null;
    $diasCert = $venceCert ? (int) now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($venceCert)->startOfDay(), false) : null;
@endphp
@if ($diasCert !== null && $diasCert <= 15)
    <div id="aviso-certificado" style="display:none;position:fixed;top:12px;left:12px;right:12px;z-index:2147480800;font-family:system-ui,-apple-system,'Segoe UI',sans-serif">
        <div style="max-width:760px;margin:0 auto;background:{{ $diasCert < 0 ? '#991b1b' : '#92400e' }};color:#fff;border-radius:16px;box-shadow:0 14px 34px -10px rgba(0,0,0,.45);padding:10px 14px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <div style="font-size:22px">🔐</div>
            <div style="flex:1;min-width:200px">
                <p style="margin:0;font-weight:800;font-size:14px">
                    @if ($diasCert < 0) Tu certificado digital venció el {{ \Carbon\Carbon::parse($venceCert)->format('d/m/Y') }}
                    @elseif ($diasCert === 0) Tu certificado digital vence HOY
                    @else Tu certificado digital vence en {{ $diasCert }} día(s) ({{ \Carbon\Carbon::parse($venceCert)->format('d/m/Y') }})
                    @endif
                </p>
                <p style="margin:2px 0 0;font-size:12px;color:#fde68a">Sin certificado vigente tus comprobantes no se pueden enviar a SUNAT. Renuévalo y súbelo en Editar empresa → Certificado.</p>
            </div>
            <a href="{{ route('empresas.edit', auth()->user()->IdEmpresa) }}#certificado" style="border-radius:12px;background:#fff;color:#92400e;font-weight:800;padding:9px 14px;text-decoration:none">Subir certificado</a>
            <button type="button" onclick="document.getElementById('aviso-certificado').style.display='none'" title="Ocultar" style="border:0;background:transparent;color:#fde68a;font-size:22px;cursor:pointer;line-height:1">&times;</button>
        </div>
    </div>
    <script>
        (function () {
            const clave = 'tushpa_aviso_certificado_{{ $venceCert }}', hoy = new Date().toISOString().slice(0, 10);
            let visto = null;
            try { visto = localStorage.getItem(clave); } catch (e) { /* sin almacenamiento: se muestra */ }
            if (visto === hoy) return;
            document.getElementById('aviso-certificado').style.display = '';
            try { localStorage.setItem(clave, hoy); } catch (e) { /* sin almacenamiento */ }
        })();
    </script>
@endif

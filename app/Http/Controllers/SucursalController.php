<?php

namespace App\Http\Controllers;

use App\Models\EmpresaNegocio;
use App\Models\Turno;
use App\Models\User;
use App\Support\Bitacora;
use App\Support\ComprobantesTelegram;
use App\Support\ControlStock;
use App\Support\DemoDatos;
use App\Support\Estudio;
use App\Support\LogoNegocio;
use App\Support\Seguridad\Dispositivos;
use App\Support\SucursalNueva;
use App\Support\Ubigeo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SucursalController extends Controller
{
    // Serie y correlativo (último número usado) por tipo de comprobante
    public const SERIES = [
        '01' => ['serie' => 'FseEmpresa', 'numero' => 'FnuEmpresa', 'nombre' => 'Factura', 'regex' => '/^F[A-Z0-9]{3}$/'],
        '03' => ['serie' => 'BseEmpresa', 'numero' => 'BnuEmpresa', 'nombre' => 'Boleta', 'regex' => '/^B[A-Z0-9]{3}$/'],
        '13' => ['serie' => 'SerNota', 'numero' => 'NumNota', 'nombre' => 'Nota de venta', 'regex' => '/^[A-Z0-9]{4}$/'],
        // Notas electrónicas: una serie para las de facturas (F...) y otra para las de boletas (B...)
        '07F' => ['tdocod' => '07', 'serie' => 'SerNCF', 'numero' => 'NumNCF', 'nombre' => 'Nota de crédito de facturas', 'regex' => '/^F[A-Z0-9]{3}$/'],
        '07B' => ['tdocod' => '07', 'serie' => 'SerNCB', 'numero' => 'NumNCB', 'nombre' => 'Nota de crédito de boletas', 'regex' => '/^B[A-Z0-9]{3}$/'],
        '08F' => ['tdocod' => '08', 'serie' => 'SerNDF', 'numero' => 'NumNDF', 'nombre' => 'Nota de débito de facturas', 'regex' => '/^F[A-Z0-9]{3}$/'],
        '08B' => ['tdocod' => '08', 'serie' => 'SerNDB', 'numero' => 'NumNDB', 'nombre' => 'Nota de débito de boletas', 'regex' => '/^B[A-Z0-9]{3}$/'],
        // Proformas de los puntos de venta (no son comprobantes; su correlativo se cuenta en la tabla proformas)
        'PR' => ['tdocod' => 'PR', 'serie' => 'SerProforma', 'numero' => 'NumProforma', 'nombre' => 'Proforma', 'regex' => '/^[A-Z0-9]{4}$/'],
        // Guías de remisión electrónicas (su correlativo se cuenta en gre_cabecera)
        'GR' => ['tdocod' => '09', 'serie' => 'SerGuia', 'numero' => 'NumGuia', 'nombre' => 'Guía de remisión', 'regex' => '/^T[A-Z0-9]{3}$/'],
    ];

    private function autorizar(): void
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador puede editar sucursales.');
    }

    private function sucursal($id): EmpresaNegocio
    {
        return EmpresaNegocio::where('id_empresa_negocio', $id)
            ->where('IdEmpresa', Auth::user()->IdEmpresa)
            ->firstOrFail();
    }

    /** ¿El comprobante con ese número aún no se mandó a SUNAT? (entonces su número todavía se puede corregir) */
    private function sinEnviar(int $idSucursal, string $tdocod, string $serie, int $numero): bool
    {
        if (in_array($tdocod, ['PR', '09'], true)) {
            return false;
        }

        return DB::table('cpe_cabecera')->where('id_empresa_negocio', $idSucursal)->where('tdocod', $tdocod)->where('serdoc', $serie)
            ->where('numdoc', $numero)->where('enviado', 0)->whereIn('est_sunat', ['PENDIENTE', 'ERROR'])->exists();
    }

    /** El primer número ya emitido después de $numero en la serie (null si no hay) */
    private function primeroOcupado(int $idSucursal, string $tdocod, string $serie, int $numero): ?int
    {
        $n = match ($tdocod) {
            'PR' => DB::table('proformas')->where('id_empresa_negocio', $idSucursal)->where('serie', $serie)->where('numero', '>', $numero)->min('numero'),
            '09' => DB::table('gre_cabecera')->where('id_empresa_negocio', $idSucursal)->where('serie', $serie)->where('numero', '>', $numero)->min('numero'),
            default => DB::table('cpe_cabecera')->where('id_empresa_negocio', $idSucursal)->where('tdocod', $tdocod)->where('serdoc', $serie)->where('numdoc', '>', $numero)->min('numdoc'),
        };

        return $n === null ? null : (int) $n;
    }

    /** Último número emitido de una serie en la sucursal */
    private function ultimoEmitido(int $idSucursal, string $tdocod, string $serie): int
    {
        if ($tdocod === 'PR') {
            return (int) DB::table('proformas')->where('id_empresa_negocio', $idSucursal)->where('serie', $serie)->max('numero');
        }
        if ($tdocod === '09') {
            return (int) DB::table('gre_cabecera')->where('id_empresa_negocio', $idSucursal)->where('serie', $serie)->max('numero');
        }

        return (int) DB::table('cpe_cabecera')
            ->where('id_empresa_negocio', $idSucursal)
            ->where('tdocod', $tdocod)->where('serdoc', $serie)
            ->max('numdoc');
    }

    public function index()
    {
        $this->autorizar();
        $sucursales = EmpresaNegocio::where('IdEmpresa', Auth::user()->IdEmpresa)->orderBy('id_empresa_negocio')->get();

        $usuarios = DB::table('users')->where('IdEmpresa', Auth::user()->IdEmpresa)->where('estusu', 1)
            ->groupBy('id_empresa_negocio')->select('id_empresa_negocio', DB::raw('COUNT(*) as n'))->pluck('n', 'id_empresa_negocio');

        return view('empresas.sucursales.index', compact('sucursales', 'usuarios') + ['actual' => (int) Auth::user()->id_empresa_negocio]);
    }

    public function edit($id)
    {
        $this->autorizar();
        $sucursal = $this->sucursal($id);

        $ultimos = [];
        foreach (self::SERIES as $tdocod => $c) {
            $ultimos[$tdocod] = $this->ultimoEmitido($sucursal->id_empresa_negocio, $c['tdocod'] ?? $tdocod, (string) $sucursal->{$c['serie']});
        }

        return view('empresas.sucursales.edit', ['sucursal' => $sucursal, 'series' => self::SERIES, 'ultimos' => $ultimos]);
    }

    /** Nombres de los campos más usados para la bitácora (los demás salen con el nombre de la columna) */
    public const ETIQUETAS_BITACORA = ['nombre_comercial' => 'Nombre comercial', 'direccion' => 'Dirección', 'telefono' => 'Teléfono', 'correo' => 'Correo',
        'estado' => 'Estado', 'logo_suc' => 'Logo', 'FseEmpresa' => 'Serie de facturas', 'FnuEmpresa' => 'Último N° de factura', 'BseEmpresa' => 'Serie de boletas',
        'BnuEmpresa' => 'Último N° de boleta', 'SerNota' => 'Serie de notas de venta', 'NumNota' => 'Último N° de nota de venta',
        'SerNCF' => 'Serie de notas de crédito (factura)', 'NumNCF' => 'Último N° de nota de crédito (factura)', 'SerNCB' => 'Serie de notas de crédito (boleta)',
        'NumNCB' => 'Último N° de nota de crédito (boleta)', 'SerNDF' => 'Serie de notas de débito (factura)', 'NumNDF' => 'Último N° de nota de débito (factura)',
        'SerNDB' => 'Serie de notas de débito (boleta)', 'NumNDB' => 'Último N° de nota de débito (boleta)', 'SerGuia' => 'Serie de guías', 'NumGuia' => 'Último N° de guía',
        'SerProforma' => 'Serie de proformas', 'NumProforma' => 'Último N° de proforma', 'tip_igv_pred' => 'IGV por defecto', 'tdocod_pred' => 'Comprobante por defecto',
        'control_stock' => 'Control de stock', 'permite_descuentos' => 'Permite descuentos', 'permite_cortesias' => 'Permite cortesías', 'permite_bonificaciones' => 'Permite bonificaciones',
        'descuento_max_cajero' => 'Descuento máximo del cajero', 'exigir_operacion' => 'Exigir N° de operación', 'formato_impresion' => 'Formato de impresión',
        'trabaja_pedidos' => 'Trabaja con pedidos', 'balanza_etiqueta' => 'Lee etiquetas de balanza', 'balanza_prefijo' => 'Prefijo de las etiquetas de balanza',
        'balanza_modo' => 'Las etiquetas de balanza traen', 'pausa_inactividad' => 'Pausar la caja sola tras (minutos)',
        'pie_comprobante' => 'Texto al pie del comprobante', 'proforma_dias' => 'Días de validez de las proformas'];

    public function update(Request $request, $id)
    {
        $this->autorizar();
        $sucursal = $this->sucursal($id);

        // Series en mayúsculas antes de validar
        foreach (self::SERIES as $c) {
            $request->merge([$c['serie'] => strtoupper(trim((string) $request->input($c['serie'])))]);
        }

        $reglas = [
            'nombre_comercial' => 'required|string|max:255',
            'tipo_negocio' => 'nullable|string|max:255',
            'estado' => 'required|in:Activo,Inactivo',
            'direccion' => 'required|string|max:255',
            'telefono' => 'nullable|string|max:150',
            'correo' => 'nullable|email|max:255',
            'web' => 'nullable|string|max:255',
            'ubigeo' => 'required|digits:6',
            'departamento' => 'nullable|string|max:100',
            'provincia' => 'nullable|string|max:100',
            'distrito' => 'nullable|string|max:100',
            'codigofiscal' => 'nullable|digits:4',
            'tip_igv_pred' => 'required|in:10,20',
            'tdocod_pred' => 'required|in:01,03,13',
            'formato_impresion' => 'required|in:TICKET,A4',
            'diseno_a4' => 'nullable|in:MODERNO,SIMPLE',
            'cabecera_a4' => 'nullable|string|max:500',
            'giro_a4' => 'nullable|string|max:300',
            'control_stock' => 'required|in:'.implode(',', array_keys(ControlStock::NIVELES)),
            'comandas_solo_mesas' => 'nullable|boolean',
            'ip_mozos' => 'nullable|string|max:255',
            'permite_descuentos' => 'nullable|boolean',
            'permite_cortesias' => 'nullable|boolean',
            'permite_bonificaciones' => 'nullable|boolean',
            'descuento_max_cajero' => 'nullable|numeric|min:0|max:99999',
            'descuento_max_tipo' => 'nullable|in:P,S',
            'descuento_item_max' => 'nullable|numeric|min:0|max:99999',
            'descuento_item_tipo' => 'nullable|in:P,S',
            'permite_propina' => 'nullable|boolean',
            'foto_marco_estilo' => 'nullable|in:DEGRADADO,BANDA,BORDE',
            'foto_marco_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'foto_texto' => 'nullable|string|max:60',
            'vista_mesas' => 'nullable|in:GRILLA,PLANO',
            'tipo_cambio_usd' => 'nullable|numeric|min:0|max:20',
            'logo_suc' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048',
            'mensaje_whatsapp' => 'nullable|string|max:1000',
            'pie_comprobante' => 'nullable|string|max:500',
            'proforma_dias' => 'nullable|integer|min:1|max:365',
        ];
        $nombres = ['nombre_comercial' => 'Nombre comercial', 'pie_comprobante' => 'Texto al pie del comprobante', 'proforma_dias' => 'Días de validez de la proforma', 'codigofiscal' => 'Código de establecimiento',
            'tip_igv_pred' => 'Afectación IGV', 'tdocod_pred' => 'Comprobante predeterminado', 'formato_impresion' => 'Formato de impresión', 'control_stock' => 'Venta con o sin stock', 'logo_suc' => 'Logo de la sucursal',
            'foto_marco_estilo' => 'Estilo del marco', 'foto_marco_color' => 'Color del marco', 'foto_texto' => 'Texto de la foto'];

        foreach (self::SERIES as $c) {
            $reglas[$c['serie']] = ['required', 'regex:'.$c['regex']];
            $reglas[$c['numero']] = 'required|integer|min:0|max:99999999';
            $nombres[$c['serie']] = 'Serie de '.strtolower($c['nombre']);
            $nombres[$c['numero']] = 'Correlativo de '.strtolower($c['nombre']);
        }

        $datos = $request->validate($reglas, [
            'FseEmpresa.regex' => 'La serie de factura debe empezar con F y tener 4 caracteres (ej. F001).',
            'BseEmpresa.regex' => 'La serie de boleta debe empezar con B y tener 4 caracteres (ej. B001).',
            'SerNota.regex' => 'La serie de nota de venta debe tener 4 caracteres (ej. N001).',
            'SerNCF.regex' => 'La serie de nota de crédito de facturas debe empezar con F (ej. FC01).',
            'SerNCB.regex' => 'La serie de nota de crédito de boletas debe empezar con B (ej. BC01).',
            'SerNDF.regex' => 'La serie de nota de débito de facturas debe empezar con F (ej. FD01).',
            'SerNDB.regex' => 'La serie de nota de débito de boletas debe empezar con B (ej. BD01).',
            'SerProforma.regex' => 'La serie de proforma debe tener 4 caracteres (ej. PR01).',
            'SerGuia.regex' => 'La serie de guía de remisión debe empezar con T y tener 4 caracteres (ej. T001).',
        ], $nombres);

        // Reglas que dependen de lo ya emitido
        $errores = [];
        foreach (self::SERIES as $tdocod => $c) {
            $serie = $datos[$c['serie']];

            // El correlativo es el ÚLTIMO número usado. Puede quedar debajo de lo emitido si el número siguiente está libre (para
            // usar un número que quedó libre, ej. FC01-45). Al emitir, los números que ya existen se saltan solos (46 → 47).
            $ultimo = $this->ultimoEmitido($sucursal->id_empresa_negocio, $c['tdocod'] ?? $tdocod, $serie);
            $nuevo = (int) $datos[$c['numero']];
            $choca = $nuevo < $ultimo ? $this->primeroOcupado($sucursal->id_empresa_negocio, $c['tdocod'] ?? $tdocod, $serie, $nuevo) : null;
            if ($choca !== null && $choca <= $nuevo + 1) {
                $errores[$c['numero']] = "{$c['nombre']} {$serie}: el {$serie}-{$choca} ya existe; el correlativo no puede ser menor (se repetirían números). Lo último emitido es el {$ultimo}."
                    .($this->sinEnviar($sucursal->id_empresa_negocio, $c['tdocod'] ?? $tdocod, $serie, $ultimo)
                        ? " El {$serie}-{$ultimo} aún no se envía a SUNAT: si su número salió por error, no lo envíes y pide a soporte que lo corrija."
                        : '');
            }

            // Otra sucursal de la misma empresa no puede usar la misma serie
            $ocupada = EmpresaNegocio::where('IdEmpresa', $sucursal->IdEmpresa)
                ->where('id_empresa_negocio', '!=', $sucursal->id_empresa_negocio)
                ->where($c['serie'], $serie)->value('nombre_comercial');
            if ($ocupada) {
                $errores[$c['serie']] = "La serie {$serie} ya la usa la sucursal {$ocupada}.";
            }
        }
        if ($errores) {
            return back()->withInput()->withErrors($errores);
        }

        // Seguridad: cambiar series o correlativos solo desde un equipo de confianza (así se frenó el sabotaje de correlativos)
        $cambiaSeries = collect(self::SERIES)->contains(fn ($c) => (string) $datos[$c['serie']] !== (string) $sucursal->{$c['serie']}
            || (int) $datos[$c['numero']] !== (int) $sucursal->{$c['numero']});
        if ($cambiaSeries) {
            try {
                Dispositivos::exigirConfianza('cambiar series o correlativos');
            } catch (\RuntimeException $e) {
                return back()->withInput()->withErrors(['FseEmpresa' => $e->getMessage()]);
            }
        }

        $datos['codigofiscal'] = $datos['codigofiscal'] ?? null;
        $datos = array_merge($datos, Ubigeo::partes($datos['ubigeo']) ?? []);
        // Ubigeo que no está en el catálogo (código antiguo o importado): se quedan el departamento, provincia y distrito que tenía
        foreach (['departamento', 'provincia', 'distrito'] as $campo) {
            $datos[$campo] = mb_strtoupper(trim((string) ($datos[$campo] ?? $sucursal->$campo ?? '')));
        }
        $datos['comandas_solo_mesas'] = $request->boolean('comandas_solo_mesas');
        // Wi-Fi del local: IP(s) públicas separadas por coma; vacío = mozos y promotores entran desde cualquier red
        $ips = collect(explode(',', (string) ($datos['ip_mozos'] ?? '')))->map(fn ($i) => trim($i))->filter();
        if ($mala = $ips->first(fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP))) {
            return back()->withInput()->withErrors(['ip_mozos' => "\"{$mala}\" no es una IP válida."]);
        }
        $datos['ip_mozos'] = $ips->implode(',') ?: null;
        $datos['permite_descuentos'] = $request->boolean('permite_descuentos');
        $datos['permite_cortesias'] = $request->boolean('permite_cortesias');
        $datos['permite_bonificaciones'] = $request->boolean('permite_bonificaciones');
        $datos['descuento_max_tipo'] = $request->input('descuento_max_tipo') === 'S' ? 'S' : 'P';
        // En % no pasa de 100
        $datos['descuento_max_cajero'] = $datos['descuento_max_tipo'] === 'P' ? min(100, (float) ($datos['descuento_max_cajero'] ?? 10)) : (float) ($datos['descuento_max_cajero'] ?? 5);
        $datos['ticket_codigo'] = $request->boolean('ticket_codigo');
        $datos['descuento_item_tipo'] = $request->input('descuento_item_tipo') === 'P' ? 'P' : 'S';
        $datos['descuento_item_max'] = $datos['descuento_item_tipo'] === 'P' ? min(100, (float) ($datos['descuento_item_max'] ?? 0)) : (float) ($datos['descuento_item_max'] ?? 0);
        $datos['permite_propina'] = $request->boolean('permite_propina');
        $datos['foto_redes'] = $request->boolean('foto_redes');
        $datos['cierre_ciego'] = $request->boolean('cierre_ciego');
        // Solo una persona natural (RUC 10) puede ocultar su nombre en el ticket
        $datos['ocultar_titular'] = $request->boolean('ocultar_titular') && str_starts_with((string) $sucursal->IdEmpresa, '10');
        $datos['vista_mesas'] = $datos['vista_mesas'] ?? 'GRILLA';
        $datos['foto_marco_estilo'] = $datos['foto_marco_estilo'] ?? 'DEGRADADO';
        $datos['foto_marco_color'] = strtolower($datos['foto_marco_color'] ?? '#111827');
        $datos['foto_texto'] = trim((string) ($datos['foto_texto'] ?? '')) ?: null;
        $datos['imagenes_venta'] = $request->boolean('imagenes_venta');
        $datos['pv_elegir_vendedor'] = $request->boolean('pv_elegir_vendedor');
        $datos['solo_presentaciones'] = $request->boolean('solo_presentaciones');
        if (Schema::hasColumn('empresa_negocios', 'offline_serie_sucursal')) {
            $datos['offline_serie_sucursal'] = $request->boolean('offline_serie_sucursal');
        }
        $datos['telegram_comprobantes'] = $request->boolean('telegram_comprobantes') && ComprobantesTelegram::emisorPermitido((string) $sucursal->IdEmpresa);
        // Igual al del sistema o vacío: se guarda vacío (así le llegan las mejoras del mensaje del sistema)
        $mensaje = str_replace("\r\n", "\n", trim((string) ($datos['mensaje_whatsapp'] ?? '')));
        $datos['mensaje_whatsapp'] = $mensaje === '' || $mensaje === VentaController::MENSAJE_WHATSAPP ? null : $mensaje;
        // Texto al pie del comprobante y días de validez de las proformas (vacío = no sale nada)
        if (Schema::hasColumn('empresa_negocios', 'pie_comprobante')) {
            $datos['pie_comprobante'] = str_replace("\r\n", "\n", trim((string) ($datos['pie_comprobante'] ?? ''))) ?: null;
            $datos['proforma_dias'] = (int) ($datos['proforma_dias'] ?? 0) ?: null;
        } else {
            unset($datos['pie_comprobante'], $datos['proforma_dias']);
        }
        $datos['trabaja_pedidos'] = $request->boolean('trabaja_pedidos');
        // Etiquetas de la balanza etiquetadora: prefijo (2 o 20…29) y si traen el peso o el precio
        $datos['balanza_etiqueta'] = $request->boolean('balanza_etiqueta');
        $datos['balanza_prefijo'] = preg_match('/^2\d?$/', (string) $request->input('balanza_prefijo')) ? $request->input('balanza_prefijo') : '2';
        $datos['balanza_modo'] = $request->input('balanza_modo') === 'PRECIO' ? 'PRECIO' : 'PESO';
        // Minutos sin usar la caja para que se pause sola (0 = nunca)
        $datos['pausa_inactividad'] = max(0, min(120, (int) $request->input('pausa_inactividad', 0)));
        $datos['igv_restaurante'] = $request->boolean('igv_restaurante');
        $datos['diseno_a4'] = $datos['diseno_a4'] ?? 'MODERNO';
        $datos['a4_cancelado_grande'] = $request->boolean('a4_cancelado_grande');
        if (Schema::hasColumn('empresa_negocios', 'a4_firmas')) {
            $datos['a4_firmas'] = $request->boolean('a4_firmas');
        }
        $datos['redondeo_linea'] = in_array($request->input('redondeo_linea'), ['CERCANO', 'ABAJO'], true) ? $request->input('redondeo_linea') : null;
        $datos['cabecera_a4'] = trim((string) ($datos['cabecera_a4'] ?? '')) ?: null;
        $datos['giro_a4'] = trim((string) ($datos['giro_a4'] ?? '')) ?: null;
        $datos['clinica_doctor_cobra'] = $request->boolean('clinica_doctor_cobra');
        $datos['tipo_cambio_usd'] = (float) ($datos['tipo_cambio_usd'] ?? 0) > 0 ? round((float) $datos['tipo_cambio_usd'], 3) : null;

        // Logo propio de la sucursal (sin logo propio usa el de la empresa)
        unset($datos['logo_suc']);
        if ($request->hasFile('logo_suc')) {
            LogoNegocio::borrar($sucursal->logo_suc);
            $datos['logo_suc'] = LogoNegocio::guardar($request->file('logo_suc'), $sucursal->IdEmpresa.'_suc'.$sucursal->id_empresa_negocio);
        } elseif ($request->boolean('quitar_logo_suc') && $sucursal->logo_suc) {
            LogoNegocio::borrar($sucursal->logo_suc);
            $datos['logo_suc'] = null;
        }

        $antes = Bitacora::foto('empresa_negocios', ['id_empresa_negocio' => $sucursal->id_empresa_negocio]);
        DB::transaction(function () use ($sucursal, $datos) {
            // Bloqueo: si en este momento alguien está cobrando, se espera a que termine
            EmpresaNegocio::where('id_empresa_negocio', $sucursal->id_empresa_negocio)->lockForUpdate()->first();
            $sucursal->update($datos);
        });
        $cambios = Bitacora::diferencias($antes, Bitacora::foto('empresa_negocios', ['id_empresa_negocio' => $sucursal->id_empresa_negocio]),
            self::ETIQUETAS_BITACORA, true);
        if ($cambios) {
            // Cambiar una serie o su correlativo puede repetir números en SUNAT; los descuentos y cortesías tocan la caja
            $delicados = array_filter(array_keys($cambios), fn ($c) => preg_match('/^(Fse|Fnu|Bse|Bnu|Ser|Num)|permite_|descuento|control_stock/', $c));
            Bitacora::registrar('config.sucursal', "Cambió la configuración de la sucursal {$sucursal->nombre_comercial}", $cambios,
                ['referencia' => ['sucursal', $sucursal->id_empresa_negocio], 'alerta' => (bool) $delicados]);
        }

        return redirect()->route('sucursales.index')->with('success', "Sucursal {$sucursal->nombre_comercial} actualizada.");
    }

    // ------------------------------------------------------------------ nueva sucursal

    public function create()
    {
        $this->autorizar();
        $ruc = Auth::user()->IdEmpresa;

        return view('empresas.sucursales.create', [
            'series' => self::SERIES, 'sugeridas' => SucursalNueva::seriesSugeridas($ruc),
            'sucursales' => EmpresaNegocio::where('IdEmpresa', $ruc)->orderBy('id_empresa_negocio')->get(['id_empresa_negocio', 'nombre_comercial']),
        ]);
    }

    public function store(Request $request)
    {
        $this->autorizar();
        $ruc = Auth::user()->IdEmpresa;
        foreach (self::SERIES as $c) {
            $request->merge([$c['serie'] => strtoupper(trim((string) $request->input($c['serie'])))]);
        }
        $reglas = [
            'nombre_comercial' => 'required|string|max:255', 'direccion' => 'required|string|max:255',
            'ubigeo' => 'required|digits:6', 'telefono' => 'nullable|string|max:150', 'correo' => 'nullable|email|max:255',
            'codigofiscal' => 'nullable|digits:4', 'copiar_de' => 'nullable|integer',
        ];
        $nombres = ['nombre_comercial' => 'el nombre de la sucursal', 'direccion' => 'la dirección', 'ubigeo' => 'la ciudad o distrito',
            'codigofiscal' => 'el código de establecimiento SUNAT'];
        foreach (self::SERIES as $c) {
            $reglas[$c['serie']] = ['required', 'regex:'.$c['regex']];
            $nombres[$c['serie']] = 'la serie de '.mb_strtolower($c['nombre']);
        }
        $d = $request->validate($reglas, ['regex' => 'Revisa :attribute (4 caracteres, ej. F002).'], $nombres);

        $errores = [];
        foreach (self::SERIES as $c) {
            if ($otra = EmpresaNegocio::where('IdEmpresa', $ruc)->where($c['serie'], $d[$c['serie']])->value('nombre_comercial')) {
                $errores[$c['serie']] = "La serie {$d[$c['serie']]} ya la usa la sucursal {$otra}.";
            }
        }
        if ($errores) {
            return back()->withInput()->withErrors($errores);
        }
        $d = array_merge($d, Ubigeo::partes($d['ubigeo']) ?? []);
        $d['nombre_comercial'] = mb_strtoupper(trim($d['nombre_comercial']));
        $d['direccion'] = mb_strtoupper(trim($d['direccion']));

        $sucursal = SucursalNueva::crear(Auth::user(), $d, $d['copiar_de'] ?? null);

        return redirect()->route('sucursales.index')->with('success', "Sucursal {$sucursal->nombre_comercial} creada con sus propias series. "
            .'Ahora crea sus usuarios en Usuarios eligiendo esta sucursal; al entrar, trabajarán directo en ella.');
    }

    /**
     * El administrador pasa a trabajar en otra sucursal (sus ventas, caja y reportes serán de esa sucursal).
     * Su turno de caja es de cada sucursal: el que tenga abierto queda abierto en la sucursal que deja y lo retoma al volver.
     */
    /** El usuario pasa a trabajar en otra sucursal de su empresa (el administrador, al cambiar o al elegirla en el login) */
    public static function moverUsuario(User $user, int $sucursal): void
    {
        DB::transaction(function () use ($user, $sucursal) {
            DB::table('users')->where('IdUsuario', $user->IdUsuario)->update(['id_empresa_negocio' => $sucursal]);
            DB::table('role_user')->where('user_IdUsuario', $user->IdUsuario)->update(['id_empresa_negocio' => $sucursal]);
        });
        $user->id_empresa_negocio = $sucursal;
        $user->syncOriginal();
        Estudio::recordar($user);
    }

    public function cambiar(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();
        if (DemoDatos::esUsuarioDemo($user)) {
            return back()->with('error', 'En la demo cada tipo de negocio tiene su propia sucursal: sal del sistema y elige otro rubro al ingresar.');
        }
        $destino = $this->sucursal((int) $request->input('id'));
        $turnoQueDeja = Turno::abiertoDe($user);
        self::moverUsuario($user, (int) $destino->id_empresa_negocio);
        $turnoAqui = Turno::abiertoDe($user);

        $mensaje = "Ahora trabajas en la sucursal {$destino->nombre_comercial}."
            .($turnoQueDeja ? ' Tu turno de caja de la otra sucursal sigue abierto: lo retomas al volver.' : '')
            .($turnoAqui ? ' Aquí sigues con tu turno N° '.$turnoAqui->id_turno.' abierto.' : ' Para vender aquí, abre tu turno de caja.');

        return redirect()->route('dashboard')->with('success', $mensaje);
    }
}

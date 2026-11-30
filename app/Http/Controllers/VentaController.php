<?php

namespace App\Http\Controllers;

use App\Models\MedioPago;
use App\Models\Turno;
use App\Support\Acciones;
use App\Support\AnulacionVenta;
use App\Support\Bitacora;
use App\Support\Cambios;
use App\Support\ComprobantesTelegram;
use App\Support\ConsultaPeru;
use App\Support\Contingencia;
use App\Support\Impresion\ComprobantePdf;
use App\Support\Notas;
use App\Support\SucursalesVisibles;
use App\Support\Sunat\SunatService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class VentaController extends Controller
{
    private function autorizar(): void
    {
        abort_unless(Auth::user()->esAdminOCaja(), 403, 'Solo Administrador o Caja ven el panel de ventas.');
    }

    /** Sucursales que ve el usuario: el administrador todas las de su empresa; caja, solo la suya */
    private function sucursales()
    {
        return SucursalesVisibles::de(Auth::user());
    }

    private function venta($id): object
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)
            ->whereIn('id_empresa_negocio', $this->sucursales()->pluck('id_empresa_negocio'))->first();
        abort_unless($cab, 404);

        return $cab;
    }

    /** Consulta base con los filtros del formulario */
    private function consulta(Request $request)
    {
        $sucursal = SucursalesVisibles::elegida($request, Auth::user());
        $ids = SucursalesVisibles::ids(Auth::user(), $sucursal);

        $desde = $request->get('desde', now()->startOfMonth()->toDateString());
        $hasta = $request->get('hasta', now()->toDateString());
        $cliente = trim((string) $request->get('cliente'));
        $comprobante = strtoupper(trim((string) $request->get('comprobante')));

        $q = DB::table('cpe_cabecera as c')
            ->leftJoin('tipo_documento as t', 't.tdocod', '=', 'c.tdocod')
            ->leftJoin('users as u', 'u.IdUsuario', '=', 'c.IdUsuario')
            ->leftJoin('mesas as m', 'm.mes_id', '=', 'c.mes_id')
            ->whereIn('c.id_empresa_negocio', $ids)
            ->whereBetween('c.ccafem', [$desde, $hasta])
            ->when($request->filled('tipo'), fn ($w) => $w->where('c.tdocod', $request->tipo))
            ->when($cliente !== '', fn ($w) => $w->where(fn ($x) => $x->where('c.ccanom', 'like', "%$cliente%")->orWhere('c.ccandi', 'like', "$cliente%")))
            ->when($comprobante !== '', function ($w) use ($comprobante) {
                // Acepta "F001-123", "F001" o solo "123"
                if (preg_match('/^([A-Z0-9]{4})-?(\d+)?$/', $comprobante, $m) && ! ctype_digit($comprobante)) {
                    $w->where('c.serdoc', $m[1]);
                    if (! empty($m[2])) {
                        $w->where('c.numdoc', (int) $m[2]);
                    }
                } elseif (ctype_digit($comprobante)) {
                    $w->where('c.numdoc', (int) $comprobante);
                }
            })
            ->when($request->get('estado') === 'anuladas', fn ($w) => $w->whereNotNull('c.ccabaj'))
            ->when($request->get('estado') === 'vigentes', fn ($w) => $w->whereNull('c.ccabaj'))
            ->when($request->filled('sunat'), fn ($w) => $w->where('c.est_sunat', $request->sunat))
            ->when($request->filled('medio'), fn ($w) => $w->whereExists(fn ($s) => $s->select(DB::raw(1))->from('venta_medio_pago as v')
                ->whereColumn('v.IdCpe_cabecera', 'c.IdCpe_cabecera')->where('v.id_med_pag', $request->medio)));

        return [$q, compact('sucursal', 'desde', 'hasta', 'cliente', 'comprobante')];
    }

    public function index(Request $request)
    {
        $this->autorizar();
        [$q, $filtros] = $this->consulta($request);

        // Resumen sobre TODO lo filtrado (no solo la página)
        $vigentes = (clone $q)->whereNull('c.ccabaj');
        $resumen = [
            // Las notas de crédito restan y no cuentan como venta
            'total' => (float) (clone $vigentes)->sum(DB::raw(Notas::SIGNO_SQL.' * c.ccaitv')),
            'cantidad' => (clone $vigentes)->whereNotIn('c.tdocod', ['07', '08'])->count(),
            'credito' => (float) (clone $vigentes)->sum('c.totalcredito'),
            'anuladas' => (clone $q)->whereNotNull('c.ccabaj')->count(),
            'porTipo' => (clone $vigentes)->groupBy('c.tdocod', 't.tdodes')
                ->select('t.tdodes', DB::raw('COUNT(*) as n'), DB::raw('SUM('.Notas::SIGNO_SQL.' * c.ccaitv) as total'))->get(),
            'porMedio' => DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as mp', 'mp.id_med_pag', '=', 'v.id_med_pag')
                ->whereIn('v.IdCpe_cabecera', (clone $vigentes)->select('c.IdCpe_cabecera'))
                ->groupBy('mp.nom_med_pag')->select('mp.nom_med_pag', DB::raw('SUM(v.monto) as total'))->orderByDesc('total')->get(),
        ];

        $ventas = (clone $q)
            ->orderByDesc('c.ccafem')->orderByDesc('c.fecha_hora')->orderByDesc('c.IdCpe_cabecera')
            ->select('c.*', 't.tdodes', 'u.apeusu as usuario', 'm.mes_nom')
            ->paginate(100)->withQueryString();

        // Medios de pago de las ventas de la página
        $medios = DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as mp', 'mp.id_med_pag', '=', 'v.id_med_pag')
            ->whereIn('v.IdCpe_cabecera', $ventas->pluck('IdCpe_cabecera'))
            ->get(['v.IdCpe_cabecera', 'mp.nom_med_pag', 'v.monto', 'v.num_operacion'])->groupBy('IdCpe_cabecera');

        // Turnos abiertos: solo esas ventas se pueden anular o cambiar de medio de pago
        $turnosAbiertos = Turno::where('estado', 'ABIERTO')->pluck('id_turno')->all();

        return view('empresas.ventas.index', $filtros + [
            'ventas' => $ventas, 'medios' => $medios, 'resumen' => $resumen, 'turnosAbiertos' => $turnosAbiertos,
            // Las que le llegaron al cliente por Telegram (✈️)
            'telegram' => ComprobantesTelegram::enviados($ventas->pluck('IdCpe_cabecera')->map(fn ($id) => (int) $id)->all()),
            'sucursales' => $this->sucursales(),
            'tipos' => DB::table('tipo_documento')->orderBy('tdocod')->get(),
            'mediosPago' => MedioPago::whereIn('id_empresa_negocio', SucursalesVisibles::ids(Auth::user(), $filtros['sucursal']))->get(),
            'empresa' => DB::table('empresa')->where('IdEmpresa', Auth::user()->IdEmpresa)->first(),
        ]);
    }

    public function detalle($id)
    {
        $this->autorizar();
        $cab = $this->venta($id);

        return response()->json([
            'cabecera' => $cab,
            'detalle' => DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->get(['cdedes', 'cdecan', 'cdepuni', 'cdevve']),
            'medios' => DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as mp', 'mp.id_med_pag', '=', 'v.id_med_pag')
                ->where('v.IdCpe_cabecera', $id)->get(['v.id_med_pag', 'mp.nom_med_pag', 'v.monto']),
            'usuario' => DB::table('users')->where('IdUsuario', $cab->IdUsuario)->value('apeusu'),
            'anuladoPor' => $cab->IdUsuario_baja ? DB::table('users')->where('IdUsuario', $cab->IdUsuario_baja)->value('apeusu') : null,
        ]);
    }

    /** "Boleta B001-25" para la bitácora */
    private static function documento(object $cab): string
    {
        $tipos = ['01' => 'Factura', '03' => 'Boleta', '07' => 'Nota de crédito', '08' => 'Nota de débito', '13' => 'Nota de venta'];

        return ($tipos[$cab->tdocod] ?? 'Comprobante').' '.$cab->serdoc.'-'.$cab->numdoc;
    }

    /** Ventas de un turno ya cerrado no se tocan: cambiarían el cuadre de caja que ya se entregó */
    private function validarTurnoAbierto(object $cab): ?string
    {
        if (! $cab->id_turno || ! Turno::where('id_turno', $cab->id_turno)->where('estado', 'ABIERTO')->exists()) {
            return 'Esta venta pertenece a un turno ya CERRADO; no se puede modificar.';
        }

        return null;
    }

    public function actualizarMedios(Request $request, $id)
    {
        $this->autorizar();
        if (! Auth::user()->puede('medio_pago')) {
            return response()->json(['success' => false, 'message' => Acciones::mensaje('medio_pago')]);
        }
        $cab = $this->venta($id);
        $request->validate([
            'medios' => 'required|array|min:1',
            'medios.*.id_med_pag' => 'required|integer',
            'medios.*.monto' => 'required|numeric|min:0.01',
        ]);

        if ($cab->ccabaj) {
            return response()->json(['success' => false, 'message' => 'La venta está anulada.']);
        }
        if ($cab->estadopago !== 'CONTADO') {
            return response()->json(['success' => false, 'message' => 'Las ventas al crédito no tienen medio de pago.']);
        }
        if ($error = $this->validarTurnoAbierto($cab)) {
            return response()->json(['success' => false, 'message' => $error]);
        }

        $validos = MedioPago::where('id_empresa_negocio', $cab->id_empresa_negocio)->pluck('id_med_pag')->map(fn ($v) => (int) $v)->all();
        $lineas = collect($request->medios)->map(fn ($m) => ['id' => (int) $m['id_med_pag'], 'monto' => round((float) $m['monto'], 2)]);
        if ($lineas->pluck('id')->diff($validos)->isNotEmpty() || $lineas->pluck('id')->duplicates()->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Medio de pago no válido o repetido.']);
        }
        if (abs($lineas->sum('monto') - (float) $cab->ccaitv) > 0.01) {
            return response()->json(['success' => false, 'message' => 'Los medios suman S/ '.number_format($lineas->sum('monto'), 2)
                .' y el total de la venta es S/ '.number_format($cab->ccaitv, 2).'.']);
        }

        $nombres = MedioPago::where('id_empresa_negocio', $cab->id_empresa_negocio)->pluck('nom_med_pag', 'id_med_pag');
        $texto = fn ($filas) => collect($filas)->map(fn ($m) => ($nombres[$m['id']] ?? 'Medio '.$m['id']).' S/ '.number_format($m['monto'], 2, '.', ''))->sort()->values()->all();
        $antes = $texto(DB::table('venta_medio_pago')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->get(['id_med_pag', 'monto'])
            ->map(fn ($m) => ['id' => (int) $m->id_med_pag, 'monto' => (float) $m->monto]));

        DB::transaction(function () use ($cab, $lineas, $antes, $texto) {
            Bitacora::siCambio('venta.medios', 'Cambió el medio de pago de '.self::documento($cab), ['medios' => $antes], ['medios' => $texto($lineas)],
                ['medios' => 'Medios de pago'], ['referencia' => ['venta', $cab->IdCpe_cabecera], 'alerta' => true]);
            DB::table('venta_medio_pago')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->delete();
            foreach ($lineas as $l) {
                DB::table('venta_medio_pago')->insert([
                    'IdCpe_cabecera' => $cab->IdCpe_cabecera, 'id_med_pag' => $l['id'], 'monto' => $l['monto'],
                    'id_turno' => $cab->id_turno, 'id_empresa_negocio' => $cab->id_empresa_negocio,
                ]);
            }
        });

        return response()->json(['success' => true]);
    }

    /**
     * ¿SUNAT tiene este comprobante? (consulta de validez, como en Compras). Si el sistema lo tiene como aceptado y SUNAT
     * no, se avisa: pudo enviarse en BETA (pruebas).
     */
    public function consultarSunat($id)
    {
        $this->autorizar();
        $cab = $this->venta($id);
        if (! in_array($cab->tdocod, ['01', '03', '07', '08'], true)) {
            return response()->json(['ok' => false, 'mensaje' => 'Solo se consultan facturas, boletas y notas electrónicas.']);
        }
        $r = ConsultaPeru::validarCpe((string) $cab->IdEmpresa, $cab->tdocod, (string) $cab->serdoc, (string) (int) $cab->numdoc, (string) $cab->ccafem, (float) $cab->ccaitv);
        if ($r['ok'] && str_contains((string) $r['estado'], 'NO EXISTE') && in_array($cab->est_sunat, ['ACEPTADO', 'OBSERVADO'], true)) {
            $r['mensaje'] = 'SUNAT NO lo tiene, aunque aquí figura '.$cab->est_sunat.': es probable que se haya enviado en BETA (pruebas). Pide a soporte que lo regrese a pendiente para enviarlo en producción.';
            $r['color'] = 'rose';
        }

        return response()->json($r + ['numero' => $cab->serdoc.'-'.$cab->numdoc]);
    }

    public function anular(Request $request, $id)
    {
        $this->autorizar();
        if (! Auth::user()->puede('anular_ventas')) {
            return response()->json(['success' => false, 'message' => Acciones::mensaje('anular_ventas')]);
        }
        $request->validate(['motivo' => 'required|string|min:5|max:70'], [], ['motivo' => 'Motivo']);
        $cab = $this->venta($id);

        if ($cab->ccabaj) {
            return response()->json(['success' => false, 'message' => 'La venta ya está anulada.']);
        }
        // Lo devuelto en un cambio ya volvió al stock: anularla entera lo devolvería dos veces
        if (Cambios::tiene((int) $cab->IdCpe_cabecera)) {
            return response()->json(['success' => false, 'message' => 'Esta venta tuvo un cambio de producto: ya no se puede anular completa.']);
        }
        $esNota = in_array($cab->tdocod, ['07', '08'], true);
        // Las notas de crédito y débito no van a la caja: solo se dan de baja ante SUNAT (no dependen del turno)
        if ($esNota && ! in_array($cab->est_sunat, ['ACEPTADO', 'OBSERVADO'], true)) {
            return response()->json(['success' => false, 'message' => 'La nota está '.($cab->est_sunat ?: 'PENDIENTE').' en SUNAT: solo se da de baja cuando está ACEPTADA.']);
        }
        if (! $esNota && ($error = $this->validarTurnoAbierto($cab))) {
            return response()->json(['success' => false, 'message' => $error]);
        }

        // Factura o boleta ya informada a SUNAT: se anula con Comunicación de Baja (la venta se anula cuando SUNAT la acepta).
        // La de contingencia (en papel) que SUNAT todavía no tiene se anula aquí mismo.
        $papelSinEnviar = Contingencia::esSerie($cab->serdoc) && in_array($cab->est_sunat ?: 'PENDIENTE', Contingencia::porEnviar(), true);
        // Si la empresa lo activó, la boleta o factura que aún no se envía a SUNAT se anula aquí, como una nota de venta
        if ($cab->tdocod !== '13' && ! $papelSinEnviar && ! AnulacionVenta::sinEnviarASunat($cab)) {
            try {
                $r = SunatService::paraUsuario(Auth::user())->comunicarBaja((int) $cab->IdCpe_cabecera, trim($request->motivo));
                if ($r['ok']) {
                    Bitacora::registrar('venta.baja', 'Pidió a SUNAT la baja de '.self::documento($cab).' (S/ '.number_format((float) $cab->ccaitv, 2).')', null,
                        ['referencia' => ['venta', $cab->IdCpe_cabecera], 'alerta' => true, 'datos' => ['motivo' => trim($request->motivo)]]);
                }
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['success' => false, 'message' => 'Error al comunicar la baja: '.$e->getMessage()]);
            }

            return response()->json(['success' => $r['ok'], 'message' => $r['mensaje']]);
        }

        try {
            $devueltos = AnulacionVenta::anular((int) $cab->IdCpe_cabecera, $request->motivo, Auth::id());
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => 'No se puede anular: '.$e->getMessage()]);
        }

        if ($devueltos === null) {
            return response()->json(['success' => false, 'message' => 'La venta ya fue anulada por otro usuario.']);
        }
        Bitacora::registrar('venta.anular', 'Anuló '.self::documento($cab).' (S/ '.number_format((float) $cab->ccaitv, 2).')', null,
            ['referencia' => ['venta', $cab->IdCpe_cabecera], 'alerta' => true, 'datos' => ['motivo' => trim($request->motivo), 'stock_devuelto' => $devueltos]]);

        return response()->json(['success' => true, 'message' => 'Venta anulada.'.($devueltos ? " Se devolvió al stock lo vendido ($devueltos movimiento(s) de kardex)." : '')]);
    }

    /**
     * Comprobante RECHAZADO por SUNAT que ya no se va a corregir (por ejemplo, de años anteriores): sale de pendientes
     * y queda marcado como DESCARTADO. Para SUNAT nunca existió, así que no lleva comunicación de baja.
     * No devuelve stock ni anula cobros: la venta sí se hizo (si corresponde, se emite un comprobante nuevo).
     */
    public function descartar(Request $request, $id)
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador descarta comprobantes rechazados.');
        $request->validate(['motivo' => 'required|string|min:5|max:70'], [], ['motivo' => 'Motivo']);
        $cab = $this->venta($id);
        if ($cab->ccabaj) {
            return response()->json(['success' => false, 'message' => 'El comprobante ya está anulado o descartado.']);
        }
        if (! in_array($cab->tdocod, ['01', '03', '07', '08'], true) || $cab->est_sunat !== 'RECHAZADO') {
            return response()->json(['success' => false, 'message' => 'Solo se descartan comprobantes RECHAZADOS por SUNAT.']);
        }
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
            'ccabaj' => 'DESCARTADO '.now()->format('d/m/Y H:i'), 'motivo_baja' => mb_substr(trim($request->motivo), 0, 70), 'IdUsuario_baja' => Auth::id(),
        ]);
        Bitacora::registrar('venta.descartar', 'Descartó el comprobante rechazado '.self::documento($cab), null,
            ['referencia' => ['venta', $cab->IdCpe_cabecera], 'alerta' => true, 'datos' => ['motivo' => trim($request->motivo)]]);

        return response()->json(['success' => true, 'message' => 'Comprobante descartado: ya no sale en pendientes de SUNAT.']);
    }

    // ------------------------------------------------------------------ WhatsApp

    /**
     * Mensaje del comprobante por WhatsApp si la sucursal no escribió el suyo. Sin emojis: WhatsApp de escritorio los
     * cambia por «�» cuando llegan en el enlace.
     */
    public const MENSAJE_WHATSAPP = "Hola {cliente}, gracias por tu compra en *{empresa}*.\nTe enviamos tu {tipo} *{numero}* por *S/ {total}*.\n\nDescarga tu comprobante en PDF:\n{link}";

    /** El mensaje con los datos del comprobante; si la sucursal no puso {link}, el enlace va al final */
    public static function mensajeWhatsapp(?string $plantilla, array $datos): string
    {
        $plantilla = trim((string) $plantilla) ?: self::MENSAJE_WHATSAPP;
        if (! str_contains($plantilla, '{link}')) {
            $plantilla .= "\n{link}";
        }

        $texto = strtr($plantilla, collect($datos)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => (string) $v])->all());

        // Sin nombre (cliente varios): «Hola , gracias» queda «Hola, gracias»
        return preg_replace('/ +([,.])/u', '$1', $texto);
    }

    /** Celular para WhatsApp con código de país (9 dígitos de Perú → 51…), o null */
    private static function celular(?string $numero): ?string
    {
        $n = preg_replace('/\D/', '', (string) $numero);
        if (strlen($n) === 9 && str_starts_with($n, '9')) {
            return '51'.$n;
        }

        return strlen($n) >= 10 && strlen($n) <= 15 ? $n : null;
    }

    /**
     * Datos para enviar el comprobante por WhatsApp: el celular guardado (de la venta o del cliente),
     * el mensaje y el enlace al PDF A4 (enlace firmado: el cliente lo abre sin usuario ni contraseña).
     */
    public function whatsapp($id)
    {
        $this->autorizar();
        $cab = $this->venta($id);
        $cliente = $cab->ccandi && $cab->ccandi !== '00000000'
            ? DB::table('cliente')->where('clinum', $cab->ccandi)->where('rucemp', $cab->IdEmpresa)->first(['telefono']) : null;
        $sucursal = DB::table('empresa_negocios')->where('id_empresa_negocio', $cab->id_empresa_negocio)->first();
        $empresa = ($sucursal->nombre_comercial ?? null) ?: DB::table('empresa')->where('IdEmpresa', $cab->IdEmpresa)->value('NomEmpresa');
        $tipo = DB::table('tipo_documento')->where('tdocod', $cab->tdocod)->value('tdodes') ?: 'comprobante';
        $numero = $cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT);
        $pdf = URL::signedRoute('comprobante.pdf', ['id' => $cab->IdCpe_cabecera]);

        return response()->json([
            'telefono' => self::celular($cab->telefono_cliente) ?? self::celular($cliente->telefono ?? null),
            'cliente' => $cab->ccanom, 'numero' => $numero, 'archivo' => $numero.'.pdf', 'pdf' => $pdf,
            'texto' => self::mensajeWhatsapp($sucursal->mensaje_whatsapp ?? null, [
                'cliente' => preg_match('/VARIOS|PORTADOR/', (string) $cab->ccanom) ? '' : mb_convert_case(mb_strtolower(trim((string) $cab->ccanom)), MB_CASE_TITLE),
                'empresa' => $empresa, 'tipo' => mb_strtolower($tipo), 'numero' => $numero, 'total' => number_format((float) $cab->ccaitv, 2), 'link' => $pdf,
            ]),
        ]);
    }

    /** Descarga directa del PDF A4 del comprobante */
    public function pdf($id)
    {
        $this->autorizar();
        $cab = $this->venta($id);
        [$nombre, $contenido] = ComprobantePdf::generar((int) $cab->IdCpe_cabecera);

        return response($contenido, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$nombre.'"']);
    }

    /** Guarda el celular en la venta y en el cliente (para la próxima vez) */
    public function telefono(Request $request, $id)
    {
        $this->autorizar();
        $cab = $this->venta($id);
        $request->validate(['telefono' => 'required|string|max:20'], [], ['telefono' => 'el número de WhatsApp']);
        $celular = self::celular($request->telefono);
        if (! $celular) {
            return response()->json(['ok' => false, 'mensaje' => 'Escribe el celular de 9 dígitos (ej. 987654321) o con código de país.']);
        }
        $guardar = str_starts_with($celular, '51') ? substr($celular, 2) : $celular;
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update(['telefono_cliente' => $guardar]);
        if ($cab->ccandi && $cab->ccandi !== '00000000') {
            DB::table('cliente')->where('clinum', $cab->ccandi)->where('rucemp', $cab->IdEmpresa)->update(['telefono' => $guardar]);
        }

        return response()->json(['ok' => true, 'telefono' => $celular]);
    }

    /**
     * Telegram desde el Panel de ventas: si el cliente usa el sistema y activó Avisos por Telegram (y la empresa es una
     * de las propias), le llega el PDF por el bot de un clic. Si no, la pantalla abre su Telegram con el mensaje.
     *
     * @return JsonResponse {ok, bot, enviados}
     */
    public function telegram($id): JsonResponse
    {
        $this->autorizar();
        $cab = $this->venta($id);
        if (ComprobantesTelegram::emisorPermitido((string) $cab->IdEmpresa) && ComprobantesTelegram::destinos((string) $cab->ccandi)) {
            $enviados = ComprobantesTelegram::enviar((int) $cab->IdCpe_cabecera, true);

            return response()->json(['ok' => $enviados > 0, 'bot' => true, 'enviados' => $enviados,
                'mensaje' => $enviados ? '' : 'Telegram no respondió. Intenta en un momento.']);
        }

        return response()->json(['ok' => true, 'bot' => false]);
    }

    /** PDF A4 del comprobante para el cliente (enlace firmado que va en el WhatsApp; sin sesión) */
    public function pdfPublico($id)
    {
        [$nombre, $pdf] = ComprobantePdf::generar((int) $id);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$nombre.'"']);
    }

    /** Excel (CSV) con todo lo filtrado */
    public function exportar(Request $request)
    {
        $this->autorizar();
        [$q] = $this->consulta($request);
        $filas = (clone $q)->orderBy('c.fecha_hora')->select('c.*', 't.tdodes', 'u.apeusu as usuario')->get();
        $medios = DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as mp', 'mp.id_med_pag', '=', 'v.id_med_pag')
            ->whereIn('v.IdCpe_cabecera', $filas->pluck('IdCpe_cabecera'))->get()->groupBy('IdCpe_cabecera');

        return response()->streamDownload(function () use ($filas, $medios) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel lea las tildes
            fputcsv($out, ['Fecha', 'Hora', 'Tipo', 'Serie', 'Número', 'Doc. cliente', 'Cliente', 'Gravado', 'Exonerado', 'IGV', 'Total',
                'Condición', 'Medios de pago', 'Estado SUNAT', 'Anulado', 'Motivo anulación', 'Usuario'], ';');
            foreach ($filas as $f) {
                fputcsv($out, [
                    Carbon::parse($f->ccafem)->format('d/m/Y'), Carbon::parse($f->fecha_hora)->format('H:i'),
                    $f->tdodes, $f->serdoc, $f->numdoc, $f->ccandi, $f->ccanom,
                    number_format($f->ccatvg, 2, '.', ''), number_format($f->ccatexo, 2, '.', ''), number_format($f->ccaigv, 2, '.', ''),
                    number_format($f->ccaitv, 2, '.', ''), $f->estadopago,
                    ($medios[$f->IdCpe_cabecera] ?? collect())->map(fn ($m) => $m->nom_med_pag.' '.number_format($m->monto, 2, '.', ''))->implode(' / '),
                    $f->est_sunat, $f->ccabaj ? 'SÍ' : '', $f->motivo_baja, $f->usuario,
                ], ';');
            }
            fclose($out);
        }, 'ventas_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Central\Cliente;
use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Models\User;
use App\Support\AnulacionVenta;
use App\Support\Bitacora;
use App\Support\ConsultaPeru;
use App\Support\Contingencia;
use App\Support\EliminarPrueba;
use App\Support\Impresion\ComprobantePdf;
use App\Support\Sunat\CambioFecha;
use App\Support\Sunat\EnviadoEnBeta;
use App\Support\Sunat\GuiaRemision;
use App\Support\Sunat\SunatService;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\VisibilidadPanel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Comprobantes SUNAT de una empresa desde el panel (sin entrar a su base de datos): ver los pendientes y rechazados,
 * consultarlos o enviarlos a SUNAT, corregir la fecha de los vencidos, marcarlos como aceptados, descartarlos o anularlos.
 * Cada acción va de uno en uno (la pantalla manda varios a la vez y muestra el resultado en cada fila).
 * No se borran, salvo las pruebas (de impresión) que SUNAT no tiene: el último de su serie, y el correlativo regresa.
 */
class ComprobanteController extends Controller
{
    public const FILTROS = ['pendientes' => 'Pendientes de SUNAT', 'rechazados' => 'Rechazados', 'todos' => 'Todos', 'resumenes' => '🧾 Resúmenes enviados', 'guias' => '🚚 Guías', 'pruebas' => '🗑 Borrar pruebas'];

    /** Comprobantes por página en la lista (el primero es el de siempre) */
    public const POR_PAGINA = [100, 200, 500];

    private const ACCIONES = ['consultar', 'enviar', 'fecha', 'aceptado', 'descartar', 'anular', 'eliminar', 'beta'];

    private function autorizar(Cliente $cliente): void
    {
        $yo = Auth::guard('superadmin')->user();
        abort_unless(VisibilidadPanel::puedeVer($yo, $cliente), 404);
    }

    public function index(Request $request, Cliente $cliente): View
    {
        $this->autorizar($cliente);
        $filtro = array_key_exists($request->get('filtro'), self::FILTROS) ? $request->get('filtro') : 'pendientes';
        if ($filtro === 'resumenes') {
            return $this->resumenes($request, $cliente);
        }
        if ($filtro === 'guias') {
            return $this->guias($request, $cliente);
        }
        $q = trim((string) $request->get('q'));
        $anio = (int) $request->get('anio');
        $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('desde')) ? $request->get('desde') : null;
        $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('hasta')) ? $request->get('hasta') : null;
        // Cuántos por página: 100 de siempre o hasta 500 (para revisar o reenviar muchos pendientes de una vez)
        $porPagina = in_array((int) $request->get('por'), self::POR_PAGINA, true) ? (int) $request->get('por') : self::POR_PAGINA[0];

        // Pendiente =todo lo que no está aceptado, anulado ni rechazado (cualquier otro estado, incluso escrito distinto
        // o vacío), igual que cuenta el Tablero; así lo que allí sale "por revisar" siempre aparece aquí
        // ("ACEPTADO CO" de los importados del sistema antiguo también cuenta como aceptado)
        $pendiente = fn ($x) => $x->whereNull('est_sunat')->orWhereRaw("UPPER(TRIM(est_sunat)) NOT REGEXP '^(ACEPTAD|OBSERVAD|ANULAD|RECHAZAD)'");
        $rechazado = fn ($w) => $w->whereRaw("UPPER(TRIM(est_sunat)) REGEXP '^RECHAZAD'");

        [$lista, $conteo, $anios, $dias] = Tenancy::en($cliente->base_datos, function () use ($filtro, $q, $anio, $desde, $hasta, $request, $pendiente, $rechazado, $porPagina) {
            $base = fn () => DB::table('cpe_cabecera')->whereIn('tdocod', SunatService::TIPOS_ELECTRONICOS)->whereNull('ccabaj');
            // Borrar pruebas: los últimos emitidos de todo tipo (también notas de venta y anulados), del más reciente al más antiguo
            $ultimos = $filtro === 'pruebas';
            $lista = ($ultimos ? DB::table('cpe_cabecera')->whereIn('tdocod', ['01', '03', '07', '08', '13']) : $base())
                ->when($filtro === 'pendientes', fn ($w) => $w->where($pendiente))
                ->when($filtro === 'rechazados', $rechazado)
                ->when($anio, fn ($w) => $w->whereYear('ccafem', $anio))
                ->when($desde, fn ($w) => $w->where('ccafem', '>=', $desde))->when($hasta, fn ($w) => $w->where('ccafem', '<=', $hasta))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw("CONCAT(serdoc, '-', numdoc) LIKE ?", ["%{$q}%"])->orWhere('ccanom', 'like', "%{$q}%")->orWhere('ccandi', $q)))
                ->when($ultimos, fn ($w) => $w->orderByDesc('IdCpe_cabecera'), fn ($w) => $w->orderBy('ccafem')->orderBy('IdCpe_cabecera'))
                ->paginate($porPagina, ['IdCpe_cabecera', 'tdocod', 'serdoc', 'numdoc', 'ccafem', 'ccanom', 'ccandi', 'ccaitv', 'est_sunat', 'ccadessun', 'ccasunrescod', 'ccabaj'], 'pagina', (int) $request->get('pagina', 1))
                ->withQueryString();
            $conteo = [
                'pendientes' => $base()->where($pendiente)->count(),
                'rechazados' => $rechazado($base())->count(),
                'guias' => Schema::hasTable('gre_cabecera') ? self::guiasPorRevisar()->count() : 0,
            ];
            $anios = $base()->selectRaw('DISTINCT YEAR(ccafem) AS a')->orderByDesc('a')->pluck('a');
            // Días con boletas (y sus notas) sin resumen: se envían de un clic, como en el sistema de la empresa
            $dias = self::boletasSinResumen()->groupBy('ccafem')->orderBy('ccafem')
                ->select('ccafem', DB::raw('COUNT(*) as cantidad'), DB::raw('SUM(ccaitv) as total'))->get();

            return [$lista, $conteo, $anios, $dias];
        });

        return view('admin.clientes.comprobantes', compact('cliente', 'lista', 'conteo', 'anios', 'filtro', 'q', 'anio', 'desde', 'hasta', 'dias', 'porPagina'));
    }

    /**
     * Una acción sobre un comprobante; responde cómo quedó para pintar su fila al instante.
     *
     * @return JsonResponse {ok, estado, mensaje, fecha, vencido, anulado}
     */
    public function accion(Request $request, Cliente $cliente, int $id): JsonResponse
    {
        $this->autorizar($cliente);
        $d = $request->validate(['accion' => 'required|in:'.implode(',', self::ACCIONES), 'motivo' => 'nullable|string|max:70']);
        $motivo = trim((string) ($d['motivo'] ?? '')) ?: match ($d['accion']) {
            'descartar' => 'RECHAZADO POR SUNAT - DESCARTADO DESDE EL PANEL',
            'anular' => 'ANULADO DESDE EL PANEL',
            default => '',
        };
        $quien = Auth::guard('superadmin')->user()->nombre;

        return response()->json(Tenancy::en($cliente->base_datos, function () use ($d, $id, $motivo, $quien) {
            $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->first();
            if (! $cab) {
                return ['ok' => false, 'mensaje' => 'Comprobante no encontrado.'];
            }
            // Las acciones que mueven stock o cambian la fecha necesitan un usuario de la empresa (su administrador), sin abrir sesión
            $admin = User::join('role_user as ru', 'ru.user_IdUsuario', '=', 'users.IdUsuario')->where('ru.role_id', 2)->orderBy('users.IdUsuario')->first(['users.*']);
            if ($admin) {
                Auth::guard('web')->setUser($admin);
            }
            // Prueba de impresión: se borra del todo y el correlativo regresa (la fila desaparece de la lista)
            if ($d['accion'] === 'eliminar') {
                try {
                    $numero = EliminarPrueba::ejecutar($id, $admin?->IdUsuario);
                } catch (\Throwable $e) {
                    return ['ok' => false, 'estado' => $cab->est_sunat ?: 'PENDIENTE', 'mensaje' => 'No se borra: '.mb_substr($e->getMessage(), 0, 300),
                        'fecha' => Carbon::parse($cab->ccafem)->format('d/m/Y'), 'anulado' => (bool) $cab->ccabaj, 'vencido' => false];
                }
                Bitacora::registrar('venta.soporte', "Soporte borró la prueba {$numero} (el correlativo regresó)", null, [
                    'usuario' => null, 'nombre' => mb_substr('Soporte: '.$quien, 0, 120), 'sucursal' => (int) $cab->id_empresa_negocio, 'empresa' => $cab->IdEmpresa,
                    'alerta' => true, 'datos' => ['total' => (float) $cab->ccaitv, 'cliente' => $cab->ccanom],
                ]);

                return ['ok' => true, 'eliminado' => true, 'mensaje' => "Borrado {$numero}: el próximo comprobante vuelve a usar ese número."];
            }
            try {
                $this->aplicar($d['accion'], $cab, $motivo, $quien, $admin);
                $ok = true;
                $error = null;
            } catch (\Throwable $e) {
                $ok = false;
                $error = mb_substr($e->getMessage(), 0, 300);
            }
            $c = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->first();

            return ['ok' => $ok, 'estado' => $c->est_sunat ?: 'PENDIENTE', 'mensaje' => $error ?? (string) $c->ccadessun,
                'fecha' => Carbon::parse($c->ccafem)->format('d/m/Y'), 'anulado' => (bool) $c->ccabaj,
                'vencido' => ! $c->ccabaj && in_array($c->est_sunat ?: 'PENDIENTE', SunatService::ESTADOS_REENVIABLES, true) && CambioFecha::vencido($c)];
        }));
    }

    /**
     * Boletas (y sus notas) por resumen diario, como lo hace la empresa: se agrupan por sucursal y fecha y en cada grupo
     * va todo lo pendiente de ese día (SUNAT lo recibe junto). Devuelve cómo quedó cada comprobante marcado.
     */
    /**
     * Los resúmenes diarios que se enviaron (desde la empresa, el envío programado o este panel): cuándo, de qué día,
     * cuántas boletas llevó, su ticket y cómo respondió SUNAT. Los que siguen EN PROCESO se consultan solos cada hora.
     */
    private function resumenes(Request $request, Cliente $cliente): View
    {
        $resumenes = Tenancy::en($cliente->base_datos, fn () => DB::table('resumenes as r')->leftJoin('users as u', 'u.IdUsuario', '=', 'r.IdUsuario')
            ->leftJoin('empresa_negocios as s', 's.id_empresa_negocio', '=', 'r.id_empresa_negocio')
            ->orderByDesc('r.res_id')->select('r.*', 'u.apeusu', 'u.name', 's.nombre_comercial')
            ->paginate(50, ['*'], 'pagina', (int) $request->get('pagina', 1))->withQueryString());

        return view('admin.clientes.resumenes', ['cliente' => $cliente, 'resumenes' => $resumenes, 'filtro' => 'resumenes']);
    }

    /** Guías por revisar, igual que las cuenta el Tablero: pendientes, con error o rechazadas (no las aceptadas, anuladas ni enviadas) */
    private static function guiasPorRevisar()
    {
        return DB::table('gre_cabecera')->where(fn ($x) => $x->whereNull('est_sunat')
            ->orWhereRaw("UPPER(TRIM(est_sunat)) NOT REGEXP '^(ACEPTAD|OBSERVAD|ANULAD)' AND UPPER(TRIM(est_sunat)) NOT IN ('ENVIADO', 'EN PROCESO', 'GENERADO', 'EN RESUMEN')"));
    }

    /** Guías de remisión de la empresa: enviar, consultar, anular o borrar (las que no llegaron a SUNAT) */
    private function guias(Request $request, Cliente $cliente): View
    {
        $estado = in_array($request->get('estado'), ['enviadas', 'todas'], true) ? $request->get('estado') : '';
        $todas = $estado === 'todas';
        $q = trim((string) $request->get('q'));
        // Del Tablero llega con su periodo, para ver las mismas guías que cuenta allí
        $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('desde')) ? $request->get('desde') : null;
        $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->get('hasta')) ? $request->get('hasta') : null;
        [$guias, $porRevisar] = Tenancy::en($cliente->base_datos, function () use ($estado, $q, $desde, $hasta, $request) {
            if (! Schema::hasTable('gre_cabecera')) {
                return [collect(), 0];
            }
            $lista = (match ($estado) {
                'todas' => DB::table('gre_cabecera'),
                'enviadas' => DB::table('gre_cabecera')->where('est_sunat', 'ENVIADO'),
                default => self::guiasPorRevisar(),
            })
                ->when($desde, fn ($w) => $w->where('fecha_emision', '>=', $desde))->when($hasta, fn ($w) => $w->where('fecha_emision', '<=', $hasta))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw("CONCAT(serie, '-', numero) LIKE ?", ["%{$q}%"])
                    ->orWhere('dest_nom', 'like', "%{$q}%")->orWhere('dest_num', $q)->orWhere('doc_numero', 'like', "%{$q}%")))
                ->orderByDesc('fecha_emision')->orderByDesc('gre_id')
                ->paginate(100, ['gre_id', 'serie', 'numero', 'fecha_emision', 'motivo', 'dest_nom', 'dest_num', 'doc_numero', 'est_sunat', 'mensaje'],
                    'pagina', (int) $request->get('pagina', 1))->withQueryString();

            return [$lista, self::guiasPorRevisar()->count()];
        });

        return view('admin.clientes.guias', ['cliente' => $cliente, 'guias' => $guias, 'porRevisar' => $porRevisar, 'todas' => $todas, 'estado' => $estado, 'q' => $q,
            'desde' => $desde, 'hasta' => $hasta,
            'filtro' => 'guias', 'motivos' => GuiaRemision::MOTIVOS]);
    }

    /**
     * Una acción sobre una guía; responde cómo quedó para pintar su fila.
     *
     * @return JsonResponse {ok, estado, mensaje, anulado?, eliminado?}
     */
    public function guia(Request $request, Cliente $cliente, int $id): JsonResponse
    {
        $this->autorizar($cliente);
        $d = $request->validate(['accion' => 'required|in:enviar,consultar,anular,eliminar', 'motivo' => 'nullable|string|max:70']);
        $quien = Auth::guard('superadmin')->user()->nombre;

        return response()->json(Tenancy::en($cliente->base_datos,
            fn () => self::accionGuia($d['accion'], $id, trim((string) ($d['motivo'] ?? '')), $quien)));
    }

    /**
     * Enviar o consultar van a SUNAT. Anular la deja fuera de pendientes (si SUNAT ya la aceptó, la baja se hace en SUNAT).
     * Borrar solo las que nunca llegaron a SUNAT (pendiente, error o rechazada), igual que en el sistema de la empresa.
     *
     * @return array{ok: bool, estado?: string, mensaje: string, anulado?: bool, eliminado?: bool}
     */
    private static function accionGuia(string $accion, int $id, string $motivo, string $quien): array
    {
        $g = DB::table('gre_cabecera')->where('gre_id', $id)->first();
        if (! $g) {
            return ['ok' => false, 'mensaje' => 'Guía no encontrada.'];
        }
        $numero = $g->serie.'-'.$g->numero;
        $bitacora = fn (string $texto) => Bitacora::registrar('venta.soporte', "Soporte {$texto} la guía {$numero}", null, [
            'usuario' => null, 'nombre' => mb_substr('Soporte: '.$quien, 0, 120), 'sucursal' => (int) $g->id_empresa_negocio, 'empresa' => $g->IdEmpresa,
            'alerta' => true, 'datos' => ['motivo' => $motivo, 'destinatario' => $g->dest_nom],
        ]);

        if ($accion === 'eliminar') {
            if (! in_array($g->est_sunat, ['PENDIENTE', 'RECHAZADO', 'ERROR'], true)) {
                return ['ok' => false, 'estado' => $g->est_sunat, 'mensaje' => 'Ya fue enviada a SUNAT: no se borra, se anula.'];
            }
            DB::transaction(function () use ($id) {
                DB::table('gre_detalle')->where('gre_id', $id)->delete();
                DB::table('gre_cabecera')->where('gre_id', $id)->delete();
            });
            $bitacora('borró');

            return ['ok' => true, 'eliminado' => true, 'mensaje' => "Guía {$numero} borrada."];
        }
        if ($accion === 'anular') {
            if ($g->est_sunat === 'ANULADO') {
                return ['ok' => false, 'estado' => 'ANULADO', 'anulado' => true, 'mensaje' => 'Ya está anulada.'];
            }
            $mensaje = mb_substr('Anulada desde el panel el '.now()->format('d/m/Y H:i').($motivo !== '' ? ": {$motivo}" : ''), 0, 500);
            DB::table('gre_cabecera')->where('gre_id', $id)->update(['est_sunat' => 'ANULADO', 'mensaje' => $mensaje]);
            $bitacora('anuló');

            return ['ok' => true, 'estado' => 'ANULADO', 'anulado' => true, 'mensaje' => $mensaje];
        }

        try {
            $servicio = new GuiaRemision(Empresa::findOrFail($g->IdEmpresa), EmpresaNegocio::findOrFail($g->id_empresa_negocio));
            $r = $accion === 'enviar' ? $servicio->enviar($id) : $servicio->consultar($id);
        } catch (\RuntimeException $e) {
            $r = ['ok' => false, 'mensaje' => $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);
            $r = ['ok' => false, 'mensaje' => 'Error al enviar: '.$e->getMessage()];
        }

        return ['ok' => (bool) $r['ok'], 'estado' => DB::table('gre_cabecera')->where('gre_id', $id)->value('est_sunat') ?: 'PENDIENTE',
            'mensaje' => mb_substr((string) $r['mensaje'], 0, 300)];
    }

    /** Consulta ya el ticket de un resumen (sin esperar a la consulta automática) */
    public function ticket(Cliente $cliente, int $res): JsonResponse
    {
        $this->autorizar($cliente);

        return response()->json(Tenancy::en($cliente->base_datos, function () use ($res) {
            $r = DB::table('resumenes')->where('res_id', $res)->first();
            if (! $r) {
                return ['estado' => 'ERROR', 'mensaje' => 'Ese resumen no existe.'];
            }
            $negocio = EmpresaNegocio::findOrFail($r->id_empresa_negocio);
            try {
                return (new SunatService(Empresa::findOrFail($negocio->IdEmpresa), $negocio))->consultarTicket($res);
            } catch (\Throwable $e) {
                return ['estado' => $r->est_sunat, 'mensaje' => mb_substr($e->getMessage(), 0, 250)];
            }
        }));
    }

    /** Boletas y sus notas pendientes de resumen (sin las de contingencia, que van en papel) */
    private static function boletasSinResumen()
    {
        return DB::table('cpe_cabecera')->whereNull('ccabaj')
            ->where(fn ($q) => $q->where('tdocod', '03')->orWhere(fn ($n) => $n->whereIn('tdocod', ['07', '08'])->where('serdoc', 'like', 'B%')))
            ->whereIn('est_sunat', SunatService::ESTADOS_REENVIABLES)
            ->where('serdoc', 'not regexp', Contingencia::PATRON_SQL);
    }

    /** Resumen de un día completo (todas sus boletas pendientes, de todas las sucursales), de un clic */
    public function resumenDia(Request $request, Cliente $cliente): JsonResponse
    {
        $this->autorizar($cliente);
        $fecha = $request->validate(['fecha' => 'required|date|before_or_equal:today'])['fecha'];
        $ids = Tenancy::en($cliente->base_datos, fn () => self::boletasSinResumen()->where('ccafem', $fecha)->pluck('IdCpe_cabecera')->map(fn ($id) => (int) $id)->all());
        if (! $ids) {
            return response()->json([]);
        }
        @set_time_limit(600);

        return response()->json($this->enviarResumenes($cliente, $ids));
    }

    public function resumen(Request $request, Cliente $cliente): JsonResponse
    {
        $this->autorizar($cliente);
        $ids = array_map('intval', $request->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer'])['ids']);
        @set_time_limit(600);   // cada día marcado es un envío a SUNAT y la espera de su ticket

        return response()->json($this->enviarResumenes($cliente, $ids));
    }

    /** Envía por resumen diario las boletas de esos ids (agrupadas por sucursal y fecha) y dice cómo quedó cada una */
    private function enviarResumenes(Cliente $cliente, array $ids)
    {
        return Tenancy::en($cliente->base_datos, function () use ($ids) {
            $admin = User::join('role_user as ru', 'ru.user_IdUsuario', '=', 'users.IdUsuario')->where('ru.role_id', 2)->orderBy('users.IdUsuario')->first(['users.*']);
            if ($admin) {
                Auth::guard('web')->setUser($admin);
            }
            $boletas = DB::table('cpe_cabecera')->whereIn('IdCpe_cabecera', $ids)->whereNull('ccabaj')
                ->where(fn ($q) => $q->where('tdocod', '03')->orWhere(fn ($n) => $n->whereIn('tdocod', ['07', '08'])->where('serdoc', 'like', 'B%')))
                ->whereIn('est_sunat', SunatService::ESTADOS_REENVIABLES)->get();
            $errores = [];
            foreach ($boletas->groupBy(fn ($c) => $c->id_empresa_negocio.'|'.$c->ccafem) as $grupo) {
                $c = $grupo->first();
                try {
                    $creados = (new SunatService(Empresa::findOrFail($c->IdEmpresa), EmpresaNegocio::findOrFail($c->id_empresa_negocio)))->enviarResumen((string) $c->ccafem);
                    // SUNAT rechazó el envío: las boletas siguen pendientes y el motivo queda en el resumen
                    $rechazo = DB::table('resumenes')->whereIn('res_id', $creados)->where('est_sunat', 'ERROR')->value('res_est');
                    if ($rechazo) {
                        foreach ($grupo as $g) {
                            $errores[$g->IdCpe_cabecera] = 'SUNAT no recibió el resumen: '.mb_substr($rechazo, 0, 280);
                        }
                    }
                } catch (\Throwable $e) {
                    if (! $e instanceof \RuntimeException) {
                        report($e);
                    }
                    foreach ($grupo as $g) {
                        $errores[$g->IdCpe_cabecera] = mb_substr($e->getMessage(), 0, 300);
                    }
                }
            }

            return DB::table('cpe_cabecera')->whereIn('IdCpe_cabecera', $ids)->get()->map(fn ($c) => [
                'id' => (int) $c->IdCpe_cabecera, 'estado' => $c->est_sunat ?: 'PENDIENTE', 'anulado' => (bool) $c->ccabaj,
                'ok' => ! isset($errores[$c->IdCpe_cabecera]) && in_array($c->est_sunat, ['ACEPTADO', 'OBSERVADO', 'EN RESUMEN'], true),
                'mensaje' => $errores[$c->IdCpe_cabecera] ?? ($boletas->contains('IdCpe_cabecera', $c->IdCpe_cabecera) ? (string) $c->ccadessun
                    : 'No va por resumen: solo boletas y sus notas pendientes.'),
                'fecha' => Carbon::parse($c->ccafem)->format('d/m/Y'),
                'vencido' => ! $c->ccabaj && in_array($c->est_sunat ?: 'PENDIENTE', SunatService::ESTADOS_REENVIABLES, true) && CambioFecha::vencido($c),
            ])->values();
        });
    }

    /** PDF A4 del comprobante (el mismo que descarga la empresa), sin entrar a su sistema */
    public function pdf(Cliente $cliente, int $id): Response
    {
        $this->autorizar($cliente);
        [$nombre, $contenido] = Tenancy::en($cliente->base_datos, fn () => ComprobantePdf::generar($id));

        return response($contenido, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$nombre.'"']);
    }

    private function aplicar(string $accion, object $cab, string $motivo, string $quien, ?User $admin): void
    {
        if ($cab->ccabaj) {
            throw new \RuntimeException('ya está anulado o descartado');
        }
        $sunat = fn () => new SunatService(Empresa::findOrFail($cab->IdEmpresa), EmpresaNegocio::findOrFail($cab->id_empresa_negocio));
        $aceptado = in_array($cab->est_sunat, ['ACEPTADO', 'OBSERVADO'], true);

        switch ($accion) {
            case 'consultar':   // ¿SUNAT lo tiene? Primero su constancia (CDR, facturas con clave SOL); si no, la consulta de validez
                // Ya va en un resumen diario: se consulta el ticket del resumen (actualiza todas sus boletas)
                if ($cab->res_id && in_array($cab->est_sunat, ['EN RESUMEN', 'EN PROCESO'], true)) {
                    $t = $sunat()->consultarTicket((int) $cab->res_id);
                    if (! in_array($t['estado'], ['ACEPTADO', 'OBSERVADO'], true)) {
                        throw new \RuntimeException('Resumen '.$t['estado'].': '.$t['mensaje']);
                    }
                    break;
                }
                $r = $sunat()->consultarCdr($cab);
                if ($r) {
                    DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                        'est_sunat' => $r['estado'], 'ccasunrescod' => $r['codigo'], 'ccadessun' => mb_substr($r['mensaje'], 0, 500),
                        'enviado' => $r['ok'] ? 1 : 0,
                    ]);
                    break;
                }
                // Consulta de validez (sirve también para boletas; gasta una consulta del plan de apiperu.dev)
                $v = ConsultaPeru::estadoCpe((string) $cab->IdEmpresa, $cab->tdocod, $cab->serdoc, (string) (int) $cab->numdoc, (string) $cab->ccafem, (float) $cab->ccaitv);
                if (! $v) {
                    throw new \RuntimeException('no se pudo consultar a SUNAT (sin constancia ni consulta de validez). Intenta en unos minutos.');
                }
                $hora = now()->format('d/m/Y H:i');
                if (str_starts_with($v['estado'], 'ACEPTADO')) {
                    DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                        'est_sunat' => 'ACEPTADO', 'enviado' => 1, 'ccadessun' => "Consultado en SUNAT el {$hora}: ACEPTADO.",
                    ]);
                } elseif (str_starts_with($v['estado'], 'ANULADO')) {
                    DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                        'est_sunat' => 'ANULADO', 'ccadessun' => "Consultado en SUNAT el {$hora}: ANULADO (comunicado de baja).",
                    ]);
                } else {
                    DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                        'ccadessun' => mb_substr("Consultado en SUNAT el {$hora}: {$v['estado']}. Todavía no lo tiene: envíalo.", 0, 500),
                    ]);
                    throw new \RuntimeException("SUNAT dice {$v['estado']}: todavía no lo tiene, envíalo.");
                }
                break;
            case 'beta':        // Se envió en BETA (pruebas) y SUNAT no lo tiene: vuelve a pendiente para enviarlo en producción
                EnviadoEnBeta::devolverAPendiente($cab, $quien);
                break;
            case 'fecha':       // Fuera de plazo: al último día que SUNAT todavía acepta (luego se envía)
                if (! $admin) {
                    throw new \RuntimeException('la empresa no tiene un administrador');
                }
                CambioFecha::aFechaValida((int) $cab->IdCpe_cabecera, (int) $cab->id_empresa_negocio, $admin);
                break;
            case 'enviar':
                $r = $sunat()->enviarComprobante((int) $cab->IdCpe_cabecera);
                if (! $r['ok']) {
                    throw new \RuntimeException($r['estado'].': '.$r['mensaje']);
                }
                break;
            case 'aceptado':    // Ya figura aceptado en SUNAT (consultado en su web) pero aquí quedó pendiente
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                    'est_sunat' => 'ACEPTADO', 'enviado' => 1, 'ccadessun' => mb_substr("Marcado como aceptado desde el panel por {$quien} el ".now()->format('d/m/Y H:i'), 0, 500),
                ]);
                break;
            case 'descartar':   // Rechazado (para SUNAT no existe): sale de pendientes, no mueve stock
                if ($aceptado) {
                    throw new \RuntimeException('está aceptado por SUNAT: se anula con nota de crédito o baja');
                }
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                    'ccabaj' => 'DESCARTADO '.now()->format('d/m/Y H:i'), 'motivo_baja' => mb_substr($motivo, 0, 70), 'IdUsuario_baja' => $admin?->IdUsuario,
                ]);
                break;
            case 'anular':      // Nunca llegó a SUNAT: se anula en el sistema y el stock vuelve al almacén
                if ($aceptado) {
                    throw new \RuntimeException('está aceptado por SUNAT: se anula con nota de crédito o baja');
                }
                if (! $admin) {
                    throw new \RuntimeException('la empresa no tiene un administrador');
                }
                AnulacionVenta::anular((int) $cab->IdCpe_cabecera, $motivo, $admin->IdUsuario, 'ANULADO');
                break;
        }

        // Lo que el soporte cambió en los comprobantes del cliente queda en la bitácora de esa empresa
        $hecho = ['beta' => 'devolvió a pendiente (se había enviado en BETA)', 'fecha' => 'cambió la fecha (fuera de plazo) de', 'aceptado' => 'marcó como aceptado por SUNAT', 'descartar' => 'descartó', 'anular' => 'anuló'];
        if (isset($hecho[$accion])) {
            $tipos = ['01' => 'Factura', '03' => 'Boleta', '07' => 'Nota de crédito', '08' => 'Nota de débito', '13' => 'Nota de venta'];
            Bitacora::registrar('venta.soporte', 'Soporte '.$hecho[$accion].' '.($tipos[$cab->tdocod] ?? 'Comprobante').' '.$cab->serdoc.'-'.$cab->numdoc, null, [
                'usuario' => null, 'nombre' => mb_substr('Soporte: '.$quien, 0, 120), 'sucursal' => (int) $cab->id_empresa_negocio, 'empresa' => $cab->IdEmpresa,
                'referencia' => ['venta', $cab->IdCpe_cabecera], 'alerta' => in_array($accion, ['descartar', 'anular', 'beta'], true), 'datos' => ['motivo' => $motivo],
            ]);
        }
    }
}

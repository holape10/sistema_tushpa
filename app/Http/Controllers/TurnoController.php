<?php

namespace App\Http\Controllers;

use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Turno;
use App\Support\Acciones;
use App\Support\AvisosCelular;
use App\Support\Bitacora;
use App\Support\Impresion\Impresion;
use App\Support\Propinas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TurnoController extends Controller
{
    private function autorizar(): void
    {
        // Clínicas: el doctor también, si la sucursal le permite cobrar sus atenciones
        abort_unless(Auth::user()->puedeCobrar(), 403, 'Solo Administrador o Caja manejan turnos.');
    }

    // Turno de la sucursal del usuario; un cajero solo puede ver los suyos, el admin todos
    private function turnoVisible($id): Turno
    {
        $user = Auth::user();
        $turno = Turno::where('id_turno', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->firstOrFail();
        abort_unless($user->esAdmin() || $turno->IdUsuario == $user->IdUsuario, 403);

        return $turno;
    }

    /** Totales del turno calculados en vivo desde ventas y movimientos de caja */
    public static function resumen(Turno $turno): array
    {
        $ventasPorMedio = DB::table('venta_medio_pago as v')
            ->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'v.IdCpe_cabecera')
            ->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
            ->where('v.id_turno', $turno->id_turno)
            ->whereNull('c.ccabaj')
            ->groupBy('v.id_med_pag', 'm.nom_med_pag')
            ->select('v.id_med_pag', 'm.nom_med_pag', DB::raw('SUM(v.monto) as monto'), DB::raw('COUNT(DISTINCT v.IdCpe_cabecera) as operaciones'))
            ->orderByDesc('monto')
            ->get();

        // Cada cobro con su medio de pago (un comprobante con pago mixto aparece una vez por medio)
        $ventas = DB::table('venta_medio_pago as v')
            ->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'v.IdCpe_cabecera')
            ->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
            ->leftJoin('mesas as me', 'me.mes_id', '=', 'c.mes_id')
            ->where('v.id_turno', $turno->id_turno)
            ->whereNull('c.ccabaj')
            ->orderByDesc('c.IdCpe_cabecera')
            ->select('v.id_med_pag', 'm.nom_med_pag', 'v.monto', 'c.IdCpe_cabecera', 'c.serdoc', 'c.numdoc',
                'c.ccanom', 'c.ccaitv', 'c.fecha_hora', 'c.ped_tip', 'me.mes_nom')
            ->get();

        $comprobantes = DB::table('cpe_cabecera as c')
            ->leftJoin('tipo_documento as t', 't.tdocod', '=', 'c.tdocod')
            ->where('c.id_turno', $turno->id_turno)
            ->whereNull('c.ccabaj')
            ->groupBy('c.tdocod', 't.tdodes')
            ->select('c.tdocod', 't.tdodes', DB::raw('COUNT(*) as cantidad'), DB::raw('SUM(c.ccaitv) as total'),
                DB::raw('SUM(c.totalcredito) as credito'))
            ->get();

        $movimientos = DB::table('movimientoscaja as mc')
            ->leftJoin('tiposcaja as tc', 'tc.tip_caj_id', '=', 'mc.tip_caj_id')
            ->leftJoin('users as u', 'u.IdUsuario', '=', 'mc.IdUsuario')
            ->where('mc.id_turno', $turno->id_turno)
            ->orderBy('mc.mov_caj_id')
            ->select('mc.*', 'tc.tip_caj_nom', 'tc.tipo', 'u.apeusu')
            ->get();

        $activos = $movimientos->where('estado', 'ACTIVO');
        $ingresos = round((float) $activos->where('tipo', 'ENTRADA')->sum('importe'), 2);
        $egresos = round((float) $activos->where('tipo', 'SALIDA')->sum('importe'), 2);

        // Efectivo cobrado en dólares: esos billetes no son soles; la caja los cuenta aparte
        $dolares = DB::table('venta_medio_pago as v')
            ->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'v.IdCpe_cabecera')
            ->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
            ->where('v.id_turno', $turno->id_turno)->whereNull('c.ccabaj')->where('v.moneda', 'USD')
            ->whereRaw("UPPER(TRIM(m.nom_med_pag)) = 'EFECTIVO'")
            ->first([DB::raw('COALESCE(SUM(v.monto_usd), 0) as usd'), DB::raw('COALESCE(SUM(v.monto), 0) as soles')]);
        $dolaresUsd = round((float) $dolares->usd, 2);
        $dolaresSoles = round((float) $dolares->soles, 2);
        // Propinas de los clientes: no son venta, se entregan a los mozos
        $propinas = Propinas::delTurno($turno->id_turno);

        $ventasEfectivo = round((float) $ventasPorMedio->filter(fn ($v) => strtoupper((string) $v->nom_med_pag) === 'EFECTIVO')->sum('monto'), 2);
        $ventasTotal = round((float) $comprobantes->sum('total'), 2);
        $ventasCredito = round((float) $comprobantes->sum('credito'), 2);
        $efectivoEsperado = round((float) $turno->monto + $ventasEfectivo - $dolaresSoles + $ingresos - $egresos, 2);

        return compact('ventasPorMedio', 'ventas', 'comprobantes', 'movimientos', 'ingresos', 'egresos',
            'ventasEfectivo', 'ventasTotal', 'ventasCredito', 'efectivoEsperado', 'dolaresUsd', 'dolaresSoles', 'propinas');
    }

    public function index()
    {
        $this->autorizar();
        $user = Auth::user();
        $turno = Turno::abiertoDe($user);

        if (! $turno) {
            return view('empresas.turnos.abrir', ['denominaciones' => Turno::DENOMINACIONES]);
        }

        $resumen = self::resumen($turno);
        $tiposCaja = DB::table('tiposcaja')->whereNotIn('tip_caj_id', ['001', '002'])->orderBy('tipo')->orderBy('tip_caj_id')->get();
        // Pedidos sin cobrar: de la clínica (se cobran desde la Agenda › Por cobrar) y de mesas o llevar (desde Comandas)
        $abiertos = Pedido::where('id_empresa_negocio', $user->id_empresa_negocio)->where('ped_est', 'Aperturado')
            ->selectRaw("SUM(ped_tip = 'Clinica') AS clinica, COUNT(*) AS total")->first();
        $pedidosAbiertos = (int) ($abiertos->total ?? 0);
        $pedidosClinica = (int) ($abiertos->clinica ?? 0);
        $irPendientes = match (true) {
            $pedidosAbiertos === 0 => null,
            $pedidosClinica === $pedidosAbiertos => route('clinica.agenda').'#por-cobrar',
            default => route('comandas.seleccion'),
        };

        return view('empresas.turnos.panel', [
            'turno' => $turno, 'r' => $resumen, 'tiposCaja' => $tiposCaja,
            'pedidosAbiertos' => $pedidosAbiertos, 'pedidosClinica' => $pedidosClinica, 'irPendientes' => $irPendientes, 'denominaciones' => Turno::DENOMINACIONES,
            'ciego' => $turno->esCiegoPara($user),
        ]);
    }

    public function abrir(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();

        $request->validate(['monto' => 'required|numeric|min:0|max:9999999'], [], ['monto' => 'Fondo inicial']);

        DB::transaction(function () use ($request, $user) {
            // Bloqueo por usuario para que un doble clic no abra dos turnos
            DB::table('users')->where('IdUsuario', $user->IdUsuario)->lockForUpdate()->first();
            if (Turno::abiertoDe($user)) {
                return;
            }

            $numero = Turno::where('id_empresa_negocio', $user->id_empresa_negocio)
                ->whereDate('apertura', now()->toDateString())->count() + 1;

            $datos = [
                'turno' => $numero, 'IdUsuario' => $user->IdUsuario, 'apertura' => now(),
                'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $user->id_empresa_negocio,
                'estado' => 'ABIERTO', 'monto' => round((float) $request->monto, 2),
            ];
            foreach (array_keys(Turno::DENOMINACIONES) as $campo) {
                $datos[$campo] = max(0, (int) $request->input($campo, 0));
            }
            Turno::create($datos);
        });

        return redirect()->route('turnos.index')->with('success', 'Turno aperturado. Ya puedes cobrar.');
    }

    public function movimiento(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();
        $turno = Turno::abiertoDe($user);
        if (! $turno) {
            return redirect()->route('turnos.index')->withErrors(['turno' => 'No tienes un turno abierto.']);
        }

        $request->validate([
            'tip_caj_id' => 'required|exists:tiposcaja,tip_caj_id',
            'importe' => 'required|numeric|min:0.01|max:9999999',
            'mov_com' => 'required|string|max:255',
        ], [], ['tip_caj_id' => 'Tipo', 'importe' => 'Importe', 'mov_com' => 'Descripción']);

        abort_if(in_array($request->tip_caj_id, ['001', '002']), 422, 'Ese tipo se registra automáticamente.');

        DB::table('movimientoscaja')->insert([
            'tip_caj_id' => $request->tip_caj_id, 'mov_com' => trim($request->mov_com),
            'mov_num_doc' => $request->mov_num_doc, 'importe' => round((float) $request->importe, 2),
            'estado' => 'ACTIVO', 'mov_fecha' => now()->toDateString(), 'registro' => now()->toDateTimeString(),
            'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $user->id_empresa_negocio,
            'id_turno' => $turno->id_turno, 'IdUsuario' => $user->IdUsuario,
        ]);

        return redirect()->route('turnos.index')->with('success', 'Movimiento registrado.');
    }

    public function anularMovimiento($id)
    {
        $this->autorizar();
        if (! Auth::user()->puede('caja_anular')) {
            return redirect()->route('turnos.index')->with('error', Acciones::mensaje('caja_anular'));
        }
        $turno = Turno::abiertoDe(Auth::user());
        abort_unless($turno, 403, 'No tienes un turno abierto.');

        $mov = DB::table('movimientoscaja')->where('mov_caj_id', $id)->where('id_turno', $turno->id_turno)->where('estado', 'ACTIVO')->first();
        $ok = DB::table('movimientoscaja')
            ->where('mov_caj_id', $id)->where('id_turno', $turno->id_turno)->where('estado', 'ACTIVO')
            ->update(['estado' => 'ANULADO']);
        if ($ok && $mov) {
            Bitacora::registrar('caja.movimiento_anular', 'Anuló un movimiento de caja de S/ '.number_format((float) $mov->importe, 2)
                .(trim((string) $mov->mov_com) !== '' ? ': '.trim((string) $mov->mov_com) : ''), null,
                ['referencia' => ['caja_movimiento', (int) $id], 'alerta' => true, 'datos' => ['turno' => $turno->id_turno]]);
        }

        return redirect()->route('turnos.index')->with('success', $ok ? 'Movimiento anulado.' : 'No se encontró el movimiento.');
    }

    /** Al celular del dueño (si lo activó): faltaron S/ 5 o más en el efectivo contado al cerrar */
    private function avisarFaltante(Turno $turno): void
    {
        if ($turno->montocierre === null) {
            return;
        }
        $esperado = self::resumen($turno)['efectivoEsperado'];
        $diferencia = round((float) $turno->montocierre - $esperado, 2);
        if ($diferencia <= -5) {
            AvisosCelular::alDueno((int) $turno->id_empresa_negocio, '💸 Faltó S/ '.number_format(abs($diferencia), 2).' en caja',
                (Auth::user()->apeusu ?: Auth::user()->name).' cerró el turno N° '.($turno->turno ?? $turno->id_turno).': debía haber S/ '.number_format($esperado, 2)
                .' en efectivo y contó S/ '.number_format((float) $turno->montocierre, 2).'.', route('turnos.show', $turno->id_turno));
        }
    }

    public function cerrar(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();

        // Cierre ciego: el cajero tiene que contar el efectivo (con el monto o billete por billete)
        $abierto = Turno::abiertoDe($user);
        $contoBilletes = collect(array_keys(Turno::DENOMINACIONES))->contains(fn ($campo) => (int) $request->input('cierre_'.$campo, 0) > 0);
        $request->validate(['montocierre' => [$abierto?->esCiegoPara($user) && ! $contoBilletes ? 'required' : 'nullable', 'numeric', 'min:0', 'max:9999999']],
            ['montocierre.required' => 'Cuenta el efectivo de la caja y escribe cuánto hay para cerrar el turno.'], ['montocierre' => 'Efectivo contado']);

        $idTurno = DB::transaction(function () use ($request, $user) {
            $turno = Turno::where('IdUsuario', $user->IdUsuario)
                ->where('id_empresa_negocio', $user->id_empresa_negocio)
                ->where('estado', 'ABIERTO')->lockForUpdate()->first();
            if (! $turno) {
                return null;
            }

            $r = self::resumen($turno);

            // Arqueo: si contó billetes y monedas se usa esa suma; si no, el monto escrito; vacío = no se contó (sin faltante ni sobrante)
            $datos = [];
            $sumaArqueo = 0;
            foreach (Turno::DENOMINACIONES as $campo => $valor) {
                $cant = max(0, (int) $request->input('cierre_'.$campo, 0));
                $datos[$campo] = $cant;
                $sumaArqueo += $cant * $valor;
            }
            $montocierre = $sumaArqueo > 0 ? round($sumaArqueo, 2) : ($request->filled('montocierre') ? round((float) $request->input('montocierre'), 2) : null);

            $mesas = Mesa::where('id_empresa_negocio', $user->id_empresa_negocio)->get();

            $turno->update($datos + [
                'estado' => 'CERRADO',
                'cierre' => now(),
                'montocierre' => $montocierre,
                'total_ingresos' => $r['ingresos'],
                'total_gastos' => $r['egresos'],
                'totalocupados' => $mesas->where('mes_est', '!=', 'Libre')->count(),
                'totallibres' => $mesas->where('mes_est', 'Libre')->count(),
            ]);

            DB::table('turno_medio_pago')->where('id_turno', $turno->id_turno)->delete();
            foreach ($r['ventasPorMedio'] as $v) {
                DB::table('turno_medio_pago')->insert([
                    'id_turno' => $turno->id_turno, 'id_med_pag' => $v->id_med_pag,
                    'monto' => $v->monto, 'id_empresa_negocio' => $user->id_empresa_negocio,
                ]);
            }

            return $turno->id_turno;
        });

        if (! $idTurno) {
            return redirect()->route('turnos.index')->withErrors(['turno' => 'No tienes un turno abierto.']);
        }
        $this->avisarFaltante(Turno::find($idTurno));

        return redirect()->route('turnos.show', $idTurno)->with('success', 'Turno cerrado correctamente.');
    }

    public function listado(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();
        $desde = $request->get('desde', now()->subDays(30)->toDateString());
        $hasta = $request->get('hasta', now()->toDateString());

        $turnos = Turno::with('usuario')
            ->where('id_empresa_negocio', $user->id_empresa_negocio)
            ->when(! $user->esAdmin(), fn ($q) => $q->where('IdUsuario', $user->IdUsuario))
            ->whereDate('apertura', '>=', $desde)
            ->whereDate('apertura', '<=', $hasta)
            ->orderByDesc('id_turno')
            ->paginate(20)->withQueryString();

        return view('empresas.turnos.listado', compact('turnos', 'desde', 'hasta'));
    }

    /** Reporte de productos vendidos en el turno (ticket de 80 mm, como el sistema anterior) */
    public function productos($id)
    {
        $this->autorizar();
        $turno = $this->turnoVisible($id);
        $productos = self::vendidos($turno);

        return view('empresas.turnos.productos', $this->cabeceraReporte($turno) + [
            'modo' => 'productos', 'productos' => $productos, 'total' => round($productos->sum('total'), 2),
            'cortesias' => self::cortesias($turno),
        ]);
    }

    /** Reporte por categoría y productos del turno */
    public function categorias($id)
    {
        $this->autorizar();
        $turno = $this->turnoVisible($id);
        $productos = self::vendidos($turno);

        return view('empresas.turnos.productos', $this->cabeceraReporte($turno) + [
            'modo' => 'categorias',
            'categorias' => $productos->groupBy('categoria')->sortKeys()
                ->map(fn ($g) => ['productos' => $g->values(), 'cantidad' => round($g->sum('cantidad'), 2), 'total' => round($g->sum('total'), 2)]),
            'total' => round($productos->sum('total'), 2),
            'cortesias' => self::cortesias($turno),
        ]);
    }

    private function cabeceraReporte(Turno $turno): array
    {
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $turno->id_empresa_negocio)->first();

        return ['turno' => $turno, 'negocio' => $negocio, 'empresa' => DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->first()];
    }

    /** Detalle de los comprobantes vigentes del turno (las notas de débito no son productos vendidos) */
    private static function detalleTurno(Turno $turno)
    {
        return DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->leftJoin('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->where('c.id_turno', $turno->id_turno)->whereNull('c.ccabaj')->where('c.tdocod', '!=', '08');
    }

    /**
     * Productos vendidos (cobrados) en el turno, con su categoría: una línea por cada precio al que se vendieron
     * (si un producto se vendió a S/ 10 y a S/ 8 salen dos líneas, nunca un promedio con decimales).
     * Las cortesías van aparte (ver cortesias()). Las notas de crédito restan.
     *
     * @return Collection<int, object{nombre: string, categoria: string, cantidad: float, precio: float, total: float}>
     */
    public static function vendidos(Turno $turno): Collection
    {
        return self::detalleTurno($turno)->where('d.cortesia', 0)
            ->groupBy('d.cdedes', 'cat.cat_nom', 'd.cdepuni')
            ->orderBy('d.cdedes')->orderByDesc('d.cdepuni')
            ->get(['d.cdedes', 'cat.cat_nom', 'd.cdepuni',
                DB::raw("SUM(CASE WHEN c.tdocod = '07' THEN -d.cdecan ELSE d.cdecan END) as cantidad"),
                DB::raw("SUM(CASE WHEN c.tdocod = '07' THEN -d.cdevve ELSE d.cdevve END) as total")])
            ->filter(fn ($r) => abs((float) $r->cantidad) > 0.0001 || abs((float) $r->total) > 0.001)
            ->map(fn ($r) => (object) [
                'nombre' => $r->cdedes, 'categoria' => $r->cat_nom ?: 'OTROS',
                'cantidad' => round((float) $r->cantidad, 2), 'total' => round((float) $r->total, 2), 'precio' => (float) $r->cdepuni,
            ])->values();
    }

    /**
     * Cortesías del turno (lo que se regaló, no se cobró): cantidad y cuánto valía a su precio de lista.
     *
     * @return Collection<int, object{nombre: string, cantidad: float, valor: float}>
     */
    public static function cortesias(Turno $turno): Collection
    {
        return self::detalleTurno($turno)->where('d.cortesia', 1)->where('c.tdocod', '!=', '07')
            ->groupBy('d.cdedes')->orderBy('d.cdedes')
            ->get(['d.cdedes', DB::raw('SUM(d.cdecan) as cantidad'), DB::raw('SUM(d.cdecan * COALESCE(d.precio_lista, 0)) as valor')])
            ->map(fn ($r) => (object) ['nombre' => $r->cdedes, 'cantidad' => round((float) $r->cantidad, 2), 'valor' => round((float) $r->valor, 2)]);
    }

    public function show($id)
    {
        $this->autorizar();
        $turno = $this->turnoVisible($id);
        // Cierre ciego: lo esperado se ve recién al cerrar
        if ($turno->esCiegoPara(Auth::user())) {
            return redirect()->route('turnos.index')->with('error', 'El reporte del turno se ve al cerrarlo.');
        }
        $r = self::resumen($turno);

        return view('empresas.turnos.show', [
            'turno' => $turno, 'r' => $r, 'denominaciones' => Turno::DENOMINACIONES,
        ]);
    }

    /** Botón Imprimir del reporte: con ticketera y agente conectado sale directo; si no, la pantalla usa el navegador */
    public function imprimir($id): JsonResponse
    {
        $this->autorizar();
        $turno = $this->turnoVisible($id);
        abort_if($turno->esCiegoPara(Auth::user()), 403, 'El reporte del turno se ve al cerrarlo.');
        $impresora = Impresion::turno($turno, self::resumen($turno), Turno::DENOMINACIONES);

        return response()->json(['directa' => $impresora !== null, 'mensaje' => $impresora ? 'Enviado a '.$impresora.'.' : null]);
    }
}

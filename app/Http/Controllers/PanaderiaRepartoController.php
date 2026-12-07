<?php

namespace App\Http\Controllers;

use App\Support\Bitacora;
use App\Support\Buscar;
use App\Support\Panaderia;
use App\Support\PanaderiaReparto;
use App\Support\Rubros;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Reparto a bodegas: carga, liquidación al volver, cobros y saldo de cada bodega */
class PanaderiaRepartoController extends Controller
{
    private function sucursal(): int
    {
        abort_unless(Rubros::permite('panaderia'), 404);
        abort_unless(Auth::user()->esAdminOCaja(), 403);

        return (int) Auth::user()->id_empresa_negocio;
    }

    private function medios(int $sucursal)
    {
        return DB::table('medios_pagos')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get(['id_med_pag', 'nom_med_pag']);
    }

    private function reparto(int $id): object
    {
        return DB::table('pan_repartos as r')->join('cliente as c', 'c.clicod', '=', 'r.clicod')
            ->where('r.id', $id)->where('r.id_empresa_negocio', $this->sucursal())->first(['r.*', 'c.clinom', 'c.clinum', 'c.clidir', 'c.telefono']) ?? abort(404);
    }

    public function index(Request $request): View
    {
        $sucursal = $this->sucursal();
        try {
            $fecha = Carbon::parse($request->get('fecha', now()->toDateString()))->toDateString();
        } catch (\Throwable) {
            $fecha = now()->toDateString();
        }

        return view('empresas.panaderia.reparto', [
            'fecha' => $fecha,
            'repartos' => DB::table('pan_repartos as r')->join('cliente as c', 'c.clicod', '=', 'r.clicod')
                ->where('r.id_empresa_negocio', $sucursal)->where('r.fecha', $fecha)->orderByDesc('r.id')->get(['r.*', 'c.clinom']),
            'panes' => $this->panes($sucursal),
            'fijosPendientes' => $this->fijosPendientes($sucursal, $fecha),
            'repartidores' => DB::table('pan_repartos')->where('id_empresa_negocio', $sucursal)->whereNotNull('repartidor')->distinct()->orderBy('repartidor')->limit(30)->pluck('repartidor'),
        ]);
    }

    /** Bodegas para el buscador */
    public function clientes(Request $request): JsonResponse
    {
        $this->sucursal();
        $q = trim((string) $request->get('q'));
        $filas = DB::table('cliente')->where('rucemp', Auth::user()->IdEmpresa)->where('cliest', 'Activo')
            ->tap(fn ($w) => Buscar::palabras($w, $q, ['clinom'], ['clinum']))->orderBy('clinom')->limit(15)->get(['clicod', 'clinom', 'clinum']);

        return response()->json($filas);
    }

    /** Bodega nueva desde el reparto: basta el nombre */
    public function crearCliente(Request $request): JsonResponse
    {
        $this->sucursal();
        $d = $request->validate(['nombre' => 'required|string|max:200', 'documento' => 'nullable|digits_between:8,11', 'telefono' => 'nullable|string|max:20']);
        $doc = (string) ($d['documento'] ?? '');
        $id = DB::table('cliente')->insertGetId([
            'tdicod' => strlen($doc) === 11 ? '6' : (strlen($doc) === 8 ? '1' : '0'), 'clinum' => $doc, 'clinom' => mb_strtoupper(trim($d['nombre'])),
            'rucemp' => Auth::user()->IdEmpresa, 'telefono' => $d['telefono'] ?? null, 'cliest' => 'Activo',
        ]);

        return response()->json(['clicod' => $id, 'clinom' => mb_strtoupper(trim($d['nombre'])), 'clinum' => $doc]);
    }

    /** Precios de la bodega: el último que se le dio a cada pan */
    public function precios(int $clicod): JsonResponse
    {
        $sucursal = $this->sucursal();
        $ids = DB::table('pan_precios_cliente')->where('clicod', $clicod)->where('id_empresa_negocio', $sucursal)->pluck('IdProducto');

        return response()->json(PanaderiaReparto::precios($clicod, $ids));
    }

    public function salida(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $d = $request->validate([
            'fecha' => 'required|date',
            'turno' => ['required', Rule::in(array_keys(Panaderia::TURNOS))],
            'clicod' => ['required', 'integer', Rule::exists('cliente', 'clicod')->where('rucemp', Auth::user()->IdEmpresa)],
            'repartidor' => 'nullable|string|max:80',
            'observacion' => 'nullable|string|max:150',
            'lineas' => 'required|array|min:1|max:80',
            'lineas.*.IdProducto' => ['required', 'integer', Rule::exists('productos', 'IdProducto')->where('id_empresa_negocio', $sucursal)],
            'lineas.*.llevado' => 'nullable|numeric|min:0|max:999999',
            'lineas.*.precio' => 'nullable|numeric|min:0|max:99999',
        ], ['clicod.required' => 'Elige la bodega.'], ['clicod' => 'bodega']);
        $d['repartidor'] = isset($d['repartidor']) ? mb_strtoupper(trim($d['repartidor'])) : null;
        $d['lineas'] = array_map(fn ($l) => ['IdProducto' => (int) $l['IdProducto'], 'llevado' => (float) ($l['llevado'] ?? 0), 'precio' => (float) ($l['precio'] ?? 0)], $d['lineas']);
        try {
            $id = PanaderiaReparto::salida(Auth::user(), $d);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('panaderia.reparto', ['fecha' => $d['fecha']])->with('success', 'Reparto N° '.$id.' cargado.')->with('imprimir', route('panaderia.reparto.nota', $id));
    }

    public function ver(int $id): View
    {
        $r = $this->reparto($id);

        return view('empresas.panaderia.reparto_ver', [
            'r' => $r,
            'detalle' => DB::table('pan_reparto_detalle as d')->join('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
                ->where('d.reparto_id', $id)->orderBy('d.id')->get(['d.*', 'p.pronom']),
            'cobros' => DB::table('pan_cobros as c')->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'c.id_med_pag')
                ->where('c.reparto_id', $id)->get(['c.*', 'm.nom_med_pag']),
            'saldo' => PanaderiaReparto::saldos((int) $r->id_empresa_negocio)->firstWhere('clicod', $r->clicod)?->saldo ?? 0,
            'medios' => $this->medios((int) $r->id_empresa_negocio),
            'cpe' => $r->cpe_id ? DB::table('cpe_cabecera')->where('IdCpe_cabecera', $r->cpe_id)->first(['IdCpe_cabecera', 'tdocod', 'serdoc', 'numdoc']) : null,
        ]);
    }

    /** Boleta o factura del reparto liquidado: pasa a ser una venta normal */
    public function comprobante(Request $request, int $id): RedirectResponse
    {
        $this->reparto($id);
        $d = $request->validate([
            'tdocod' => ['required', Rule::in(['01', '03'])],
            'clinum' => ['nullable', 'regex:/^(\d{8}|\d{11})$/', 'required_if:tdocod,01', 'required_if:forma,CREDITO'],
            'clinom' => 'required|string|max:200',
            'clidir' => 'nullable|string|max:200',
            'forma' => ['required', Rule::in(['CONTADO', 'CREDITO'])],
            'id_med_pag' => 'required_if:forma,CONTADO|nullable|integer',
            'fecVen' => 'nullable|date',
        ], ['clinum.regex' => 'El DNI tiene 8 dígitos y el RUC 11.', 'clinum.required_if' => 'Para factura o crédito pon el RUC o DNI.'], ['clinum' => 'RUC o DNI']);
        if ($d['tdocod'] === '01' && strlen((string) $d['clinum']) !== 11) {
            return back()->withInput()->with('error', 'La factura necesita RUC (11 dígitos).');
        }
        try {
            PanaderiaReparto::comprobante(Auth::user(), $id, $d + ['clinum' => (string) ($d['clinum'] ?? '')]);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', $d['forma'] === 'CREDITO' ? 'Comprobante emitido al crédito: se cobra en Cuentas por cobrar.' : 'Comprobante emitido.');
    }

    // ---------------------------------------------------------------- pedidos fijos

    /** Pedidos fijos de ese día que aún no se cargaron */
    private function fijosPendientes(int $sucursal, string $fecha): int
    {
        $dia = Carbon::parse($fecha)->dayOfWeekIso;

        return DB::table('pan_fijos')->where('id_empresa_negocio', $sucursal)->where('activo', true)->get(['id', 'dias'])
            ->filter(fn ($f) => ($f->dias[$dia - 1] ?? '0') === '1'
                && ! DB::table('pan_repartos')->where('fijo_id', $f->id)->where('fecha', $fecha)->where('estado', '!=', 'ANULADO')->exists())->count();
    }

    public function fijos(Request $request): View
    {
        $sucursal = $this->sucursal();
        $editar = $request->integer('editar') ? DB::table('pan_fijos as f')->join('cliente as c', 'c.clicod', '=', 'f.clicod')
            ->where('f.id', $request->integer('editar'))->where('f.id_empresa_negocio', $sucursal)->first(['f.*', 'c.clinom']) : null;
        $detalle = DB::table('pan_fijos_detalle as d')->join('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->join('pan_fijos as f', 'f.id', '=', 'd.fijo_id')->where('f.id_empresa_negocio', $sucursal)
            ->get(['d.fijo_id', 'd.IdProducto', 'd.cantidad', 'p.pronom'])->groupBy('fijo_id');

        return view('empresas.panaderia.fijos', [
            'fijos' => DB::table('pan_fijos as f')->join('cliente as c', 'c.clicod', '=', 'f.clicod')->where('f.id_empresa_negocio', $sucursal)
                ->orderByDesc('f.activo')->orderBy('c.clinom')->get(['f.*', 'c.clinom']),
            'detalle' => $detalle,
            'editar' => $editar,
            'cantidades' => $editar ? ($detalle[$editar->id] ?? collect())->mapWithKeys(fn ($d) => [(int) $d->IdProducto => (float) $d->cantidad]) : collect(),
            'panes' => $this->panes($sucursal),
        ]);
    }

    public function guardarFijo(Request $request, ?int $id = null): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $d = $request->validate([
            'clicod' => ['required', 'integer', Rule::exists('cliente', 'clicod')->where('rucemp', Auth::user()->IdEmpresa)],
            'turno' => ['required', Rule::in(array_keys(Panaderia::TURNOS))],
            'dias' => 'required|array|min:1',
            'dias.*' => 'integer|between:1,7',
            'repartidor' => 'nullable|string|max:80',
            'lineas' => 'required|array|min:1',
            'lineas.*.IdProducto' => ['required', 'integer', Rule::exists('productos', 'IdProducto')->where('id_empresa_negocio', $sucursal)],
            'lineas.*.cantidad' => 'nullable|numeric|min:0|max:999999',
        ], ['clicod.required' => 'Elige la bodega.', 'dias.required' => 'Marca al menos un día.']);
        $d['repartidor'] = isset($d['repartidor']) ? mb_strtoupper(trim($d['repartidor'])) : null;
        $d['dias'] = array_map('intval', $d['dias']);
        $d['lineas'] = array_values(array_filter($d['lineas'], fn ($l) => (float) ($l['cantidad'] ?? 0) > 0));
        if (! $d['lineas']) {
            return back()->withInput()->with('error', 'Escribe cuánto lleva.');
        }
        PanaderiaReparto::guardarFijo(Auth::user(), $d, $id);

        return redirect()->route('panaderia.reparto.fijos')->with('success', 'Pedido fijo guardado.');
    }

    public function quitarFijo(int $id): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $f = DB::table('pan_fijos')->where('id', $id)->where('id_empresa_negocio', $sucursal)->first() ?? abort(404);
        DB::table('pan_fijos')->where('id', $id)->update(['activo' => ! $f->activo, 'updated_at' => now()]);

        return back()->with('success', $f->activo ? 'Pedido fijo pausado.' : 'Pedido fijo activado.');
    }

    public function cargarFijos(Request $request): RedirectResponse
    {
        $this->sucursal();
        $fecha = Carbon::parse($request->input('fecha', now()->toDateString()))->toDateString();
        try {
            $n = PanaderiaReparto::cargarFijos(Auth::user(), $fecha);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('panaderia.reparto', ['fecha' => $fecha])->with('success', $n ? "Se cargaron {$n} repartos de pedidos fijos." : 'No había pedidos fijos por cargar.');
    }

    /** Panes para elegir: primero los que tienen receta */
    private function panes(int $sucursal)
    {
        $conReceta = DB::table('pan_recetas')->where('id_empresa_negocio', $sucursal)->pluck('IdProducto');

        return DB::table('productos')->where('id_empresa_negocio', $sucursal)->where('proest', 'Activo')->where('promocion', 0)
            ->orderByRaw('CASE WHEN IdProducto IN ('.($conReceta->map(fn ($i) => (int) $i)->implode(',') ?: '0').') THEN 0 ELSE 1 END')
            ->orderBy('pronom')->limit(500)->get(['IdProducto', 'pronom', 'propun'])
            ->map(fn ($p) => ['id' => (int) $p->IdProducto, 'nombre' => $p->pronom, 'precio' => (float) $p->propun, 'pan' => $conReceta->contains($p->IdProducto)])->values();
    }

    public function liquidar(Request $request, int $id): RedirectResponse
    {
        $this->reparto($id);
        $d = $request->validate([
            'lineas' => 'array',
            'lineas.*.devuelto' => 'nullable|numeric|min:0',
            'lineas.*.malogrado' => 'nullable|numeric|min:0',
            'cobrado' => 'nullable|numeric|min:0|max:9999999',
            'id_med_pag' => ['required_with:cobrado', 'nullable', 'integer'],
        ], [], ['id_med_pag' => 'medio de pago']);
        try {
            PanaderiaReparto::liquidar(Auth::user(), $id, $d['lineas'] ?? [], (float) ($d['cobrado'] ?? 0), isset($d['id_med_pag']) ? (int) $d['id_med_pag'] : null);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Reparto liquidado.');
    }

    public function anular(int $id): RedirectResponse
    {
        $this->reparto($id);
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador anula repartos.');
        try {
            PanaderiaReparto::anular(Auth::user(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Bitacora::registrar('panaderia.reparto_anular', 'Anuló el reparto N° '.$id, null, ['alerta' => true]);

        return back()->with('success', 'Reparto anulado: el pan volvió al almacén.');
    }

    /** Nota que lleva el repartidor (se imprime en ticket o A4) */
    public function nota(int $id): View
    {
        $r = $this->reparto($id);

        return view('empresas.panaderia.reparto_nota', [
            'r' => $r,
            'detalle' => DB::table('pan_reparto_detalle as d')->join('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
                ->where('d.reparto_id', $id)->orderBy('d.id')->get(['d.*', 'p.pronom']),
            'empresa' => DB::table('empresa_negocios')->where('id_empresa_negocio', $r->id_empresa_negocio)->first(),
        ]);
    }

    public function bodegas(): View
    {
        $sucursal = $this->sucursal();

        return view('empresas.panaderia.bodegas', ['bodegas' => PanaderiaReparto::saldos($sucursal), 'medios' => $this->medios($sucursal)]);
    }

    /** Estado de cuenta de una bodega: repartos y cobros, con su saldo */
    public function cuenta(int $clicod): View
    {
        $sucursal = $this->sucursal();
        $cliente = DB::table('cliente')->where('clicod', $clicod)->where('rucemp', Auth::user()->IdEmpresa)->first() ?? abort(404);
        $repartos = DB::table('pan_repartos')->where('clicod', $clicod)->where('id_empresa_negocio', $sucursal)->where('estado', '!=', 'ANULADO')
            ->get(['id', 'fecha', 'estado', 'importe', 'created_at', 'cpe_id'])
            ->map(fn ($r) => (object) ['fecha' => $r->fecha, 'orden' => $r->created_at, 'tipo' => 'REPARTO', 'id' => $r->id,
                'cargo' => $r->estado === 'LIQUIDADO' && ! $r->cpe_id ? (float) $r->importe : 0.0, 'abono' => 0.0, 'estado' => $r->estado,
                'texto' => 'Reparto N° '.$r->id.($r->estado === 'RUTA' ? ' (en ruta)' : '').($r->cpe_id ? ' · con comprobante (Cuentas por cobrar)' : '')]);
        $cobros = DB::table('pan_cobros as c')->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'c.id_med_pag')
            ->where('c.clicod', $clicod)->where('c.id_empresa_negocio', $sucursal)->get(['c.*', 'm.nom_med_pag'])
            ->map(fn ($c) => (object) ['fecha' => $c->fecha, 'orden' => $c->created_at, 'tipo' => 'COBRO', 'id' => $c->id, 'cargo' => 0.0,
                'abono' => $c->estado === 'ACTIVO' ? (float) $c->monto : 0.0, 'estado' => $c->estado, 'texto' => 'Cobro '.$c->nom_med_pag.($c->nota ? ' · '.$c->nota : '')]);
        $saldo = 0.0;
        $movimientos = $repartos->merge($cobros)->sortBy([['fecha', 'asc'], ['orden', 'asc']])->values()
            ->map(function ($m) use (&$saldo) {
                $saldo = round($saldo + $m->cargo - $m->abono, 2);
                $m->saldo = $saldo;

                return $m;
            });

        return view('empresas.panaderia.cuenta', ['cliente' => $cliente, 'movimientos' => $movimientos, 'saldo' => $saldo, 'medios' => $this->medios($sucursal)]);
    }

    public function cobrar(Request $request, int $clicod): RedirectResponse
    {
        $this->sucursal();
        DB::table('cliente')->where('clicod', $clicod)->where('rucemp', Auth::user()->IdEmpresa)->exists() || abort(404);
        $d = $request->validate(['monto' => 'required|numeric|min:0.01|max:9999999', 'id_med_pag' => 'required|integer', 'nota' => 'nullable|string|max:150'],
            [], ['id_med_pag' => 'medio de pago']);
        try {
            PanaderiaReparto::cobrar(Auth::user(), $clicod, (float) $d['monto'], (int) $d['id_med_pag'], null, $d['nota'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Cobro registrado.');
    }

    public function anularCobro(int $id): RedirectResponse
    {
        $this->sucursal();
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador anula cobros.');
        try {
            PanaderiaReparto::anularCobro(Auth::user(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Cobro anulado.');
    }
}

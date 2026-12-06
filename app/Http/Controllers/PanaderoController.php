<?php

namespace App\Http\Controllers;

use App\Support\Bitacora;
use App\Support\PanaderiaPagos;
use App\Support\Rubros;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Panaderos: quiénes son, cómo cobran, adelantos, bonos y descuentos, y su pago (Administrador) */
class PanaderoController extends Controller
{
    private function sucursal(): int
    {
        abort_unless(Rubros::permite('panaderia'), 404);
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador ve los pagos.');

        return (int) Auth::user()->id_empresa_negocio;
    }

    private function panadero(int $id): object
    {
        return DB::table('pan_panaderos')->where('id', $id)->where('id_empresa_negocio', $this->sucursal())->first() ?? abort(404);
    }

    private function medios(int $sucursal)
    {
        return DB::table('medios_pagos')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get(['id_med_pag', 'nom_med_pag']);
    }

    public function index(): View
    {
        $sucursal = $this->sucursal();
        $hoy = now()->toDateString();
        $panaderos = DB::table('pan_panaderos')->where('id_empresa_negocio', $sucursal)->orderByDesc('activo')->orderBy('nombre')->get()
            ->map(function ($p) use ($hoy) {
                $p->desde = PanaderiaPagos::desdeSugerido($p);
                $p->pendiente = $p->desde <= $hoy ? PanaderiaPagos::calcular($p, $p->desde, $hoy) : null;

                return $p;
            });

        return view('empresas.panaderia.panaderos', [
            'panaderos' => $panaderos,
            'movimientos' => DB::table('pan_panadero_movimientos as m')->join('pan_panaderos as p', 'p.id', '=', 'm.panadero_id')
                ->where('m.id_empresa_negocio', $sucursal)->where('m.estado', 'ACTIVO')->whereNull('m.pago_id')->orderByDesc('m.id')
                ->get(['m.*', 'p.nombre']),
            'pagos' => DB::table('pan_pagos as g')->join('pan_panaderos as p', 'p.id', '=', 'g.panadero_id')
                ->where('g.id_empresa_negocio', $sucursal)->orderByDesc('g.id')->limit(40)->get(['g.*', 'p.nombre']),
            'medios' => $this->medios($sucursal),
        ]);
    }

    public function guardar(Request $request, ?int $id = null): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $d = $request->validate([
            'nombre' => 'required|string|max:120',
            'documento' => 'nullable|string|max:15',
            'telefono' => 'nullable|string|max:20',
            'cargo' => ['required', Rule::in(array_keys(PanaderiaPagos::CARGOS))],
            'forma_pago' => ['required', Rule::in(array_keys(PanaderiaPagos::FORMAS))],
            'tarifa' => 'required|numeric|min:0|max:99999',
        ], [], ['tarifa' => 'monto']);
        $datos = ['nombre' => mb_strtoupper(trim($d['nombre'])), 'documento' => $d['documento'] ?? null, 'telefono' => $d['telefono'] ?? null,
            'cargo' => $d['cargo'], 'forma_pago' => $d['forma_pago'], 'tarifa' => $d['tarifa'], 'activo' => $id ? $request->boolean('activo') : true, 'updated_at' => now()];
        if ($id) {
            $this->panadero($id);
            DB::table('pan_panaderos')->where('id', $id)->update($datos);
        } else {
            DB::table('pan_panaderos')->insert($datos + ['id_empresa_negocio' => $sucursal, 'created_at' => now()]);
        }

        return back()->with('success', 'Guardado.');
    }

    public function movimiento(Request $request, int $id): RedirectResponse
    {
        $panadero = $this->panadero($id);
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(PanaderiaPagos::MOVIMIENTOS))],
            'monto' => 'required|numeric|min:0.01|max:99999',
            'fecha' => 'required|date',
            'nota' => 'nullable|string|max:150',
            'id_med_pag' => ['required_if:tipo,ADELANTO', 'nullable', 'integer'],
        ], [], ['id_med_pag' => 'medio de pago']);
        try {
            PanaderiaPagos::movimiento(Auth::user(), $panadero, $d);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', PanaderiaPagos::MOVIMIENTOS[$d['tipo']].' registrado.');
    }

    public function anularMovimiento(int $id): RedirectResponse
    {
        $this->sucursal();
        try {
            PanaderiaPagos::anularMovimiento(Auth::user(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Anulado.');
    }

    public function pagar(Request $request, int $id): View
    {
        $panadero = $this->panadero($id);
        [$desde, $hasta] = $this->rango($request, $panadero);

        return view('empresas.panaderia.pagar', [
            'panadero' => $panadero, 'desde' => $desde, 'hasta' => $hasta,
            'calculo' => PanaderiaPagos::calcular($panadero, $desde, $hasta),
            'trabajo' => DB::table('pan_produccion_panaderos as pp')->join('pan_producciones as p', 'p.id', '=', 'pp.produccion_id')
                ->join('productos as x', 'x.IdProducto', '=', 'p.IdProducto')
                ->where('pp.panadero_id', $id)->whereNull('pp.pago_id')->where('p.estado', 'ACTIVA')->whereBetween('p.fecha', [$desde, $hasta])
                ->orderBy('p.fecha')->get(['p.fecha', 'p.turno', 'x.pronom', 'p.tandas', 'p.producido']),
            'medios' => $this->medios((int) $panadero->id_empresa_negocio),
        ]);
    }

    public function registrarPago(Request $request, int $id): RedirectResponse
    {
        $panadero = $this->panadero($id);
        [$desde, $hasta] = $this->rango($request, $panadero);
        $request->validate(['id_med_pag' => 'required|integer'], [], ['id_med_pag' => 'medio de pago']);
        try {
            $r = PanaderiaPagos::pagar(Auth::user(), $panadero, $desde, $hasta, (int) $request->id_med_pag);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('panaderia.pagos.ver', $r['id'])->with($r['aviso'] ? 'error' : 'success', $r['aviso'] ?? 'Pago registrado.');
    }

    public function verPago(int $id): View
    {
        $sucursal = $this->sucursal();
        $pago = DB::table('pan_pagos as g')->join('pan_panaderos as p', 'p.id', '=', 'g.panadero_id')
            ->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'g.id_med_pag')
            ->where('g.id', $id)->where('g.id_empresa_negocio', $sucursal)->first(['g.*', 'p.nombre', 'p.documento', 'p.cargo', 'm.nom_med_pag']) ?? abort(404);

        return view('empresas.panaderia.pago', ['pago' => $pago,
            'movimientos' => DB::table('pan_panadero_movimientos')->where('pago_id', $id)->orderBy('fecha')->get()]);
    }

    public function anularPago(int $id): RedirectResponse
    {
        $this->sucursal();
        try {
            PanaderiaPagos::anularPago(Auth::user(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Bitacora::registrar('panaderia.pago_anular', 'Anuló el pago a panadero N° '.$id, null, ['alerta' => true]);

        return redirect()->route('panaderia.panaderos')->with('success', 'Pago anulado.');
    }

    /** @return array{0: string, 1: string} */
    private function rango(Request $request, object $panadero): array
    {
        try {
            $desde = Carbon::parse($request->input('desde', PanaderiaPagos::desdeSugerido($panadero)))->toDateString();
            $hasta = Carbon::parse($request->input('hasta', now()->toDateString()))->toDateString();
        } catch (\Throwable) {
            abort(422, 'Fecha no válida.');
        }

        return $desde <= $hasta ? [$desde, $hasta] : [$hasta, $desde];
    }
}

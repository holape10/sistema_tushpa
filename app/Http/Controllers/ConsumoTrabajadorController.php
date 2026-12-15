<?php

namespace App\Http\Controllers;

use App\Support\Bitacora;
use App\Support\ConsumoTrabajadores;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Consumo de trabajadores: cuánto lleva cada uno al crédito, su detalle para firmar y el descuento de su pago */
class ConsumoTrabajadorController extends Controller
{
    private function ruc(): string
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador ve el consumo de los trabajadores.');
        abort_unless(ConsumoTrabajadores::disponible(), 404);

        return (string) Auth::user()->IdEmpresa;
    }

    private function hasta(Request $request): string
    {
        return $request->date('hasta')?->toDateString() ?? now()->toDateString();
    }

    public function index(Request $request): View
    {
        $ruc = $this->ruc();
        $hasta = $this->hasta($request);

        return view('empresas.usuarios.consumos', [
            'hasta' => $hasta,
            'trabajadores' => ConsumoTrabajadores::lista($ruc, $hasta),
            'descuentos' => ConsumoTrabajadores::descuentos($ruc),
        ]);
    }

    /** Lo que consumió, para revisarlo o imprimirlo y que lo firme */
    public function detalle(Request $request, int $empId): View
    {
        $ruc = $this->ruc();
        $trabajador = ConsumoTrabajadores::trabajador($ruc, $empId);
        abort_unless($trabajador && $trabajador->emp_num_doc, 404);
        $hasta = $this->hasta($request);

        return view('empresas.usuarios.consumo_detalle', [
            'trabajador' => $trabajador,
            'nombre' => ConsumoTrabajadores::nombre($trabajador),
            'ventas' => ConsumoTrabajadores::detalle($ruc, (string) $trabajador->emp_num_doc, $hasta),
            'empresa' => DB::table('empresa')->where('IdEmpresa', $ruc)->value('NomEmpresa'),
            'hasta' => $hasta,
        ]);
    }

    public function descontar(Request $request, int $empId): RedirectResponse
    {
        $ruc = $this->ruc();
        $d = $request->validate(['monto' => 'required|numeric|min:0.01|max:9999999', 'fecha' => 'required|date', 'hasta' => 'required|date']);
        try {
            ConsumoTrabajadores::descontar(Auth::user(), $ruc, $empId, (float) $d['monto'], $d['fecha'], $d['hasta']);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['monto' => $e->getMessage()]);
        }
        $nombre = ConsumoTrabajadores::nombre(ConsumoTrabajadores::trabajador($ruc, $empId));
        $monto = 'S/ '.number_format((float) $d['monto'], 2);
        Bitacora::registrar('usuario.descuento', "Descontó {$monto} del pago de {$nombre} por su consumo al crédito");

        return back()->with('success', "Listo: descuenta {$monto} del pago de {$nombre}.");
    }

    public function anular(int $id): RedirectResponse
    {
        $ruc = $this->ruc();
        try {
            $d = ConsumoTrabajadores::anular(Auth::user(), $ruc, $id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['monto' => $e->getMessage()]);
        }
        Bitacora::registrar('usuario.descuento_anular', 'Anuló el descuento de S/ '.number_format((float) $d->monto, 2)." al trabajador {$d->documento}");

        return back()->with('success', 'Descuento anulado: su consumo vuelve a estar pendiente.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Support\PanaderiaEncargos;
use App\Support\Rubros;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Encargos de pastelería: se toman con adelanto, se avisa cuando están listos, se cobra el saldo y se entregan */
class PanaderiaEncargoController extends Controller
{
    private function sucursal(): int
    {
        abort_unless(Rubros::permite('panaderia'), 404);
        abort_unless(Auth::user()->esAdminOCaja(), 403);

        return (int) Auth::user()->id_empresa_negocio;
    }

    public function index(Request $request): View
    {
        $sucursal = $this->sucursal();
        $filtro = in_array($request->get('ver'), ['pendientes', 'entregados', 'todos'], true) ? $request->get('ver') : 'pendientes';

        return view('empresas.panaderia.encargos', [
            'filtro' => $filtro,
            'encargos' => PanaderiaEncargos::lista($sucursal, $filtro),
            'productos' => DB::table('productos')->where('id_empresa_negocio', $sucursal)->where('proest', 'Activo')->whereIn('promocion', [0, 9])
                ->orderBy('pronom')->limit(1000)->get(['IdProducto', 'pronom', 'propun']),
            'medios' => DB::table('medios_pagos')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get(['id_med_pag', 'nom_med_pag']),
        ]);
    }

    public function crear(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $d = $request->validate([
            'tdocod' => ['required', Rule::in(['01', '03'])],
            'clinum' => ['required', 'regex:/^(\d{8}|\d{11})$/'],
            'clinom' => 'required|string|max:200',
            'telefono' => 'nullable|string|max:20',
            'IdProducto' => ['required', 'integer', Rule::exists('productos', 'IdProducto')->where('id_empresa_negocio', $sucursal)],
            'cantidad' => 'required|numeric|min:0.01|max:9999',
            'precio' => 'required|numeric|min:0.01|max:99999',
            'detalle' => 'nullable|string|max:300',
            'fecha_entrega' => 'required|date',
            'hora' => 'nullable|date_format:H:i',
            'adelanto' => 'required|numeric|min:0|max:99999',
            'id_med_pag' => 'required|integer',
        ], ['clinum.regex' => 'El DNI tiene 8 dígitos y el RUC 11.'], ['clinum' => 'DNI o RUC', 'clinom' => 'nombre']);
        if ($d['tdocod'] === '01' && strlen($d['clinum']) !== 11) {
            return back()->withInput()->with('error', 'La factura necesita RUC (11 dígitos).');
        }
        try {
            $id = PanaderiaEncargos::crear(Auth::user(), $d);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('panaderia.encargos')->with('success', 'Encargo N° '.DB::table('pan_encargos')->where('id', $id)->value('numero').' registrado.');
    }

    public function cobrar(Request $request, int $id): RedirectResponse
    {
        $this->sucursal();
        $d = $request->validate(['monto' => 'required|numeric|min:0.01|max:99999', 'id_med_pag' => 'required|integer']);
        try {
            PanaderiaEncargos::cobrar(Auth::user(), $id, (float) $d['monto'], (int) $d['id_med_pag']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Cobro registrado.');
    }

    public function estado(Request $request, int $id): RedirectResponse
    {
        $this->sucursal();
        $estado = $request->validate(['estado' => ['required', Rule::in(['PENDIENTE', 'LISTO', 'ENTREGADO'])]])['estado'];
        try {
            PanaderiaEncargos::cambiarEstado(Auth::user(), $id, $estado, Auth::user()->esAdmin() && $request->boolean('aunque_debe'));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $estado === 'ENTREGADO' ? 'Encargo entregado.' : 'Listo.');
    }

    public function whatsapp(int $id): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $e = PanaderiaEncargos::lista($sucursal, 'todos')->firstWhere('id', $id) ?? abort(404);
        abort_unless($e->telefono, 404);
        $negocio = (string) DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('nombre_comercial');
        $numero = strlen($e->telefono) === 9 ? '51'.$e->telefono : $e->telefono;

        return redirect()->away('https://wa.me/'.$numero.'?text='.rawurlencode(PanaderiaEncargos::mensaje($e, $negocio)));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Turno;
use App\Support\AgenciaViajes;
use App\Support\Rubros;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Agencia de viajes: vender pasajes de otras empresas, sus empresas y comisiones, el reporte y cómo factura */
class AgenciaController extends Controller
{
    private function sucursal(bool $soloAdmin = false): int
    {
        abort_unless(Rubros::permite('agencia'), 404);
        $usuario = Auth::user();
        abort_unless($soloAdmin ? $usuario->esAdmin() : $usuario->esAdminOCaja(), 403);

        return (int) $usuario->id_empresa_negocio;
    }

    private function medios(int $sucursal): Collection
    {
        return DB::table('medios_pagos')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get(['id_med_pag', 'nom_med_pag']);
    }

    public function index(Request $request): View
    {
        $sucursal = $this->sucursal();
        $desde = $request->date('desde')?->toDateString() ?? now()->toDateString();
        $hasta = $request->date('hasta')?->toDateString() ?? now()->toDateString();
        $buscar = trim((string) $request->get('q')) ?: null;

        return view('empresas.agencia.index', [
            'config' => AgenciaViajes::config($sucursal),
            'proveedores' => AgenciaViajes::proveedores($sucursal, true),
            'medios' => $this->medios($sucursal),
            'ventas' => AgenciaViajes::ventas($sucursal, $buscar ? now()->subYear()->toDateString() : $desde, $hasta, $buscar),
            'lugares' => AgenciaViajes::lugares($sucursal),
            'turno' => Turno::abiertoDe(Auth::user()),
            'desde' => $desde, 'hasta' => $hasta, 'q' => $buscar,
        ]);
    }

    public function vender(Request $request): RedirectResponse
    {
        $this->sucursal();
        $d = $request->validate([
            'proveedor_id' => 'required|integer',
            'origen' => 'required|string|max:80', 'destino' => 'required|string|max:80',
            'salida' => 'required|date', 'numero' => 'nullable|string|max:30',
            'regreso' => 'nullable|date', 'numero_regreso' => 'nullable|string|max:30',
            'reserva' => 'nullable|string|max:30',
            'pasajeros' => 'required|array|min:1|max:60',
            'pasajeros.*.tdicod' => ['required', Rule::in(array_keys(AgenciaViajes::DOCUMENTOS))],
            'pasajeros.*.doc' => 'nullable|string|max:20',
            'pasajeros.*.nombre' => 'required|string|max:150',
            'pasajeros.*.fecha_nac' => 'nullable|date|before_or_equal:today',
            'pasajeros.*.tipo' => ['nullable', Rule::in(array_keys(AgenciaViajes::PASAJEROS))],
            'pasajeros.*.boleto' => 'nullable|string|max:30',
            'pasajeros.*.tarifa' => 'nullable|numeric|min:0|max:999999',
            'pasajeros.*.tasas' => 'nullable|numeric|min:0|max:999999',
            'pasajeros.*.cargo' => 'nullable|numeric|min:0|max:999999',
            'tdocod' => ['required', Rule::in(['01', '03', '13'])],
            'clinum' => ['nullable', 'regex:/^(\d{8}|\d{11})$/'], 'clinom' => 'nullable|string|max:200', 'clidir' => 'nullable|string|max:200',
            'telefono' => 'nullable|string|max:20',
            'id_med_pag' => 'nullable|integer', 'operacion' => 'nullable|string|max:30',
            'a_cuenta' => 'nullable|numeric|min:0|max:999999',
            'observacion' => 'nullable|string|max:300',
        ], ['clinum.regex' => 'El DNI tiene 8 dígitos y el RUC 11.'], ['clinum' => 'DNI o RUC de quien paga', 'pasajeros.*.nombre' => 'nombre del pasajero']);
        try {
            $id = AgenciaViajes::vender(Auth::user(), $d);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('agencia.ver', $id)->with('success', 'Venta registrada.');
    }

    /** El itinerario con los pasajeros: para imprimir o mandar por WhatsApp */
    public function ver(int $id): View
    {
        $sucursal = $this->sucursal();
        $venta = AgenciaViajes::venta($sucursal, $id) ?? abort(404);
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first();

        return view('empresas.agencia.ver', ['v' => $venta, 'negocio' => $negocio, 'medios' => $this->medios($sucursal),
            'empresa' => DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa ?? null)->first()]);
    }

    public function anular(int $id): RedirectResponse
    {
        try {
            AgenciaViajes::anular($this->sucursal(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Venta anulada.');
    }

    public function proveedores(): View
    {
        return view('empresas.agencia.proveedores', ['proveedores' => AgenciaViajes::proveedores($this->sucursal(true))]);
    }

    public function guardarProveedor(Request $request, ?int $id = null): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        $d = $request->validate([
            'nombre' => 'required|string|max:100',
            'tipo' => ['required', Rule::in(array_keys(AgenciaViajes::TIPOS))],
            'emision' => ['required', Rule::in(array_keys(AgenciaViajes::EMISION))],
            'comision_tipo' => ['required', Rule::in(array_keys(AgenciaViajes::COMISIONES))],
            'comision_valor' => 'nullable|numeric|min:0|max:99999',
            'activo' => 'boolean',
        ]);
        if ($d['comision_tipo'] === 'PORCENTAJE' && (float) ($d['comision_valor'] ?? 0) > 100) {
            return back()->withInput()->with('error', 'La comisión en % no puede pasar de 100.');
        }
        $datos = ['nombre' => mb_strtoupper(trim($d['nombre'])), 'tipo' => $d['tipo'], 'emision' => $d['emision'], 'comision_tipo' => $d['comision_tipo'],
            'comision_valor' => $d['comision_tipo'] === 'NINGUNA' ? 0 : round((float) ($d['comision_valor'] ?? 0), 2),
            'activo' => $request->boolean('activo', true), 'updated_at' => now()];
        if ($id) {
            DB::table('agv_proveedores')->where('id', $id)->where('id_empresa_negocio', $sucursal)->update($datos);
        } else {
            DB::table('agv_proveedores')->insert($datos + ['id_empresa_negocio' => $sucursal, 'created_at' => now()]);
        }

        return back()->with('success', 'Empresa guardada.');
    }

    public function reporte(Request $request): View
    {
        $sucursal = $this->sucursal(true);
        $desde = $request->date('desde')?->toDateString() ?? now()->startOfMonth()->toDateString();
        $hasta = $request->date('hasta')?->toDateString() ?? now()->toDateString();

        return view('empresas.agencia.reporte', [
            'desde' => $desde, 'hasta' => $hasta,
            'porEmpresa' => AgenciaViajes::resumen($sucursal, $desde, $hasta),
            'deudas' => AgenciaViajes::deudas($sucursal),
            'pagos' => AgenciaViajes::pagos($sucursal, $desde, $hasta),
            'saldos' => AgenciaViajes::saldosClientes($sucursal),
            'medios' => $this->medios($sucursal),
        ]);
    }

    public function pagarProveedor(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        $d = $request->validate([
            'proveedor_id' => 'required|integer', 'hasta' => 'required|date', 'ultima' => 'required|integer',
            'id_med_pag' => ['present', 'nullable', 'integer', Rule::exists('medios_pagos', 'id_med_pag')->where('id_empresa_negocio', $sucursal)],
            'operacion' => 'nullable|string|max:30',
        ], [], ['id_med_pag' => 'medio de pago']);
        try {
            $monto = AgenciaViajes::pagarProveedor(Auth::user(), (int) $d['proveedor_id'], $request->date('hasta')->toDateString(), (int) $d['ultima'],
                ((int) $d['id_med_pag']) ?: null, $d['operacion'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pago registrado: S/ '.number_format($monto, 2).'.');
    }

    public function anularPago(int $id): RedirectResponse
    {
        try {
            AgenciaViajes::anularPago($this->sucursal(true), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pago anulado.');
    }

    /** El cliente paga lo que debía del pasaje */
    public function cobrar(Request $request, int $id): RedirectResponse
    {
        $this->sucursal();
        $d = $request->validate(['monto' => 'required|numeric|min:0.01|max:999999', 'id_med_pag' => 'required|integer', 'operacion' => 'nullable|string|max:30']);
        try {
            AgenciaViajes::cobrarSaldo(Auth::user(), $id, (float) $d['monto'], (int) $d['id_med_pag'], $d['operacion'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Cobro registrado.');
    }

    public function configuracion(): View
    {
        return view('empresas.agencia.configuracion', ['config' => AgenciaViajes::config($this->sucursal(true))]);
    }

    public function guardarConfiguracion(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        $d = $request->validate(['modo_factura' => ['required', Rule::in(array_keys(AgenciaViajes::MODOS))], 'cargo_defecto' => 'nullable|numeric|min:0|max:99999']);
        AgenciaViajes::guardarConfig($sucursal, $d['modo_factura'], (float) ($d['cargo_defecto'] ?? 0));

        return back()->with('success', 'Configuración guardada.');
    }
}

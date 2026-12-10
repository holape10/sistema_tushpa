<?php

namespace App\Http\Controllers;

use App\Support\Bitacora;
use App\Support\Sedes\CatalogoCentral;
use App\Support\Sedes\ClienteUnico;
use App\Support\Sedes\LigaSucursales;
use App\Support\Sedes\RepartoMercaderia;
use App\Support\Sedes\TorreControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Mis sedes: lo que solo tiene sentido con varias sucursales. Mira todas las sedes de la empresa a la vez, por eso
 * es del administrador (o de quien tenga la opción "Mis sedes" en su menú).
 */
class SedesController extends Controller
{
    private function autorizar(): string
    {
        $user = Auth::user();
        abort_unless($user->esAdmin() || $user->tieneModulo('/sedes'), 403, 'No tienes acceso a esta pantalla.');

        return (string) $user->IdEmpresa;
    }

    private function vista(string $vista, array $datos): View
    {
        $ruc = (string) Auth::user()->IdEmpresa;

        return view('empresas.sedes.'.$vista, $datos + ['totalSedes' => CatalogoCentral::sedes($ruc)->count()]);
    }

    public function torre(): View
    {
        $ruc = $this->autorizar();

        return $this->vista('torre', ['sedes' => TorreControl::sedes($ruc), 'porHora' => TorreControl::porHora($ruc)]);
    }

    /** Lo mismo, para refrescar la pantalla sin recargarla */
    public function torreDatos(): JsonResponse
    {
        $ruc = $this->autorizar();

        return response()->json(['sedes' => TorreControl::sedes($ruc), 'hora' => now()->format('H:i')]);
    }

    public function liga(Request $request): View
    {
        $ruc = $this->autorizar();
        $periodo = preg_match('/^\d{6}$/', (string) $request->get('periodo')) ? (string) $request->get('periodo') : now()->format('Ym');

        return $this->vista('liga', ['periodo' => $periodo] + LigaSucursales::mes($ruc, $periodo));
    }

    public function catalogo(Request $request): View
    {
        $ruc = $this->autorizar();
        $sedes = CatalogoCentral::sedes($ruc);
        $origen = (int) $request->get('origen', Auth::user()->id_empresa_negocio);
        if (! $sedes->contains('id_empresa_negocio', $origen)) {
            $origen = (int) ($sedes->first()->id_empresa_negocio ?? 0);
        }
        $categoria = (int) $request->get('categoria') ?: null;

        return $this->vista('catalogo', [
            'sedes' => $sedes, 'origen' => $origen, 'buscar' => (string) $request->get('buscar', ''), 'categoria' => $categoria,
            'categorias' => DB::table('categorias')->where('id_empresa_negocio', $origen)->orderBy('cat_nom')->get(['cat_id', 'cat_nom']),
            'productos' => CatalogoCentral::tabla($ruc, $origen, (string) $request->get('buscar', ''), $categoria),
            'programados' => CatalogoCentral::programados($ruc),
        ]);
    }

    public function copiar(Request $request): RedirectResponse
    {
        $this->autorizar();
        $d = $request->validate(['origen' => 'required|integer', 'productos' => 'required|array|max:'.CatalogoCentral::LIMITE, 'productos.*' => 'integer',
            'destinos' => 'required|array', 'destinos.*' => 'integer', 'con_precio' => 'nullable|boolean'],
            ['productos.required' => 'Marca los productos que vas a copiar.', 'destinos.required' => 'Elige a qué sedes.']);
        try {
            $r = CatalogoCentral::copiar(Auth::user(), (int) $d['origen'], $d['productos'], $d['destinos'], $request->boolean('con_precio'));
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('success', "Listo: {$r['creados']} creado(s) y {$r['actualizados']} actualizado(s) en las otras sedes.");
    }

    public function precios(Request $request): RedirectResponse
    {
        $this->autorizar();
        $request->validate(['precio' => 'required|array|max:5000', 'precio.*' => 'nullable|numeric|min:0|max:9999999']);
        $n = CatalogoCentral::guardarPrecios(Auth::user(), $request->input('precio', []));

        return back()->with('success', $n ? "{$n} precio(s) cambiados." : 'No cambiaste ningún precio.');
    }

    public function programar(Request $request): RedirectResponse
    {
        $this->autorizar();
        $d = $request->validate(['IdProducto' => 'required|integer', 'precio' => 'required|numeric|min:0|max:9999999',
            'desde' => 'required|date', 'hasta' => 'nullable|date|after:desde'],
            ['hasta.after' => 'El fin debe ser después del inicio.'], ['IdProducto' => 'producto']);
        try {
            CatalogoCentral::programar(Auth::user(), (int) $d['IdProducto'], (float) $d['precio'], $d['desde'], $d['hasta'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Bitacora::registrar('producto.precio_programado', 'Programó el precio S/ '.number_format((float) $d['precio'], 2).' desde '.$d['desde'].(empty($d['hasta']) ? '' : ' hasta '.$d['hasta']).' en todas las sedes');
        // Si ya toca, que no espere a la tarea programada
        CatalogoCentral::aplicarProgramados();

        return back()->with('success', 'Precio programado para todas las sedes.');
    }

    public function anularProgramado(int $id): RedirectResponse
    {
        $this->autorizar();
        try {
            CatalogoCentral::anularProgramado(Auth::user(), $id);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Anulado.');
    }

    public function reparto(): View
    {
        $ruc = $this->autorizar();

        return $this->vista('reparto', ['sugerencias' => RepartoMercaderia::sugerencias($ruc)->take(300)]);
    }

    public function enviar(Request $request): RedirectResponse
    {
        $this->autorizar();
        $d = $request->validate(['lineas' => 'required|array|max:300', 'lineas.*.IdProducto' => 'required|integer', 'lineas.*.destino' => 'required|integer',
            'lineas.*.cantidad' => 'nullable|numeric|min:0|max:9999999', 'lineas.*.ok' => 'nullable'],
            ['lineas.required' => 'Marca lo que vas a enviar.']);
        $lineas = collect($d['lineas'])->filter(fn ($l) => ! empty($l['ok']) && (float) ($l['cantidad'] ?? 0) > 0)
            ->map(fn ($l) => ['IdProducto' => (int) $l['IdProducto'], 'destino' => (int) $l['destino'], 'cantidad' => (float) $l['cantidad']])->values()->all();
        if (! $lineas) {
            return back()->with('error', 'Marca lo que vas a enviar.');
        }
        try {
            $envios = RepartoMercaderia::enviar(Auth::user(), $lineas);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', '🚚 '.count($envios).' envío(s) creados. Cada sede los ve en Requerimientos y los recibe al llegar.');
    }

    public function clientes(Request $request): View
    {
        $ruc = $this->autorizar();
        $ficha = $request->filled('id') ? ClienteUnico::ficha($ruc, (int) $request->get('id')) : null;

        return $this->vista('clientes', [
            'buscar' => (string) $request->get('buscar', ''), 'resultados' => ClienteUnico::buscar($ruc, (string) $request->get('buscar', '')), 'ficha' => $ficha,
        ]);
    }
}

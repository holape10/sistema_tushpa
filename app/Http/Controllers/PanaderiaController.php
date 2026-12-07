<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Support\Bitacora;
use App\Support\Mermas;
use App\Support\Panaderia;
use App\Support\PanaderiaEncargos;
use App\Support\Recetas;
use App\Support\Rubros;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Panadería: recetas por bolsa, producción por turno y cuadre del día (producido, vendido, sobrante) */
class PanaderiaController extends Controller
{
    /** Sucursal del usuario; solo en el rubro panadería (o sin rubro) y para administrador o caja */
    private function sucursal(bool $soloAdmin = false): int
    {
        abort_unless(Rubros::permite('panaderia'), 404);
        $user = Auth::user();
        abort_unless($soloAdmin ? $user->esAdmin() : $user->esAdminOCaja(), 403, 'Solo el Administrador ve los costos y arma las recetas.');

        return (int) $user->id_empresa_negocio;
    }

    private function fecha(Request $request): string
    {
        try {
            return Carbon::parse($request->get('fecha', now()->toDateString()))->toDateString();
        } catch (\Throwable) {
            return now()->toDateString();
        }
    }

    public function produccion(Request $request): View
    {
        $sucursal = $this->sucursal();
        $fecha = $this->fecha($request);

        return view('empresas.panaderia.produccion', [
            'fecha' => $fecha,
            'recetas' => Panaderia::recetas($sucursal)->map(fn ($r) => ['id' => $r->IdProducto, 'nombre' => $r->pronom, 'rendimiento' => $r->rendimiento,
                'tanda' => $r->tanda, 'costo_tanda' => $r->costo_tanda])->values(),
            'producciones' => DB::table('pan_producciones as p')->join('productos as x', 'x.IdProducto', '=', 'p.IdProducto')
                ->leftJoin('users as u', 'u.IdUsuario', '=', 'p.IdUsuario')
                ->where('p.id_empresa_negocio', $sucursal)->where('p.fecha', $fecha)->orderByDesc('p.id')
                ->get(['p.*', 'x.pronom', 'u.name']),
            'esAdmin' => Auth::user()->esAdmin(),
            'sugerencia' => Panaderia::sugerencia($sucursal, $fecha),
            'encargos' => PanaderiaEncargos::lista($sucursal, 'pendientes', $fecha, $fecha),
            'panaderos' => DB::table('pan_panaderos')->where('id_empresa_negocio', $sucursal)->where('activo', true)->where('cargo', '!=', 'REPARTIDOR')
                ->orderBy('nombre')->get(['id', 'nombre']),
            'hechoPor' => DB::table('pan_produccion_panaderos as pp')->join('pan_panaderos as x', 'x.id', '=', 'pp.panadero_id')
                ->join('pan_producciones as p', 'p.id', '=', 'pp.produccion_id')->where('p.id_empresa_negocio', $sucursal)->where('p.fecha', $fecha)
                ->get(['pp.produccion_id', 'x.nombre'])->groupBy('produccion_id')->map(fn ($g) => $g->pluck('nombre')->implode(', ')),
        ]);
    }

    /** Lo que salió en el turno: varios panes de una vez, cada uno con sus bolsas */
    public function producir(Request $request): RedirectResponse
    {
        $this->sucursal();
        $d = $request->validate([
            'fecha' => 'required|date',
            'turno' => ['required', Rule::in(array_keys(Panaderia::TURNOS))],
            'lineas' => 'required|array|max:200',
            'lineas.*.tandas' => 'nullable|numeric|min:0|max:9999',
            'lineas.*.producido' => 'nullable|numeric|min:0|max:999999',
            'observacion' => 'nullable|string|max:150',
            'panaderos' => 'nullable|array',
            'panaderos.*' => 'integer',
        ], ['lineas.required' => 'Escribe las bolsas de al menos un pan.'], ['lineas.*.tandas' => 'bolsas', 'lineas.*.producido' => 'panes que salieron']);

        try {
            $hecho = Panaderia::producirVarios(Auth::user(), $d);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('panaderia.produccion', ['fecha' => $d['fecha']])
            ->with('success', 'Producción registrada: '.number_format($hecho['panes']).' panes.');
    }

    public function anular(int $id): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        try {
            Panaderia::anular($id, $sucursal);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Bitacora::registrar('almacen.produccion_anular', 'Anuló la producción N° '.$id);

        return back()->with('success', 'Producción anulada.');
    }

    public function recetas(Request $request): View
    {
        $sucursal = $this->sucursal(true);
        $id = (int) $request->get('pan');
        $receta = $id ? DB::table('pan_recetas')->where('IdProducto', $id)->where('id_empresa_negocio', $sucursal)->first() : null;

        return view('empresas.panaderia.recetas', [
            'recetas' => Panaderia::recetas($sucursal),
            'panes' => Producto::where('id_empresa_negocio', $sucursal)->where('proest', 'Activo')->where('promocion', 0)
                ->orderBy('pronom')->limit(1000)->get(['IdProducto', 'pronom']),
            'editar' => $id ? [
                'pan' => $id,
                'rendimiento' => $receta ? (float) $receta->rendimiento : '',
                'tanda' => $receta->tanda ?? 'BOLSA',
                'lineas' => $receta ? Panaderia::insumos($receta->id)->map(fn ($r) => [
                    'insumo' => $r->IdInsumo, 'nombre' => $r->nombre, 'cantidad' => $r->cantidad, 'umecod' => $r->umecod, 'costo' => $r->costo_unitario,
                    'unidades' => $this->unidades($r->ume_insumo, $r->ume_equivalente, (float) $r->factor_equivalente),
                ])->values() : [],
            ] : null,
        ]);
    }

    public function guardarReceta(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        $d = $request->validate([
            'IdProducto' => ['required', 'integer', Rule::exists('productos', 'IdProducto')->where('id_empresa_negocio', $sucursal)],
            'rendimiento' => 'required|numeric|min:0.01|max:99999',
            'tanda' => 'required|string|max:20',
            'lineas' => 'required|array|min:1|max:40',
            'lineas.*.insumo' => ['required', 'integer', 'distinct', Rule::exists('productos', 'IdProducto')->where('id_empresa_negocio', $sucursal)],
            'lineas.*.cantidad' => 'required|numeric|min:0.0001|max:999999',
            'lineas.*.umecod' => 'required|string|max:5',
        ], ['lineas.required' => 'Agrega al menos un insumo.'], ['rendimiento' => 'panes por bolsa']);

        DB::transaction(function () use ($d, $sucursal) {
            $existe = DB::table('pan_recetas')->where('IdProducto', $d['IdProducto'])->value('id');
            $datos = ['rendimiento' => $d['rendimiento'], 'tanda' => mb_strtoupper(trim($d['tanda'])), 'id_empresa_negocio' => $sucursal, 'updated_at' => now()];
            $id = $existe ?: DB::table('pan_recetas')->insertGetId(['IdProducto' => $d['IdProducto'], 'created_at' => now()] + $datos);
            if ($existe) {
                DB::table('pan_recetas')->where('id', $id)->update($datos);
            }
            DB::table('pan_receta_insumos')->where('receta_id', $id)->delete();
            foreach ($d['lineas'] as $l) {
                DB::table('pan_receta_insumos')->insert(['receta_id' => $id, 'IdInsumo' => $l['insumo'], 'cantidad' => $l['cantidad'], 'umecod' => $l['umecod']]);
            }
        });

        return redirect()->route('panaderia.recetas')->with('success', 'Receta guardada.');
    }

    public function eliminarReceta(int $id): RedirectResponse
    {
        $sucursal = $this->sucursal(true);
        $receta = DB::table('pan_recetas')->where('IdProducto', $id)->where('id_empresa_negocio', $sucursal)->first();
        abort_unless($receta, 404);
        DB::table('pan_receta_insumos')->where('receta_id', $receta->id)->delete();
        DB::table('pan_recetas')->where('id', $receta->id)->delete();

        return back()->with('success', 'Receta quitada.');
    }

    public function cuadre(Request $request): View
    {
        $sucursal = $this->sucursal();
        $fecha = $this->fecha($request);

        return view('empresas.panaderia.cuadre', ['fecha' => $fecha, 'filas' => Panaderia::cuadre($sucursal, $fecha), 'esAdmin' => Auth::user()->esAdmin()]);
    }

    /** El pan que sobró y ya no se vende: sale del almacén como merma, con su costo */
    public function darDeBaja(Request $request): RedirectResponse
    {
        $sucursal = $this->sucursal();
        $d = $request->validate([
            'IdProducto' => 'required|integer',
            'cantidad' => 'required|numeric|min:0.01|max:999999',
            'motivo' => ['required', Rule::in(array_keys(Mermas::MOTIVOS))],
        ]);
        $pan = Producto::where('id_empresa_negocio', $sucursal)->findOrFail($d['IdProducto']);
        try {
            Mermas::registrar(Auth::user(), $pan, ['cantidad' => $d['cantidad'], 'umecod' => $pan->umecod ?: 'NIU', 'motivo' => $d['motivo'], 'observacion' => 'SOBRANTE DE PANADERÍA']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Sobrante dado de baja.');
    }

    /** Reporte de panadería por fechas: para decidir qué hacer más, qué menos y cuánto se gana */
    public function reportes(Request $request): View
    {
        $sucursal = $this->sucursal(true);
        try {
            $desde = Carbon::parse($request->get('desde', now()->startOfMonth()->toDateString()))->toDateString();
            $hasta = Carbon::parse($request->get('hasta', now()->toDateString()))->toDateString();
        } catch (\Throwable) {
            [$desde, $hasta] = [now()->startOfMonth()->toDateString(), now()->toDateString()];
        }
        if ($desde > $hasta) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        return view('empresas.panaderia.reportes', ['desde' => $desde, 'hasta' => $hasta] + Panaderia::reporte($sucursal, $desde, $hasta));
    }

    /** @return array<int, array{ume: string, nombre: string, factor: float}> */
    private function unidades(string $ume, ?string $equivalente, float $factor): array
    {
        return collect(Recetas::unidadesPara($ume ?: 'NIU', $equivalente, $factor))
            ->map(fn ($f, $u) => ['ume' => $u, 'nombre' => Recetas::nombreUnidad($u), 'factor' => $f])->values()->all();
    }
}

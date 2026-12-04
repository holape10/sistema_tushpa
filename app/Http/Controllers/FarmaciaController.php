<?php

namespace App\Http\Controllers;

use App\Support\Digemid;
use App\Support\Farmacia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Listas de la botica (principios activos, laboratorios, tipos de medicamento) y el catálogo DIGEMID */
class FarmaciaController extends Controller
{
    private function tipo(string $lista): string
    {
        abort_unless(Farmacia::disponible(), 404);
        $tipo = Farmacia::tipoDeRuta($lista);
        abort_unless($tipo !== null, 404);

        return $tipo;
    }

    private function autorizar(): void
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador cambia estas listas.');
    }

    public function index(Request $request, string $lista)
    {
        $tipo = $this->tipo($lista);
        abort_unless(Auth::user()->esAdminOCaja(), 403);
        $empresa = (string) Auth::user()->IdEmpresa;
        $q = trim((string) $request->get('q'));
        $elementos = collect(Farmacia::lista($tipo, $empresa))
            ->filter(fn ($nombre) => $q === '' || str_contains($nombre, mb_strtoupper($q)));

        return view('empresas.farmacia.listas', [
            'tipo' => $tipo, 'lista' => $lista, 'elementos' => $elementos, 'usos' => Farmacia::usos($tipo, $empresa), 'q' => $q,
            'digemid' => $tipo === 'PRINCIPIO' ? Digemid::estado() : null,
            'ley' => $tipo === 'PRINCIPIO' ? Farmacia::ley32033((int) Auth::user()->id_empresa_negocio) : null,
        ]);
    }

    public function guardar(Request $request, string $lista)
    {
        $tipo = $this->tipo($lista);
        $this->autorizar();
        $request->validate(['nombre' => 'required|string|max:255'], [], ['nombre' => 'nombre']);
        Farmacia::idDe($tipo, $request->nombre, (string) Auth::user()->IdEmpresa);

        return back()->with('success', 'Agregado.');
    }

    public function actualizar(Request $request, string $lista, int $id)
    {
        $tipo = $this->tipo($lista);
        $this->autorizar();
        $request->validate(['nombre' => 'required|string|max:255'], [], ['nombre' => 'nombre']);
        $empresa = (string) Auth::user()->IdEmpresa;
        $nombre = Farmacia::normalizar($request->nombre);
        $fila = DB::table('farmacia_listas')->where('id', $id)->where('IdEmpresa', $empresa)->where('tipo', $tipo)->first();
        abort_unless($fila, 404);
        if (DB::table('farmacia_listas')->where('IdEmpresa', $empresa)->where('tipo', $tipo)->where('nombre', $nombre)->where('id', '!=', $id)->exists()) {
            return back()->with('error', "Ya existe {$nombre}.");
        }
        DB::table('farmacia_listas')->where('id', $id)->update(['nombre' => $nombre, 'updated_at' => now()]);

        return back()->with('success', 'Guardado.');
    }

    public function eliminar(string $lista, int $id)
    {
        $tipo = $this->tipo($lista);
        $this->autorizar();
        $empresa = (string) Auth::user()->IdEmpresa;
        abort_unless(DB::table('farmacia_listas')->where('id', $id)->where('IdEmpresa', $empresa)->where('tipo', $tipo)->exists(), 404);
        $usan = DB::table('productos')->where('IdEmpresa', $empresa)->where(Farmacia::LISTAS[$tipo][2], $id)->count();
        if ($usan) {
            return back()->with('error', "No se puede quitar: lo usan {$usan} producto(s).");
        }
        DB::table('farmacia_listas')->where('id', $id)->delete();

        return back()->with('success', 'Quitado.');
    }

    /** Búsqueda en el catálogo DIGEMID al crear o editar un producto */
    public function buscarDigemid(Request $request)
    {
        $lista = Digemid::buscar((string) $request->get('q'));
        // Los que la sucursal ya creó salen marcados: se abre ese producto en vez de crear otro igual
        $ya = Farmacia::yaCreados((int) Auth::user()->id_empresa_negocio, array_column($lista, 'codigo'), (int) $request->get('producto') ?: null);
        foreach ($lista as &$d) {
            $d['ya'] = isset($ya[$d['codigo']]) ? $ya[$d['codigo']] + ['url' => route('productos.edit', $ya[$d['codigo']]['id'])] : null;
        }

        return response()->json($lista);
    }

    /** Subir el Excel del catálogo DIGEMID: queda para todas las boticas */
    public function subirDigemid(Request $request)
    {
        $this->autorizar();
        $request->validate(['archivo' => 'required|file|max:40960|mimes:xlsx,xls,csv,txt'], [], ['archivo' => 'archivo']);
        @set_time_limit(300);
        @ini_set('memory_limit', '1024M');
        try {
            $total = Digemid::importar($request->file('archivo')->getRealPath(), strtolower($request->file('archivo')->getClientOriginalExtension()));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo guardar el catálogo. Intenta otra vez.');
        }

        return back()->with('success', 'Catálogo DIGEMID cargado: '.number_format($total).' productos.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Support\Discoteca;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Mantenimiento › Modo discoteca: la bolsa de tragos, la pantalla para los televisores (ranking de mesas y celebración
 * de botellas) y la vigilancia de la noche. La pantalla se abre con su enlace (clave), sin usuario, en el televisor.
 */
class DiscotecaController extends Controller
{
    private function sucursal(): int
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el administrador configura el modo discoteca.');
        abort_unless(Discoteca::disponible(), 404);

        return (int) Auth::user()->id_empresa_negocio;
    }

    public function index(): View
    {
        $suc = $this->sucursal();
        $enBolsa = Discoteca::tragos($suc);

        return view('empresas.discoteca.index', [
            'config' => Discoteca::config($suc), 'tragos' => $enBolsa,
            'pantalla' => route('pantalla.ver', Discoteca::token($suc)),
            // Para agregar a la bolsa: los productos que se venden (los que ya están no se repiten)
            'productos' => DB::table('productos')->where('id_empresa_negocio', $suc)->where('proest', 'Activo')->where('propun', '>', 0)
                ->whereNotIn('IdProducto', $enBolsa->pluck('IdProducto'))->orderBy('pronom')->get(['IdProducto', 'pronom', 'propun']),
        ]);
    }

    public function guardar(Request $request): JsonResponse
    {
        $suc = $this->sucursal();
        $d = $request->validate(['bolsa' => 'boolean', 'ranking' => 'boolean', 'montos' => 'boolean', 'vigilancia' => 'boolean',
            'celebrar_desde' => 'nullable|numeric|min:0|max:99999'], [], ['celebrar_desde' => 'monto para celebrar']);
        Discoteca::guardarConfig($suc, $d);

        return response()->json(['ok' => true]);
    }

    /** Agrega o cambia un trago de la bolsa: su precio más bajo y más alto */
    public function trago(Request $request): JsonResponse
    {
        $suc = $this->sucursal();
        $d = $request->validate([
            'IdProducto' => 'required|integer', 'precio_min' => 'required|numeric|min:0.5|max:99999', 'precio_max' => 'required|numeric|gte:precio_min|max:99999',
            'activo' => 'boolean',
        ], ['precio_max.gte' => 'El precio más alto no puede ser menor que el más bajo.'], ['precio_min' => 'precio más bajo', 'precio_max' => 'precio más alto']);
        abort_unless(DB::table('productos')->where('IdProducto', $d['IdProducto'])->where('id_empresa_negocio', $suc)->exists(), 404);
        DB::table('bolsa_tragos')->upsert([[
            'id_empresa_negocio' => $suc, 'IdProducto' => $d['IdProducto'], 'precio_min' => round($d['precio_min'], 2), 'precio_max' => round($d['precio_max'], 2),
            'activo' => $d['activo'] ?? true, 'created_at' => now(), 'updated_at' => now(),
        ]], ['id_empresa_negocio', 'IdProducto'], ['precio_min', 'precio_max', 'activo', 'updated_at']);

        return response()->json(['ok' => true]);
    }

    public function quitarTrago(int $producto): JsonResponse
    {
        $suc = $this->sucursal();
        DB::table('bolsa_tragos')->where('id_empresa_negocio', $suc)->where('IdProducto', $producto)->delete();

        return response()->json(['ok' => true]);
    }

    /** Otro enlace para la pantalla (el anterior deja de funcionar) */
    public function nuevoEnlace(): JsonResponse
    {
        $suc = $this->sucursal();

        return response()->json(['ok' => true, 'enlace' => route('pantalla.ver', Discoteca::token($suc, true))]);
    }

    // ------------------------------------------------------------------ la pantalla (sin usuario, con su clave)

    public function pantalla(string $token): View
    {
        $suc = Discoteca::sucursalDeToken($token);
        abort_unless($suc, 404);

        return view('pantalla.discoteca', [
            'token' => $token, 'negocio' => (string) DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->value('nombre_comercial'),
        ]);
    }

    public function datos(Request $request, string $token): JsonResponse
    {
        $suc = Discoteca::sucursalDeToken($token);
        abort_unless($suc, 404);
        $c = Discoteca::config($suc);
        $ranking = $c['ranking'] ? Discoteca::ranking($suc) : [];
        if (! $c['montos']) {
            $ranking = array_map(fn ($r) => array_diff_key($r, ['total' => 0]), $ranking);
        }

        return response()->json([
            'hora' => now()->format('H:i'), 'bolsa' => Discoteca::bolsaPantalla($suc), 'ranking' => $ranking,
            'celebraciones' => $c['ranking'] ? Discoteca::celebraciones($suc, (int) $request->query('despues', 0)) : [],
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\Producto;
use App\Support\Asistente\CartaFoto;
use App\Support\Rubros;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Productos › Cargar carta (IA): fotos de las hojas de la carta → categorías y platos con su precio. Primero se leen
 * (una foto por pedido) y se revisan en pantalla; al aceptar se crean como Preparado con el guardado de Nuevo Producto.
 */
class CartaFotoController extends Controller
{
    /** Tope de platos por vez (una carta grande entra en una sola pasada) */
    public const MAX_CREAR = 300;

    private function autorizar(): void
    {
        $user = Auth::user();
        abort_unless($user->esAdmin() || $user->tieneModulo('/productos'), 403, 'No tienes acceso a productos.');
    }

    public function leer(Request $request): JsonResponse
    {
        $this->autorizar();
        $request->validate(['foto' => 'required|file|max:12288|extensions:'.CartaFoto::EXTENSIONES],
            ['foto.extensions' => 'Toma una foto (JPG o PNG).', 'foto.max' => 'La foto pesa más de 12 MB.']);
        set_time_limit(120);
        try {
            return response()->json(['ok' => true] + CartaFoto::leer(Auth::user(), $request->file('foto')));
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()]);
        }
    }

    public function crear(Request $request, ProductoController $productos): JsonResponse
    {
        $this->autorizar();
        $d = $request->validate([
            'platos' => 'required|array|min:1|max:'.self::MAX_CREAR,
            'platos.*.nombre' => 'required|string|max:150', 'platos.*.precio' => 'required|numeric|min:0.01|max:999999',
            'platos.*.categoria' => 'nullable|string|max:50', 'platos.*.descripcion' => 'nullable|string|max:250',
        ], ['platos.*.precio.required' => 'Falta el precio de algún plato.'], ['platos.*.precio' => 'precio', 'platos.*.nombre' => 'nombre']);
        $user = Auth::user();
        set_time_limit(300);
        // En restaurante los platos son Preparado (salen por receta); en otro rubro, producto común
        $tipo = in_array(2, Rubros::tiposProducto(), true) ? 2 : 0;

        $categorias = [];
        $vistos = [];
        $resultados = [];
        foreach ($d['platos'] as $p) {
            $nombre = mb_strtoupper(trim(preg_replace('/\s+/', ' ', $p['nombre'])));
            if (isset($vistos[$nombre]) || Producto::where('id_empresa_negocio', $user->id_empresa_negocio)->where('pronom', $nombre)->exists()) {
                $resultados[] = ['nombre' => $nombre, 'ok' => false, 'mensaje' => 'Ya existe'];

                continue;
            }
            $vistos[$nombre] = true;
            $categoria = mb_strtoupper(trim((string) ($p['categoria'] ?? ''))) ?: 'CARTA';
            $categorias[$categoria] ??= Categoria::firstOrCreate(
                ['cat_nom' => $categoria, 'id_empresa_negocio' => $user->id_empresa_negocio],
                ['IdEmpresa' => $user->IdEmpresa, 'visible' => 1])->cat_id;

            // El mismo guardado del formulario de Nuevo Producto
            $sub = Request::create('', 'POST', [
                'promocion' => $tipo, 'pronom' => $nombre, 'propun' => $p['precio'], 'umecod' => 'NIU', 'cat_id' => $categorias[$categoria],
                'descripcion' => $p['descripcion'] ?? null,
            ]);
            $sub->setUserResolver(fn () => $user);
            $sub->setLaravelSession($request->session());
            try {
                $productos->store($sub);
                $resultados[] = ['nombre' => $nombre, 'ok' => true, 'mensaje' => 'Creado'];
            } catch (ValidationException $e) {
                $resultados[] = ['nombre' => $nombre, 'ok' => false, 'mensaje' => collect($e->errors())->flatten()->first()];
            }
        }
        $request->session()->forget('success');
        $creados = collect($resultados)->where('ok', true)->count();

        return response()->json(['ok' => $creados > 0, 'creados' => $creados, 'categorias' => count($categorias), 'resultados' => $resultados]);
    }
}

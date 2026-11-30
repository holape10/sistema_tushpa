<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stock de un producto en las otras sucursales de la empresa, para el Punto Venta: si en esta tienda no hay, el
 * vendedor ve en cuál sí hay (con su dirección y teléfono) para pedirlo o mandar al cliente.
 * Cada sucursal tiene sus propios productos: se reconocen por el código, el código de barras o el nombre exacto.
 * Solo lee; empresas con una sola sucursal no ven nada.
 */
class StockSucursales
{
    /** @return list<int> las otras sucursales activas de la empresa del usuario */
    public static function otras(User $user): array
    {
        return DB::table('empresa_negocios')->where('IdEmpresa', $user->IdEmpresa)->where('estado', 'Activo')
            ->where('id_empresa_negocio', '<>', $user->id_empresa_negocio)->orderBy('id_empresa_negocio')
            ->pluck('id_empresa_negocio')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * El producto en cada otra sucursal (la de más stock primero); null si el producto no es de esta sucursal.
     *
     * @return array{producto: string, sucursales: list<array{sucursal: string, direccion: ?string, telefono: ?string, stock: float, precio: float, unidad: ?string}>}|null
     */
    public static function de(User $user, int $productoId): ?array
    {
        $p = DB::table('productos')->where('IdProducto', $productoId)->where('id_empresa_negocio', $user->id_empresa_negocio)
            ->first(['procod', 'codigo_barra', 'pronom']);
        if (! $p) {
            return null;
        }
        $otras = self::otras($user);
        $codigo = trim((string) $p->procod);
        $barra = trim((string) $p->codigo_barra);

        $lista = [];
        foreach ($otras as $sucursal) {
            $igual = DB::table('productos')->where('id_empresa_negocio', $sucursal)->where('proest', 'Activo')
                ->where(fn ($w) => $w->when($codigo !== '', fn ($x) => $x->orWhere('procod', $codigo))
                    ->when($barra !== '', fn ($x) => $x->orWhere('codigo_barra', $barra))
                    ->orWhere('pronom', $p->pronom))
                // Primero el del mismo código; luego el del código de barras; al final el del mismo nombre
                ->orderByRaw('procod = ? DESC, codigo_barra = ? DESC', [$codigo, $barra])
                ->first(['IdProducto', 'propun', 'umecod']);
            if (! $igual) {
                continue;
            }
            $almacen = Kardex::almacenPredeterminado($sucursal);
            $stock = $almacen ? (float) DB::table('producto_stock')->where('IdProducto', $igual->IdProducto)->where('id_almacen', $almacen->id_almacen)->sum('stock') : 0.0;
            $s = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first(['nombre_comercial', 'direccion', 'telefono']);
            $lista[] = ['sucursal' => (string) $s->nombre_comercial, 'direccion' => $s->direccion, 'telefono' => $s->telefono,
                'stock' => round($stock, 3), 'precio' => (float) $igual->propun, 'unidad' => $igual->umecod];
        }
        // Las que tienen más stock, primero
        usort($lista, fn ($a, $b) => $b['stock'] <=> $a['stock']);

        return ['producto' => (string) $p->pronom, 'sucursales' => $lista];
    }
}

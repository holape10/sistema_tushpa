<?php

namespace App\Support\Tenancy;

use App\Models\User;
use App\Support\Bitacora;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panel › Corregir productos › Borrar todos los productos: deja una empresa sin productos ni movimientos de almacén
 * para que cargue su Excel nuevo, sin tocar sus ventas ni sus compras. Las ventas guardan el nombre de cada producto
 * (cdedes); las compras no, así que en las compras antiguas el producto sale como "Producto N".
 *
 * Antes de borrar se saca una copia de toda la base (Respaldos), así se puede volver atrás desde Respaldos.
 * No se hace si hay pedidos abiertos: sus líneas se quedarían sin producto.
 */
class VaciarProductos
{
    /** Lo que se borra, en este orden: primero lo que cuelga del producto y al final los productos */
    public const TABLAS = [
        'movimientos_productos' => 'Movimientos (kardex)', 'inventario_detalle' => 'Detalle de inventarios', 'inventario_cabecera' => 'Inventarios',
        'producto_stock' => 'Stock por almacén', 'producto_lote' => 'Lotes', 'producto_series' => 'Series', 'producto_presentacion' => 'Presentaciones',
        'producto_precio_dinamico' => 'Precios por cantidad', 'producto_receta' => 'Recetas', 'combos' => 'Combos', 'costo_historial' => 'Historial de costos',
        'productos' => 'Productos',
    ];

    /** Pruebas: reemplaza la copia de la base (mysqldump) */
    public static ?\Closure $copiar = null;

    /** Lo que NO se toca (para mostrarlo en la revisión) */
    public const QUEDAN = ['cpe_cabecera' => 'Ventas', 'compras_cabecera' => 'Compras'];

    /**
     * Cuántas filas hay en cada tabla que se borra, cuántas ventas y compras quedan, y los pedidos abiertos.
     *
     * @return array{borra: array<string, int>, quedan: array<string, int>, pedidos_abiertos: int}
     */
    public static function revisar(string $base): array
    {
        return Tenancy::en($base, function () {
            $contar = fn (array $tablas) => collect($tablas)->keys()->filter(fn ($t) => Schema::hasTable($t))
                ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();

            return ['borra' => $contar(self::TABLAS), 'quedan' => $contar(self::QUEDAN),
                'pedidos_abiertos' => Schema::hasTable('pedidos') ? DB::table('pedidos')->where('ped_est', 'Aperturado')->count() : 0];
        });
    }

    /**
     * Saca la copia y borra todo junto (si algo falla no se borra nada).
     *
     * @return array{borrado: array<string, int>, copia: string}
     */
    public static function vaciar(string $base, string $quien): array
    {
        $antes = self::revisar($base);
        if ($antes['pedidos_abiertos'] > 0) {
            throw new \RuntimeException("Hay {$antes['pedidos_abiertos']} pedido(s) o mesa(s) abiertos: que los cobren o anulen antes de borrar los productos.");
        }
        $copia = self::$copiar ? (self::$copiar)($base) : Respaldos::crear($base, 'antes-borrar-productos');

        $borrado = Tenancy::en($base, function () use ($quien, $antes) {
            DB::transaction(function () {
                foreach (array_keys(self::TABLAS) as $tabla) {
                    if (Schema::hasTable($tabla)) {
                        DB::table($tabla)->delete();
                    }
                }
            });
            $admin = User::whereIn('IdUsuario', DB::table('role_user')->where('role_id', 2)->pluck('user_IdUsuario'))->orderBy('IdUsuario')->first();
            if ($admin) {
                Bitacora::registrar('producto.vaciar_panel', "Borró todos los productos y sus movimientos desde el panel ({$quien}): "
                    .number_format($antes['borra']['productos'] ?? 0).' productos. Ventas y compras intactas.', null,
                    ['usuario' => $admin, 'nombre' => 'PANEL TUSHPA · '.$quien, 'alerta' => true, 'datos' => ['antes' => $antes['borra']]]);
            }

            return $antes['borra'];
        });

        return ['borrado' => $borrado, 'copia' => basename($copia)];
    }
}

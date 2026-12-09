<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mercadería parada: lo que tiene stock pero no se vende hace tiempo, con la plata que hay metida en cada producto.
 * Así el dueño sabe qué rematar, qué dejar de comprar y cuánto capital tiene inmovilizado.
 *
 * Las fechas salen del kardex (movimientos_productos), que tiene índice por producto y ya cuenta los componentes de un
 * combo vendido. "Última venta" es la última salida con comprobante; si nunca se vendió, se cuenta desde que llegó
 * (su primer ingreso), para no marcar como parado lo que recién entró.
 */
class MercaderiaParada
{
    /** Días sin vender que se pueden elegir */
    public const DIAS = [30, 60, 90, 180, 365];

    /** Filas que se muestran en pantalla (el Excel lleva todas) */
    public const EN_PANTALLA = 300;

    /**
     * @return array{productos: Collection, total_productos: int, capital: float, inventario: float, rangos: array<string, array{cantidad: int, capital: float}>}
     */
    public static function datos(int $sucursal, int $dias, ?int $almacen = null, ?int $categoria = null, string $buscar = '', string $orden = 'valor'): array
    {
        $dias = in_array($dias, self::DIAS, true) ? $dias : 60;
        $limite = now()->subDays($dias)->toDateString();

        // Stock de la sucursal (o de un almacén) por producto: solo lo que tiene existencias
        $stock = DB::table('producto_stock as ps')->join('almacenes as a', 'a.id_almacen', '=', 'ps.id_almacen')
            ->where('a.id_empresa_negocio', $sucursal)
            ->when($almacen, fn ($q) => $q->where('ps.id_almacen', $almacen))
            ->groupBy('ps.IdProducto')->havingRaw('SUM(ps.stock) > 0.0001')
            ->select('ps.IdProducto', DB::raw('SUM(ps.stock) as stock'));

        $productos = DB::table('productos as p')->joinSub($stock, 's', 's.IdProducto', '=', 'p.IdProducto')
            ->leftJoin('categorias as c', 'c.cat_id', '=', 'p.cat_id')
            ->where('p.id_empresa_negocio', $sucursal)->whereIn('p.promocion', [0, 4])
            ->when($categoria, fn ($q) => $q->where('p.cat_id', $categoria))
            ->tap(fn ($q) => Buscar::palabras($q, $buscar, ['p.pronom'], ['p.procod', 'p.codigo_barra']))
            ->get(['p.IdProducto', 'p.procod', 'p.pronom', 'p.umecod', 'p.ume_equivalente', 'p.factor_equivalente', 'p.costo', 'p.propun',
                'c.cat_nom', 's.stock']);

        $fechas = self::fechas($productos->pluck('IdProducto')->all(), $almacen);
        $hoy = now()->startOfDay();
        $inventario = 0.0;

        $parados = $productos->map(function ($p) use ($fechas, $hoy, &$inventario) {
            $f = $fechas[$p->IdProducto] ?? null;
            $p->stock = (float) $p->stock;
            $p->valor = round($p->stock * max(0, (float) $p->costo), 2);
            $inventario += $p->valor;
            $p->ultima_venta = $f->ultima_venta ?? null;
            $p->ultimo_ingreso = $f->ultimo_ingreso ?? null;
            // Desde cuándo está quieto: su última venta o, si nunca se vendió, desde que llegó
            $p->desde = $p->ultima_venta ?? $f->primer_ingreso ?? null;
            $p->dias = $p->desde ? (int) Carbon::parse($p->desde)->startOfDay()->diffInDays($hoy) : null;

            return $p;
        })->filter(fn ($p) => $p->desde === null || $p->desde < $limite)->values();

        $parados = $orden === 'dias'
            ? $parados->sortByDesc(fn ($p) => $p->dias ?? PHP_INT_MAX)->values()
            : $parados->sortByDesc('valor')->values();

        return [
            'productos' => $parados,
            'total_productos' => $parados->count(),
            'capital' => round($parados->sum('valor'), 2),
            'inventario' => round($inventario, 2),
            'rangos' => self::rangos($parados),
        ];
    }

    /**
     * Última venta, último ingreso y primer ingreso de cada producto (del kardex).
     * Las devoluciones por anulación entran con su comprobante: no cuentan como ingreso.
     *
     * @param  array<int, int>  $ids
     * @return array<int, object>
     */
    private static function fechas(array $ids, ?int $almacen): array
    {
        $fechas = [];
        foreach (array_chunk($ids, 1000) as $grupo) {
            DB::table('movimientos_productos')->whereIn('IdProducto', $grupo)
                ->when($almacen, fn ($q) => $q->where('id_almacen', $almacen))
                ->groupBy('IdProducto')
                ->get(['IdProducto',
                    DB::raw("MAX(CASE WHEN mov_tip = 'E' AND IdCpe_cabecera IS NOT NULL THEN fecha_mov END) as ultima_venta"),
                    DB::raw("MAX(CASE WHEN mov_tip = 'I' AND IdCpe_cabecera IS NULL THEN fecha_mov END) as ultimo_ingreso"),
                    DB::raw("MIN(CASE WHEN mov_tip = 'I' AND IdCpe_cabecera IS NULL THEN fecha_mov END) as primer_ingreso")])
                ->each(function ($f) use (&$fechas) {
                    $fechas[(int) $f->IdProducto] = $f;
                });
        }

        return $fechas;
    }

    /**
     * Cuántos productos y cuánta plata hay en cada tramo de días sin vender.
     *
     * @return array<string, array{cantidad: int, capital: float}>
     */
    private static function rangos(Collection $parados): array
    {
        $tramos = ['Menos de 3 meses' => [0, 89], '3 a 6 meses' => [90, 179], '6 meses a 1 año' => [180, 364], 'Más de 1 año' => [365, PHP_INT_MAX]];
        $rangos = [];
        foreach ($tramos as $nombre => [$min, $max]) {
            $grupo = $parados->filter(fn ($p) => $p->dias !== null && $p->dias >= $min && $p->dias <= $max);
            $rangos[$nombre] = ['cantidad' => $grupo->count(), 'capital' => round($grupo->sum('valor'), 2)];
        }
        $sinDatos = $parados->whereNull('dias');
        $rangos['Sin movimientos'] = ['cantidad' => $sinDatos->count(), 'capital' => round($sinDatos->sum('valor'), 2)];

        return $rangos;
    }
}

<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Costos absurdos en el kardex: un código de barras escrito en el precio de una compra, o costos de un sistema anterior
 * que se fueron multiplicando. Disparan el costo promedio del inventario valorizado.
 * Es raro el costo unitario de al menos S/ 100 que pasa 20 veces el precio de venta (o S/ 10,000 si no tiene precio).
 */
class CostosRaros
{
    public const VECES = 20;

    public const MINIMO = 100;

    public const SIN_PRECIO = 10000;

    /**
     * Productos de la sucursal con movimientos de costo absurdo.
     *
     * @return Collection<int, object{IdProducto: int, procod: string, pronom: string, propun: float, costo: float, movimientos: int, mayor: float}>
     */
    public static function productos(int $sucursal): Collection
    {
        return self::movimientos($sucursal)
            ->groupBy('p.IdProducto', 'p.procod', 'p.pronom', 'p.propun', 'p.costo')
            ->orderBy('p.pronom')
            ->get(['p.IdProducto', 'p.procod', 'p.pronom', 'p.propun', 'p.costo', DB::raw('COUNT(*) as movimientos'), DB::raw('MAX(m.costo) as mayor')]);
    }

    /**
     * Cambia los costos absurdos por un costo creíble del mismo producto: el de su ficha si está bien, o el de su última
     * compra normal; si no hay ninguno, 0 (el kardex valoriza con el promedio). La ficha absurda también se corrige.
     *
     * @return array{movimientos: int, productos: int}
     */
    public static function corregir(int $sucursal): array
    {
        return DB::transaction(function () use ($sucursal) {
            $movimientos = 0;
            $productos = self::productos($sucursal);
            foreach ($productos as $p) {
                $nuevo = self::costoCreible((int) $p->IdProducto, (float) $p->costo, (float) $p->propun);
                $movimientos += self::movimientos($sucursal)->where('m.IdProducto', $p->IdProducto)->update(['m.costo' => $nuevo]);
                if (self::esRaro((float) $p->costo, (float) $p->propun)) {
                    DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['costo' => $nuevo]);
                }
            }

            return ['movimientos' => $movimientos, 'productos' => $productos->count()];
        });
    }

    public static function esRaro(float $costo, float $precio): bool
    {
        return $precio > 0 ? $costo >= self::MINIMO && $costo > $precio * self::VECES : $costo >= self::SIN_PRECIO;
    }

    private static function costoCreible(int $producto, float $ficha, float $precio): float
    {
        if ($ficha > 0 && ! self::esRaro($ficha, $precio)) {
            return $ficha;
        }
        $compras = DB::table('movimientos_productos')->where('IdProducto', $producto)->where('mov_tip', 'I')->where('costo', '>', 0)
            ->orderByDesc('fecha_mov')->orderByDesc('mov_pro_id')->limit(50)->pluck('costo');

        return (float) ($compras->first(fn ($c) => ! self::esRaro((float) $c, $precio)) ?? 0);
    }

    private static function movimientos(int $sucursal): Builder
    {
        return DB::table('movimientos_productos as m')
            ->join('productos as p', 'p.IdProducto', '=', 'm.IdProducto')
            ->where('m.id_empresa_negocio', $sucursal)
            ->where(fn ($q) => self::condicion($q, 'm.costo', 'p.propun'));
    }

    private static function condicion(Builder $q, string $costo, string $precio): void
    {
        $q->where(fn ($c) => $c->where($precio, '>', 0)->where($costo, '>=', self::MINIMO)->whereRaw("{$costo} > {$precio} * ?", [self::VECES]))
            ->orWhere(fn ($c) => $c->where($precio, '<=', 0)->where($costo, '>=', self::SIN_PRECIO));
    }
}

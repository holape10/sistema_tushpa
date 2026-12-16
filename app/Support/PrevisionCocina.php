<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué preparar: cuántas porciones de cada plato se venden normalmente ese día de la semana (las últimas SEMANAS semanas)
 * y los insumos que eso gasta según las recetas, contra el stock que hay. Así la cocina prepara lo justo: menos merma y
 * menos "se acabó".
 *
 * Solo cuentan los días de la semana en que hubo ventas (si un lunes no se abrió, no baja el promedio). Solo lee.
 */
class PrevisionCocina
{
    /** Semanas hacia atrás que se miran */
    public const SEMANAS = 4;

    /**
     * @return array{fecha: CarbonImmutable, dias_con_ventas: int, platos: Collection, insumos: Collection}
     */
    public static function para(int $sucursal, CarbonImmutable $fecha): array
    {
        $fechas = collect(range(1, self::SEMANAS))->map(fn ($s) => $fecha->subWeeks($s)->toDateString())->all();

        // Lo vendido de cada plato (Preparados, la jarra cuenta como sus vasos) en esos mismos días de la semana, sin anuladas ni notas de crédito
        $ventas = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->join('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')->where('c.tdocod', '!=', '07')
            ->whereIn('c.ccafem', $fechas)->where('p.promocion', 2)
            ->groupBy('d.IdProducto', 'c.ccafem')
            ->get(['d.IdProducto', 'c.ccafem', DB::raw('SUM(d.cdecan * COALESCE(NULLIF(d.cpe_det_factor, 0), 1)) as cantidad')]);
        $diasConVentas = DB::table('cpe_cabecera')->where('id_empresa_negocio', $sucursal)->whereNull('ccabaj')
            ->whereIn('ccafem', $fechas)->distinct()->count('ccafem');

        $nombres = DB::table('productos as p')->leftJoin('categorias as c', 'c.cat_id', '=', 'p.cat_id')
            ->whereIn('p.IdProducto', $ventas->pluck('IdProducto')->unique())
            ->get(['p.IdProducto', 'p.pronom', 'c.cat_nom'])->keyBy('IdProducto');

        $platos = $ventas->groupBy('IdProducto')->map(function (Collection $dias, $id) use ($diasConVentas, $nombres) {
            $total = (float) $dias->sum('cantidad');

            return (object) [
                'id' => (int) $id, 'nombre' => $nombres[$id]->pronom ?? '', 'categoria' => $nombres[$id]->cat_nom ?? null,
                'promedio' => round($total / max($diasConVentas, 1), 1),
                'maximo' => (float) $dias->max('cantidad'),
                // Porciones a preparar: el promedio redondeado hacia arriba
                'preparar' => (int) ceil($total / max($diasConVentas, 1)),
            ];
        })->filter(fn ($p) => $p->preparar > 0)->sortByDesc('preparar')->values();

        return ['fecha' => $fecha, 'dias_con_ventas' => $diasConVentas, 'platos' => $platos, 'insumos' => self::insumos($sucursal, $platos)];
    }

    /**
     * Lo que gastan esas porciones según las recetas, sumado por insumo, con el stock del almacén principal y lo que falta.
     *
     * @return Collection<int, object{id: int, nombre: string, unidad: string, necesario: float, stock: float, falta: float}>
     */
    private static function insumos(int $sucursal, Collection $platos): Collection
    {
        if ($platos->isEmpty()) {
            return collect();
        }
        $porciones = $platos->pluck('preparar', 'id');
        $necesario = [];
        DB::table('producto_receta as r')->join('productos as i', 'i.IdProducto', '=', 'r.IdInsumo')
            ->whereIn('r.IdProducto', $porciones->keys())
            ->get(['r.IdProducto', 'r.IdInsumo', 'r.cantidad', 'r.umecod', 'i.umecod as ume_insumo', 'i.ume_equivalente', 'i.factor_equivalente'])
            ->each(function ($r) use ($porciones, &$necesario) {
                $base = Recetas::enUnidadDelInsumo((float) $r->cantidad, (string) $r->umecod, (string) $r->ume_insumo, $r->ume_equivalente, (float) $r->factor_equivalente);
                $necesario[$r->IdInsumo] = ($necesario[$r->IdInsumo] ?? 0) + $base * (int) $porciones[$r->IdProducto];
            });
        if (! $necesario) {
            return collect();
        }

        $almacen = Kardex::almacenPredeterminado($sucursal)?->id_almacen;
        $stock = $almacen ? DB::table('producto_stock')->where('id_almacen', $almacen)->whereIn('IdProducto', array_keys($necesario))->pluck('stock', 'IdProducto') : collect();

        return DB::table('productos')->whereIn('IdProducto', array_keys($necesario))->get(['IdProducto', 'pronom', 'umecod'])
            ->map(function ($i) use ($necesario, $stock) {
                $hay = (float) ($stock[$i->IdProducto] ?? 0);
                $falta = max(0, $necesario[$i->IdProducto] - max($hay, 0));

                return (object) ['id' => (int) $i->IdProducto, 'nombre' => $i->pronom, 'unidad' => $i->umecod ?: 'NIU',
                    'necesario' => round($necesario[$i->IdProducto], 3), 'stock' => $hay, 'falta' => round($falta, 3)];
            })
            ->sortBy(fn ($i) => [$i->falta > 0 ? 0 : 1, $i->nombre])->values();
    }
}

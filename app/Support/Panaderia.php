<?php

namespace App\Support;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Panadería: la receta es de un pan (como el plato del restobar: 20 g de harina, 1 g de levadura…), así el costo
 * por pan sale directo. Al producir solo se escribe cuántos panes salieron: los insumos se sacan del almacén por esa
 * cantidad (operación 10 de SUNAT) y se suman los panes (operación 19). El cuadre compara lo producido con lo vendido
 * y lo dado de baja.
 *
 * pan_recetas.rendimiento queda en 1; las recetas antiguas por bolsa se pasaron a un pan en una migración.
 */
class Panaderia
{
    public const TURNOS = ['MADRUGADA' => 'Madrugada', 'TARDE' => 'Tarde', 'NOCHE' => 'Noche'];

    /**
     * Insumos de la receta con su costo, la cantidad llevada a la unidad del insumo.
     *
     * @return Collection<int, object>
     */
    public static function insumos(int $recetaId): Collection
    {
        return DB::table('pan_receta_insumos as r')->join('productos as i', 'i.IdProducto', '=', 'r.IdInsumo')
            ->where('r.receta_id', $recetaId)->orderBy('r.id')
            ->get(['r.IdInsumo', 'i.pronom as nombre', 'r.cantidad', 'r.umecod', 'i.umecod as ume_insumo', 'i.costo as costo_unitario',
                'i.ume_equivalente', 'i.factor_equivalente'])
            ->map(function ($r) {
                $r->cantidad = (float) $r->cantidad;
                $r->costo_unitario = (float) $r->costo_unitario;
                $r->cantidad_base = Recetas::enUnidadDelInsumo($r->cantidad, $r->umecod, $r->ume_insumo, $r->ume_equivalente, (float) $r->factor_equivalente);
                $r->costo = round($r->cantidad_base * $r->costo_unitario, 4);

                return $r;
            });
    }

    /**
     * Panes con receta de la sucursal, con su costo por pan.
     *
     * @return Collection<int, object>
     */
    public static function recetas(int $sucursal): Collection
    {
        $recetas = DB::table('pan_recetas as r')->join('productos as p', 'p.IdProducto', '=', 'r.IdProducto')
            ->where('r.id_empresa_negocio', $sucursal)->orderBy('p.pronom')
            ->get(['r.id', 'r.IdProducto', 'r.rendimiento', 'r.tanda', 'p.pronom', 'p.propun']);
        $costos = DB::table('pan_receta_insumos as r')->join('productos as i', 'i.IdProducto', '=', 'r.IdInsumo')
            ->whereIn('r.receta_id', $recetas->pluck('id'))
            ->get(['r.receta_id', 'r.cantidad', 'r.umecod', 'i.umecod as ume_insumo', 'i.costo', 'i.ume_equivalente', 'i.factor_equivalente'])
            ->groupBy('receta_id')
            ->map(fn ($g) => round($g->sum(fn ($r) => Recetas::enUnidadDelInsumo((float) $r->cantidad, $r->umecod, $r->ume_insumo,
                $r->ume_equivalente, (float) $r->factor_equivalente) * (float) $r->costo), 4));

        return $recetas->map(function ($r) use ($costos) {
            $r->rendimiento = (float) $r->rendimiento;
            $r->con_receta = isset($costos[$r->id]);
            $r->costo_tanda = (float) ($costos[$r->id] ?? 0);
            $r->costo_pan = $r->rendimiento > 0 ? round($r->costo_tanda / $r->rendimiento, 4) : 0.0;
            $r->precio = (float) $r->propun;
            $r->ganancia = $r->precio > 0 ? round(($r->precio - $r->costo_pan) / $r->precio * 100, 1) : null;

            return $r;
        });
    }

    /**
     * Registra la producción: saca los insumos de los panes hechos y suma esos panes.
     *
     * @param  array{fecha: string, turno: string, producido: float, observacion: ?string, panaderos?: array<int, int>}  $d
     */
    public static function producir(User $user, int $idProducto, array $d): int
    {
        $sucursal = (int) $user->id_empresa_negocio;
        if (! DB::table('productos')->where('IdProducto', $idProducto)->where('id_empresa_negocio', $sucursal)->exists()) {
            throw new \RuntimeException('Ese pan no existe.');
        }
        $receta = DB::table('pan_recetas')->where('IdProducto', $idProducto)->where('id_empresa_negocio', $sucursal)->first();
        // Sin receta también se produce (como el plato sin receta del restobar): suma los panes y no saca insumos
        $insumos = $receta ? self::insumos($receta->id) : collect();
        $producido = round((float) ($d['producido'] ?? 0), 2);
        if ($producido <= 0) {
            throw new \RuntimeException('Escribe cuántos panes salieron.');
        }
        // Veces que se aplica la receta: con la receta de un pan es igual a los panes
        $tandas = round($producido / max((float) ($receta->rendimiento ?? 1), 0.0001), 4);

        return DB::transaction(function () use ($user, $sucursal, $idProducto, $d, $insumos, $tandas, $producido) {
            $almacen = Kardex::almacenPredeterminado($sucursal);
            if (! $almacen) {
                throw new \RuntimeException('La sucursal no tiene almacén.');
            }
            // Con la cantidad sin redondear: un pan gasta décimas de céntimo y redondear antes de multiplicar desvía el total
            $costoInsumos = round($insumos->sum(fn ($i) => $i->cantidad_base * $i->costo_unitario) * $tandas, 2);
            $costoUnitario = round($costoInsumos / $producido, 4);
            $nombre = DB::table('productos')->where('IdProducto', $idProducto)->value('pronom');

            $id = DB::table('pan_producciones')->insertGetId([
                'fecha' => $d['fecha'], 'turno' => $d['turno'], 'IdProducto' => $idProducto, 'tandas' => $tandas, 'esperado' => $producido,
                'producido' => $producido, 'costo_insumos' => $costoInsumos, 'costo_unitario' => $costoUnitario, 'id_almacen' => $almacen->id_almacen,
                'IdUsuario' => $user->IdUsuario, 'estado' => 'ACTIVA', 'observacion' => $d['observacion'] ?? null,
                'id_empresa_negocio' => $sucursal, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Quiénes la hicieron: de aquí sale lo que se le paga a cada panadero
            $panaderos = DB::table('pan_panaderos')->where('id_empresa_negocio', $sucursal)->whereIn('id', array_map('intval', $d['panaderos'] ?? []))->pluck('id');
            foreach ($panaderos as $panadero) {
                DB::table('pan_produccion_panaderos')->insert(['produccion_id' => $id, 'panadero_id' => $panadero]);
            }
            $descripcion = mb_substr('PRODUCCIÓN #'.$id.' '.$nombre, 0, 100);
            foreach ($insumos as $i) {
                $cantidad = round($i->cantidad_base * $tandas, 4);
                DB::table('pan_produccion_insumos')->insert(['produccion_id' => $id, 'IdInsumo' => $i->IdInsumo, 'cantidad' => $cantidad, 'costo' => $i->costo_unitario]);
                Kardex::registrar($i->IdInsumo, $almacen->id_almacen, $cantidad, 'E', [
                    'cod_tip_ope' => '10', 'descripcion' => $descripcion, 'costo' => $i->costo_unitario, 'fecha_mov' => $d['fecha'],
                    'IdProducto_rel' => $idProducto,
                ]);
            }
            Kardex::registrar($idProducto, $almacen->id_almacen, $producido, 'I', [
                'cod_tip_ope' => '19', 'descripcion' => $descripcion, 'costo' => $costoUnitario, 'fecha_mov' => $d['fecha'],
            ]);
            // El pan queda con el costo de su última producción: así la rentabilidad usa lo que de verdad cuesta hoy
            if ($costoUnitario > 0) {
                DB::table('productos')->where('IdProducto', $idProducto)->update(['costo' => $costoUnitario]);
            }

            return $id;
        });
    }

    /**
     * Lo que salió en un turno, todos los panes de una vez (así lo cuenta el maestro al terminar).
     *
     * @param  array{fecha: string, turno: string, panes: array<int|string, mixed>, observacion?: ?string, panaderos?: array<int, int>}  $d
     * @return array{panes: float, producciones: int}
     */
    public static function producirTurno(User $user, array $d): array
    {
        $panes = collect($d['panes'])->map(fn ($n) => round((float) $n, 2))->filter(fn ($n) => $n > 0);
        if ($panes->isEmpty()) {
            throw new \RuntimeException('Escribe cuántos panes salieron.');
        }

        return DB::transaction(function () use ($user, $d, $panes) {
            foreach ($panes as $id => $cantidad) {
                self::producir($user, (int) $id, ['fecha' => $d['fecha'], 'turno' => $d['turno'], 'producido' => $cantidad,
                    'observacion' => $d['observacion'] ?? null, 'panaderos' => $d['panaderos'] ?? []]);
            }

            return ['panes' => (float) $panes->sum(), 'producciones' => $panes->count()];
        });
    }

    /** Pan nuevo desde Producción: el producto (categoría PANES, se vende en caja) y su receta vacía para que salga en la lista */
    public static function crearPan(User $user, string $nombre, float $precio): int
    {
        $sucursal = (int) $user->id_empresa_negocio;
        $nombre = mb_strtoupper(trim($nombre));

        return DB::transaction(function () use ($user, $sucursal, $nombre, $precio) {
            $id = (int) DB::table('productos')->where('id_empresa_negocio', $sucursal)->where('pronom', $nombre)->where('proest', 'Activo')->value('IdProducto');
            if (! $id) {
                $categoria = Categoria::firstOrCreate(['cat_nom' => 'PANES', 'id_empresa_negocio' => $sucursal], ['IdEmpresa' => $user->IdEmpresa]);
                $id = (int) Producto::create([
                    'procod' => mb_substr('P'.time().random_int(10, 99), 0, 20), 'pronom' => $nombre, 'promocion' => 0, 'umecod' => 'NIU',
                    'costo' => 0, 'propun' => $precio, 'cat_id' => $categoria->cat_id, 'stock_min' => 0, 'proest' => 'Activo',
                    'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $sucursal,
                ])->IdProducto;
            }
            if (! DB::table('pan_recetas')->where('IdProducto', $id)->exists()) {
                DB::table('pan_recetas')->insert(['IdProducto' => $id, 'rendimiento' => 1, 'tanda' => 'UNIDAD', 'id_empresa_negocio' => $sucursal,
                    'created_at' => now(), 'updated_at' => now()]);
            }

            return $id;
        });
    }

    /** Anula la producción: devuelve los insumos y saca los panes que había sumado */
    public static function anular(int $id, int $sucursal): void
    {
        DB::transaction(function () use ($id, $sucursal) {
            $p = DB::table('pan_producciones')->where('id', $id)->where('id_empresa_negocio', $sucursal)->lockForUpdate()->first();
            if (! $p || $p->estado !== 'ACTIVA') {
                throw new \RuntimeException('Esa producción ya fue anulada.');
            }
            if (DB::table('pan_produccion_panaderos')->where('produccion_id', $id)->whereNotNull('pago_id')->exists()) {
                throw new \RuntimeException('Ya se pagó a los panaderos por esta producción: anula primero ese pago.');
            }
            $descripcion = 'ANULA PRODUCCIÓN #'.$id;
            foreach (DB::table('pan_produccion_insumos')->where('produccion_id', $id)->get() as $i) {
                Kardex::registrar((int) $i->IdInsumo, (int) $p->id_almacen, (float) $i->cantidad, 'I', [
                    'cod_tip_ope' => '10', 'descripcion' => $descripcion, 'costo' => (float) $i->costo, 'IdProducto_rel' => $p->IdProducto,
                ]);
            }
            Kardex::registrar((int) $p->IdProducto, (int) $p->id_almacen, (float) $p->producido, 'E', [
                'cod_tip_ope' => '19', 'descripcion' => $descripcion, 'costo' => (float) $p->costo_unitario,
            ]);
            DB::table('pan_producciones')->where('id', $id)->update(['estado' => 'ANULADA', 'updated_at' => now()]);
        });
    }

    /**
     * Cuadre por pan de un día (o de varias fechas): producido, vendido en caja, llevado a bodegas (lo que no volvió),
     * dado de baja, lo que sobra y el stock. El reparto que se pasó a boleta ya cuenta como vendido en caja.
     *
     * @return Collection<int, object>
     */
    public static function cuadre(int $sucursal, string $desde, ?string $hasta = null): Collection
    {
        $hasta ??= $desde;
        $producido = DB::table('pan_producciones')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha', [$desde, $hasta])->where('estado', 'ACTIVA')
            ->groupBy('IdProducto')->selectRaw('IdProducto, SUM(producido) as cantidad, SUM(costo_insumos) as costo')->get()->keyBy('IdProducto');
        $reparto = PanaderiaReparto::repartido($sucursal, $desde, $hasta);
        $ids = DB::table('pan_recetas')->where('id_empresa_negocio', $sucursal)->pluck('IdProducto')->merge($producido->keys())
            ->merge(array_keys($reparto))->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $vendido = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')->whereNotIn('c.tdocod', ['07', '08'])
            ->whereBetween('c.fecha_hora', [$desde.' 00:00:00', $hasta.' 23:59:59'])->whereIn('d.IdProducto', $ids)
            ->groupBy('d.IdProducto')->selectRaw('d.IdProducto, SUM(d.cdecan * COALESCE(NULLIF(d.cpe_det_factor, 0), 1)) as cantidad, SUM(d.cdecan * d.cdepuni) as total')
            ->get()->keyBy('IdProducto');
        $baja = DB::table('mermas')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha', [$desde, $hasta])->where('estado', 'ACTIVA')->whereIn('IdProducto', $ids)
            ->groupBy('IdProducto')->selectRaw('IdProducto, SUM(cantidad_base) as cantidad, SUM(costo) as costo')->get()->keyBy('IdProducto');
        $almacen = Kardex::almacenPredeterminado($sucursal);
        $stock = DB::table('producto_stock')->where('id_almacen', $almacen?->id_almacen)->whereIn('IdProducto', $ids)->pluck('stock', 'IdProducto');

        return DB::table('productos')->whereIn('IdProducto', $ids)->orderBy('pronom')->get(['IdProducto', 'pronom'])
            ->map(function ($p) use ($producido, $vendido, $baja, $reparto, $stock) {
                $id = $p->IdProducto;
                $p->producido = (float) ($producido[$id]->cantidad ?? 0);
                $p->costo = (float) ($producido[$id]->costo ?? 0);
                $p->vendido = (float) ($vendido[$id]->cantidad ?? 0);
                $p->venta = (float) ($vendido[$id]->total ?? 0);
                $p->baja = (float) ($baja[$id]->cantidad ?? 0);
                $p->costo_baja = (float) ($baja[$id]->costo ?? 0);
                $p->reparto = (float) ($reparto[$id]['cantidad'] ?? 0);
                $p->venta_reparto = (float) ($reparto[$id]['importe'] ?? 0);
                $p->sobra = round($p->producido - $p->vendido - $p->reparto - $p->baja, 2);
                $p->stock = (float) ($stock[$id] ?? 0);

                return $p;
            })
            ->filter(fn ($p) => $p->producido > 0 || $p->vendido > 0 || $p->reparto > 0 || $p->baja > 0)->values();
    }

    /**
     * Cuánto hacer: lo que salió (caja y reparto) los mismos días de la semana de las últimas 4 semanas, en promedio,
     * redondeado a la decena de arriba. Los encargos y pedidos fijos ya están dentro de lo que salió.
     *
     * @return Collection<int, array{id: int, nombre: string, panes: float, stock: float}>
     */
    public static function sugerencia(int $sucursal, string $fecha): Collection
    {
        $recetas = self::recetas($sucursal);
        if ($recetas->isEmpty()) {
            return collect();
        }
        $fechas = collect(range(1, 4))->map(fn ($s) => Carbon::parse($fecha)->subWeeks($s)->toDateString());
        $salio = [];
        foreach ($fechas as $f) {
            foreach (self::cuadre($sucursal, $f) as $p) {
                $salio[$p->IdProducto] = ($salio[$p->IdProducto] ?? 0) + $p->vendido + $p->reparto;
            }
        }
        $stock = DB::table('producto_stock')->where('id_almacen', Kardex::almacenPredeterminado($sucursal)?->id_almacen)
            ->whereIn('IdProducto', $recetas->pluck('IdProducto'))->pluck('stock', 'IdProducto');

        return $recetas->map(function ($r) use ($salio, $stock) {
            $panes = ceil(($salio[$r->IdProducto] ?? 0) / 4 / 10) * 10;

            return ['id' => (int) $r->IdProducto, 'nombre' => $r->pronom, 'panes' => (float) $panes, 'stock' => (float) ($stock[$r->IdProducto] ?? 0)];
        })->filter(fn ($s) => $s['panes'] > 0)->sortByDesc('panes')->values();
    }

    /**
     * Reporte de un rango: por pan, por día y por turno, con lo pagado a panaderos y lo vendido a bodegas.
     *
     * @return array<string, mixed>
     */
    public static function reporte(int $sucursal, string $desde, string $hasta): array
    {
        $panes = self::cuadre($sucursal, $desde, $hasta);
        $dias = DB::table('pan_producciones')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha', [$desde, $hasta])->where('estado', 'ACTIVA')
            ->groupBy('fecha')->orderBy('fecha')->selectRaw('fecha, SUM(producido) as producido, SUM(costo_insumos) as costo')->get();
        $turnos = DB::table('pan_producciones')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha', [$desde, $hasta])->where('estado', 'ACTIVA')
            ->groupBy('turno')->selectRaw('turno, SUM(producido) as producido, SUM(costo_insumos) as costo')->get();
        $pagos = DB::table('pan_pagos as g')->join('pan_panaderos as p', 'p.id', '=', 'g.panadero_id')->where('g.id_empresa_negocio', $sucursal)
            ->where('g.estado', 'ACTIVO')->whereBetween('g.fecha', [$desde, $hasta])
            ->groupBy('p.id', 'p.nombre')->selectRaw('p.nombre, SUM(g.total) as total, COUNT(*) as pagos')->orderByDesc('total')->get();
        $adelantos = (float) DB::table('pan_panadero_movimientos')->where('id_empresa_negocio', $sucursal)->where('estado', 'ACTIVO')
            ->where('tipo', 'ADELANTO')->whereNull('pago_id')->whereBetween('fecha', [$desde, $hasta])->sum('monto');
        $bodegas = DB::table('pan_repartos as r')->join('cliente as c', 'c.clicod', '=', 'r.clicod')->where('r.id_empresa_negocio', $sucursal)
            ->where('r.estado', 'LIQUIDADO')->whereBetween('r.fecha', [$desde, $hasta])
            ->groupBy('c.clicod', 'c.clinom')->selectRaw('c.clinom, COUNT(*) as repartos, SUM(r.importe) as importe')->orderByDesc('importe')->limit(15)->get();
        $ventas = round($panes->sum('venta') + $panes->sum('venta_reparto'), 2);
        $costo = round($panes->sum('costo'), 2);
        $panaderos = round($pagos->sum('total') + $adelantos, 2);

        return [
            'panes' => $panes, 'dias' => $dias, 'turnos' => $turnos, 'pagos' => $pagos, 'bodegas' => $bodegas,
            'totales' => [
                'producido' => $panes->sum('producido'), 'vendido' => $panes->sum('vendido'), 'reparto' => $panes->sum('reparto'),
                'baja' => $panes->sum('baja'), 'costo_baja' => round($panes->sum('costo_baja'), 2),
                'ventas' => $ventas, 'costo' => $costo, 'panaderos' => $panaderos, 'ganancia' => round($ventas - $costo - $panaderos, 2),
                'merma' => $panes->sum('producido') > 0 ? round($panes->sum('baja') / $panes->sum('producido') * 100, 1) : 0,
            ],
        ];
    }
}

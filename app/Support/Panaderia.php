<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Panadería: el pan se hace por bolsa (o tanda). La receta dice qué lleva una bolsa y cuántos panes salen;
 * de ahí sale el costo por pan. Producir saca los insumos del almacén (operación 10 de SUNAT) y suma los panes
 * (operación 19). El cuadre compara lo producido con lo vendido y lo dado de baja.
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
     * Panes con receta de la sucursal, con costo por bolsa y por pan.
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
                $r->ume_equivalente, (float) $r->factor_equivalente) * (float) $r->costo), 2));

        return $recetas->map(function ($r) use ($costos) {
            $r->rendimiento = (float) $r->rendimiento;
            $r->costo_tanda = (float) ($costos[$r->id] ?? 0);
            $r->costo_pan = $r->rendimiento > 0 ? round($r->costo_tanda / $r->rendimiento, 4) : 0.0;
            $r->precio = (float) $r->propun;
            $r->ganancia = $r->precio > 0 ? round(($r->precio - $r->costo_pan) / $r->precio * 100, 1) : null;

            return $r;
        });
    }

    /**
     * Registra la producción: saca los insumos de las bolsas usadas y suma los panes que salieron.
     *
     * @param  array{fecha: string, turno: string, tandas: float, producido: ?float, observacion: ?string, panaderos?: array<int, int>}  $d
     */
    public static function producir(User $user, int $idProducto, array $d): int
    {
        $sucursal = (int) $user->id_empresa_negocio;
        $receta = DB::table('pan_recetas')->where('IdProducto', $idProducto)->where('id_empresa_negocio', $sucursal)->first();
        if (! $receta) {
            throw new \RuntimeException('Ese pan no tiene receta.');
        }
        $insumos = self::insumos($receta->id);
        if ($insumos->isEmpty()) {
            throw new \RuntimeException('La receta no tiene insumos.');
        }
        $tandas = (float) $d['tandas'];
        $esperado = round($tandas * (float) $receta->rendimiento, 2);
        $producido = round((float) ($d['producido'] ?? $esperado), 2);
        if ($tandas <= 0 || $producido <= 0) {
            throw new \RuntimeException('Escribe cuántas bolsas y cuántos panes salieron.');
        }

        return DB::transaction(function () use ($user, $sucursal, $idProducto, $d, $insumos, $tandas, $esperado, $producido) {
            $almacen = Kardex::almacenPredeterminado($sucursal);
            if (! $almacen) {
                throw new \RuntimeException('La sucursal no tiene almacén.');
            }
            $costoInsumos = round($insumos->sum('costo') * $tandas, 2);
            $costoUnitario = round($costoInsumos / $producido, 4);
            $nombre = DB::table('productos')->where('IdProducto', $idProducto)->value('pronom');

            $id = DB::table('pan_producciones')->insertGetId([
                'fecha' => $d['fecha'], 'turno' => $d['turno'], 'IdProducto' => $idProducto, 'tandas' => $tandas, 'esperado' => $esperado,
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
     * Cuadre del día por pan: producido, vendido en caja, llevado a bodegas (lo que no volvió), dado de baja, lo que sobra y el stock.
     *
     * @return Collection<int, object>
     */
    public static function cuadre(int $sucursal, string $fecha): Collection
    {
        $producido = DB::table('pan_producciones')->where('id_empresa_negocio', $sucursal)->where('fecha', $fecha)->where('estado', 'ACTIVA')
            ->groupBy('IdProducto')->selectRaw('IdProducto, SUM(producido) as cantidad, SUM(costo_insumos) as costo')->get()->keyBy('IdProducto');
        $ids = DB::table('pan_recetas')->where('id_empresa_negocio', $sucursal)->pluck('IdProducto')->merge($producido->keys())
            ->merge(array_keys(PanaderiaReparto::repartidoDelDia($sucursal, $fecha)))->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $vendido = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')->whereNotIn('c.tdocod', ['07', '08'])
            ->whereBetween('c.fecha_hora', [$fecha.' 00:00:00', $fecha.' 23:59:59'])->whereIn('d.IdProducto', $ids)
            ->groupBy('d.IdProducto')->selectRaw('d.IdProducto, SUM(d.cdecan * COALESCE(NULLIF(d.cpe_det_factor, 0), 1)) as cantidad, SUM(d.cdecan * d.cdepuni) as total')
            ->get()->keyBy('IdProducto');
        $baja = DB::table('mermas')->where('id_empresa_negocio', $sucursal)->where('fecha', $fecha)->where('estado', 'ACTIVA')->whereIn('IdProducto', $ids)
            ->groupBy('IdProducto')->selectRaw('IdProducto, SUM(cantidad_base) as cantidad')->pluck('cantidad', 'IdProducto');
        $reparto = PanaderiaReparto::repartidoDelDia($sucursal, $fecha);
        $almacen = Kardex::almacenPredeterminado($sucursal);
        $stock = DB::table('producto_stock')->where('id_almacen', $almacen?->id_almacen)->whereIn('IdProducto', $ids)->pluck('stock', 'IdProducto');

        return DB::table('productos')->whereIn('IdProducto', $ids)->orderBy('pronom')->get(['IdProducto', 'pronom'])
            ->map(function ($p) use ($producido, $vendido, $baja, $reparto, $stock) {
                $p->producido = (float) ($producido[$p->IdProducto]->cantidad ?? 0);
                $p->costo = (float) ($producido[$p->IdProducto]->costo ?? 0);
                $p->vendido = (float) ($vendido[$p->IdProducto]->cantidad ?? 0);
                $p->venta = (float) ($vendido[$p->IdProducto]->total ?? 0);
                $p->baja = (float) ($baja[$p->IdProducto] ?? 0);
                $p->reparto = $reparto[$p->IdProducto] ?? 0.0;
                $p->sobra = round($p->producido - $p->vendido - $p->reparto - $p->baja, 2);
                $p->stock = (float) ($stock[$p->IdProducto] ?? 0);

                return $p;
            })
            ->filter(fn ($p) => $p->producido > 0 || $p->vendido > 0 || $p->reparto > 0 || $p->baja > 0)->values();
    }
}

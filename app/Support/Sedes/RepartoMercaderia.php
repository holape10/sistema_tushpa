<?php

namespace App\Support\Sedes;

use App\Models\User;
use App\Support\Compras;
use App\Support\Kardex;
use App\Support\Requerimientos;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reparto de mercadería entre sedes: lo que sobra (o está parado) en una sede y se acaba en otra. Sugiere cuánto
 * mandar y crea el envío con "Enviar a otra sede" (Requerimientos::enviarASede), el mismo de siempre: sale del almacén
 * de origen y entra al de destino cuando lo reciben.
 *
 * Todo se mide en el almacén principal de cada sede, que es de donde sale y adonde llega el envío.
 */
class RepartoMercaderia
{
    /** Días de venta que se miran para saber cuánto vende cada sede */
    public const DIAS_VENTA = 30;

    /** Con stock para más de tantos días, sobra */
    public const SOBRA_DIAS = 60;

    /** Con stock para menos de tantos días, se está acabando */
    public const FALTA_DIAS = 7;

    /** Lo que se deja en el origen (días de su venta) y lo que se busca cubrir en el destino */
    public const QUEDA_DIAS = 30;

    public const CUBRIR_DIAS = 21;

    /**
     * @return Collection<int, array<string, mixed>> las sugerencias, de más plata movida a menos
     */
    public static function sugerencias(string $ruc): Collection
    {
        $sedes = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->whereNull('estado')->orWhere('estado', 'Activo'))
            ->orderBy('id_empresa_negocio')->get(['id_empresa_negocio', 'nombre_comercial']);
        if ($sedes->count() < 2) {
            return collect();
        }

        // Cada producto con stock, agrupado con sus iguales de las otras sedes (por código; si no, por nombre)
        $grupos = [];
        $porCodigo = [];
        foreach ($sedes as $s) {
            $almacen = Kardex::almacenPredeterminado((int) $s->id_empresa_negocio);
            if (! $almacen) {
                continue;
            }
            foreach (self::productos((int) $s->id_empresa_negocio, (int) $almacen->id_almacen) as $p) {
                // Solo se juntan los que van en la misma unidad: 5 cajas no son 5 unidades
                $unidad = '|'.($p->umecod ?: 'NIU');
                $codigo = trim((string) $p->procod) !== '' ? mb_strtoupper(trim((string) $p->procod)).$unidad : '';
                $nombre = mb_strtoupper(trim((string) $p->pronom)).$unidad;
                $clave = ($codigo !== '' ? ($porCodigo[$codigo] ?? null) : null) ?? 'N:'.$nombre;
                if ($codigo !== '') {
                    $porCodigo[$codigo] ??= $clave;
                }
                $p->sede = (int) $s->id_empresa_negocio;
                $p->sede_nombre = (string) $s->nombre_comercial;
                $p->almacen = (int) $almacen->id_almacen;
                $p->por_dia = round((float) $p->vendido / self::DIAS_VENTA, 4);
                $p->cobertura = $p->por_dia > 0 ? round((float) $p->stock / $p->por_dia, 1) : null;
                $grupos[$clave][$p->sede] ??= $p;
            }
        }

        $sugerencias = collect();
        foreach ($grupos as $iguales) {
            if (count($iguales) < 2) {
                continue;
            }
            $sobran = collect($iguales)->filter(fn ($p) => $p->stock > 0 && ($p->cobertura === null || $p->cobertura > self::SOBRA_DIAS));
            $faltan = collect($iguales)->filter(fn ($p) => $p->por_dia > 0 && ($p->cobertura ?? 0) < self::FALTA_DIAS)
                ->sortBy('cobertura');
            foreach ($faltan as $destino) {
                $necesita = $destino->por_dia * self::CUBRIR_DIAS - max(0, (float) $destino->stock);
                foreach ($sobran->sortByDesc(fn ($p) => $p->stock - $p->por_dia * self::QUEDA_DIAS) as $origen) {
                    $libre = (float) $origen->stock - $origen->por_dia * self::QUEDA_DIAS;
                    $cantidad = self::redondear(min($libre, $necesita), (string) $origen->umecod);
                    if ($cantidad <= 0 || $necesita <= 0) {
                        continue;
                    }
                    $origen->stock -= $cantidad;
                    $necesita -= $cantidad;
                    $sugerencias->push([
                        'clave' => $origen->IdProducto.'-'.$destino->sede,
                        'producto' => $origen->pronom, 'umecod' => $origen->umecod, 'IdProducto' => (int) $origen->IdProducto,
                        'origen' => $origen->sede, 'origen_nombre' => $origen->sede_nombre, 'origen_stock' => round((float) $origen->stock + $cantidad, 2),
                        'origen_dias' => $origen->cobertura, 'origen_parado' => $origen->por_dia <= 0,
                        'destino' => $destino->sede, 'destino_nombre' => $destino->sede_nombre, 'destino_stock' => round((float) $destino->stock, 2),
                        'destino_dias' => $destino->cobertura, 'destino_por_dia' => round($destino->por_dia, 2),
                        'cantidad' => $cantidad, 'valor' => round($cantidad * max(0, (float) $origen->costo), 2),
                    ]);
                }
            }
        }

        return $sugerencias->sortByDesc('valor')->values();
    }

    /** Productos con stock o con ventas de la sede, con su stock en el almacén principal y lo vendido en los últimos días */
    private static function productos(int $sede, int $almacen): Collection
    {
        $vendido = DB::table('movimientos_productos')->where('id_empresa_negocio', $sede)->where('mov_tip', 'E')
            ->whereNotNull('IdCpe_cabecera')->where('fecha_mov', '>=', now()->subDays(self::DIAS_VENTA)->toDateString())
            ->groupBy('IdProducto')->select('IdProducto', DB::raw('SUM(cantidad) as vendido'));

        return DB::table('productos as p')
            ->leftJoin('producto_stock as s', fn ($j) => $j->on('s.IdProducto', '=', 'p.IdProducto')->where('s.id_almacen', $almacen))
            ->leftJoinSub($vendido, 'v', 'v.IdProducto', '=', 'p.IdProducto')
            ->where('p.id_empresa_negocio', $sede)->where('p.proest', 'Activo')->whereIn('p.promocion', Compras::TIPOS_CON_STOCK)
            ->where(fn ($q) => $q->where('s.stock', '>', 0)->orWhere('v.vendido', '>', 0))
            // Con números de serie hay que elegir cuáles van: esos se mandan desde "Enviar a otra sede"
            ->whereNotExists(fn ($q) => $q->from('producto_series as ps')->whereColumn('ps.IdProducto', 'p.IdProducto')
                ->where('ps.estado', 'DISPONIBLE')->where('p.control_serie', 1))
            ->get(['p.IdProducto', 'p.procod', 'p.pronom', 'p.umecod', 'p.costo', DB::raw('COALESCE(s.stock, 0) as stock'), DB::raw('COALESCE(v.vendido, 0) as vendido')])
            ->each(function ($p) {
                $p->stock = (float) $p->stock;
                $p->vendido = (float) $p->vendido;
            });
    }

    /** Por unidades se manda entero; por peso o volumen, con dos decimales */
    private static function redondear(float $cantidad, string $umecod): float
    {
        return in_array($umecod, ['NIU', 'ZZ', 'BX', 'PK', 'DZN', 'BO', 'CA', 'BG'], true) ? floor($cantidad) : floor($cantidad * 100) / 100;
    }

    /**
     * Crea los envíos elegidos: uno por cada par de sedes (origen → destino), desde el almacén principal del origen.
     *
     * @param  list<array{IdProducto: int, destino: int, cantidad: float}>  $lineas
     * @return list<int> los requerimientos creados
     */
    public static function enviar(User $user, array $lineas): array
    {
        $sedes = DB::table('empresa_negocios')->where('IdEmpresa', $user->IdEmpresa)->pluck('id_empresa_negocio')->map(fn ($id) => (int) $id)->all();
        $productos = DB::table('productos')->whereIn('IdProducto', collect($lineas)->pluck('IdProducto'))->whereIn('id_empresa_negocio', $sedes)
            ->pluck('id_empresa_negocio', 'IdProducto');
        $pares = [];
        foreach ($lineas as $l) {
            $origen = (int) ($productos[(int) $l['IdProducto']] ?? 0);
            if (! $origen || ! in_array((int) $l['destino'], $sedes, true) || $origen === (int) $l['destino'] || (float) $l['cantidad'] <= 0) {
                throw new \RuntimeException('Hay una línea que no es de tu empresa.');
            }
            $pares[$origen.'-'.(int) $l['destino']][] = ['id' => (int) $l['IdProducto'], 'cantidad' => (float) $l['cantidad']];
        }

        return DB::transaction(function () use ($user, $pares) {
            $creados = [];
            foreach ($pares as $par => $items) {
                [$origen, $destino] = array_map('intval', explode('-', $par));
                $almacen = Kardex::almacenPredeterminado($origen);
                if (! $almacen) {
                    throw new \RuntimeException('Una de las sedes no tiene almacén.');
                }
                // El envío sale a nombre de la sede de origen (el administrador manda desde la torre, no desde su sede)
                $comoOrigen = clone $user;
                $comoOrigen->id_empresa_negocio = $origen;
                $creados[] = Requerimientos::enviarASede($comoOrigen, $destino, (int) $almacen->id_almacen, $items, 'Reparto entre sedes');
            }

            return $creados;
        });
    }
}

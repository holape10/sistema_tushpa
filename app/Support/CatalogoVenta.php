<?php

namespace App\Support;

use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Productos tal como los ven las cajas (Punto Venta, PV Farmacia, PV Móvil y proformas):
 * precio vigente (con precio dinámico), presentaciones, stock del almacén predeterminado, lotes e imagen.
 */
class CatalogoVenta
{
    /**
     * En una sucursal que vende solo con stock no salen los productos sin stock (los platos y combos sí: no llevan stock propio);
     * por código exacto sí llega, para que la caja diga que no hay en vez de "no existe".
     *
     * Con $codigo busca el código exacto: código interno, código de barras del producto o de una presentación
     * (en ese caso la presentación llega preseleccionada). Con $q busca por nombre o código.
     */
    public static function buscar(User $user, string $codigo, string $q): array
    {
        $sucursal = $user->id_empresa_negocio;
        $almacenId = self::almacen($sucursal);

        $presentacion = null;
        if ($codigo !== '') {
            $presentacion = DB::table('producto_presentacion as pp')->join('productos as p', 'p.IdProducto', '=', 'pp.IdProducto')
                ->where('p.id_empresa_negocio', $sucursal)->where('pp.estado', 1)->where('pp.codigo_barra', $codigo)
                ->first(['pp.id_presentacion', 'pp.IdProducto']);
        }

        $productos = self::consulta($sucursal, $almacenId)
            ->when($codigo !== '', fn ($w) => $w->where(fn ($x) => $x->where('productos.procod', $codigo)
                ->orWhere('productos.codigo_barra', $codigo)
                ->when($presentacion, fn ($y) => $y->orWhere('productos.IdProducto', $presentacion->IdProducto))))
            ->when($codigo === '', function ($w) use ($q, $sucursal) {
                self::soloConStock($w, (int) $sucursal);
                // Cada palabra debe aparecer en el nombre (sirve para la voz: "inca kola 500")
                // Botica: también por principio activo ("paracetamol" trae todas las marcas que lo tienen)
                $botica = Farmacia::disponible();
                foreach (preg_split('/\s+/', $q) as $palabra) {
                    $w->where(fn ($x) => $x->where('productos.pronom', 'like', '%'.$palabra.'%')
                        ->orWhere('productos.procod', 'like', $palabra.'%')
                        ->orWhere('productos.codigo_barra', $palabra)
                        ->when($botica, fn ($y) => $y->orWhereIn('productos.principio_activo_id', DB::table('farmacia_listas')
                            ->where('tipo', 'PRINCIPIO')->where('nombre', 'like', '%'.$palabra.'%')->select('id'))));
                }
                $w->orderByRaw('productos.procod = ? DESC, productos.pronom LIKE ? DESC', [$q, $q.'%']);
            })
            ->orderBy('productos.pronom')
            ->limit($codigo !== '' ? 1 : 20)
            ->get();

        // Etiqueta de la balanza etiquetadora (2 + PLU + peso o precio): solo si el código no es de ningún producto
        if ($codigo !== '' && $productos->isEmpty() && ($cfg = EtiquetaBalanza::configuracion((int) $sucursal)) && ($etiqueta = EtiquetaBalanza::leer($codigo, $cfg))) {
            $codigos = EtiquetaBalanza::codigosDelPlu($etiqueta['plu']);
            $producto = self::consulta($sucursal, $almacenId)
                ->where(fn ($w) => $w->whereIn('productos.procod', $codigos)->orWhereIn('productos.codigo_barra', $codigos))->limit(1)->get();
            $lista = self::formatear($producto, $almacenId);
            if ($lista) {
                $lista[0]['etiqueta'] = $etiqueta;
            }

            return $lista;
        }

        return self::formatear($productos, $almacenId, $presentacion ? (int) $presentacion->id_presentacion : null, $presentacion ? (int) $presentacion->IdProducto : null);
    }

    /** Los mismos datos para una lista de productos (al abrir una proforma en la caja) */
    public static function porIds(User $user, array $ids): Collection
    {
        $almacenId = self::almacen($user->id_empresa_negocio);
        $productos = self::consulta($user->id_empresa_negocio, $almacenId)->whereIn('productos.IdProducto', $ids ?: [0])->get();

        return collect(self::formatear($productos, $almacenId))->keyBy('id');
    }

    /**
     * Los productos que más se mueven en la sucursal (en cuántas ventas de los últimos 30 días aparecen), listos para
     * los botones rápidos del Punto Venta. Se calcula una vez por hora (no recarga cada vez que se abre la caja).
     *
     * @return list<array<string, mixed>>
     */
    public static function masVendidos(User $user, int $cuantos = 9): array
    {
        $sucursal = (int) $user->id_empresa_negocio;
        $ids = Cache::remember('pv-mas-vendidos:'.DB::connection()->getDatabaseName().':'.$sucursal, now()->addHour(), fn () => DB::table('cpe_detalle as d')
            ->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->join('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')->whereIn('c.tdocod', ['01', '03', '12', '13'])
            ->where('c.ccafem', '>=', now()->subDays(30)->toDateString())
            ->where('p.proest', 'Activo')->whereNotIn('p.promocion', Producto::NO_VENDIBLES)
            ->groupBy('d.IdProducto')->orderByRaw('COUNT(DISTINCT d.IdCpe_cabecera) DESC')->limit($cuantos)
            ->pluck('d.IdProducto')->map(fn ($id) => (int) $id)->all());
        if (! $ids) {
            return [];
        }
        $productos = self::porIds($user, $ids);
        if (ControlStock::nivel($sucursal) !== 'libre') {
            $productos = $productos->reject(fn ($p) => $p['stock'] !== null && $p['stock'] <= 0);
        }

        // En el orden de más a menos vendido (los que ya no existen o se desactivaron no salen)
        return collect($ids)->map(fn ($id) => $productos[$id] ?? null)->filter()->values()->all();
    }

    /** Deja fuera los productos sin stock si la sucursal vende solo con stock */
    private static function soloConStock($consulta, int $sucursal): void
    {
        if (ControlStock::nivel($sucursal) !== 'libre') {
            $consulta->where(fn ($w) => $w->where('productos.promocion', '<>', 0)->orWhere('producto_stock.stock', '>', 0));
        }
    }

    /** El stock que se muestra al vender es el del almacén de esta caja (o el predeterminado) */
    private static function almacen($sucursal): ?int
    {
        return Kardex::almacenDeVenta((int) $sucursal)?->id_almacen;
    }

    private static function consulta($sucursal, ?int $almacenId)
    {
        return Producto::leftJoin('producto_stock', function ($join) use ($almacenId) {
            $join->on('productos.IdProducto', '=', 'producto_stock.IdProducto')
                ->where('producto_stock.id_almacen', $almacenId);
        })
            ->where('productos.id_empresa_negocio', $sucursal)
            ->where('productos.proest', 'Activo')
            ->whereNotIn('productos.promocion', Producto::NO_VENDIBLES) // los insumos no se venden
            ->select(['productos.IdProducto', 'productos.procod', 'productos.codigo_barra', 'productos.pronom', 'productos.propun',
                'productos.umecod', 'productos.promocion', 'productos.control_lote', 'productos.control_serie', 'productos.garantia_meses',
                'productos.imagenproducto', 'productos.precio2', 'productos.precio3', 'producto_stock.stock',
                ...(Schema::hasColumn('productos', 'mayor_desde') ? ['productos.mayor_desde'] : []),
                ...(Farmacia::disponible() ? ['productos.principio_activo_id', 'productos.laboratorio_id', 'productos.concentracion'] : [])]);
    }

    /** @return array<int, array{nombre: string, precio: float}> */
    public static function preciosExtra(object $p): array
    {
        $precios = [];
        foreach (['precio2' => 'Precio x Mayor', 'precio3' => 'Precio Especial'] as $campo => $nombre) {
            if ((float) ($p->$campo ?? 0) > 0) {
                $precios[] = ['nombre' => $nombre, 'precio' => round((float) $p->$campo, 2)];
            }
        }

        return $precios;
    }

    private static function formatear(Collection $productos, ?int $almacenId, ?int $presentacionElegida = null, ?int $deProducto = null): array
    {
        $precios = Precios::vigentes($productos);
        $presentaciones = Precios::presentaciones($productos->pluck('IdProducto'));
        $unidades = UnidadMedida::pluck('umenom', 'umecod');

        // Lotes con stock (farmacia), en el orden en que saldrán: primero el que vence antes
        $hoy = now()->toDateString();
        $lotes = DB::table('producto_lote')->whereIn('IdProducto', $productos->pluck('IdProducto'))
            ->where('id_almacen', $almacenId)->where('stock', '>', 0)->get()->groupBy('IdProducto');

        // Electrodomésticos: series disponibles para elegir al vender
        $series = Series::disponibles($productos->where('control_serie', true)->pluck('IdProducto')->all());

        // Botica: principio activo y laboratorio (para buscar las alternativas con el mismo principio)
        $botica = Farmacia::nombres($productos->pluck('principio_activo_id')->merge($productos->pluck('laboratorio_id')));

        return $productos->map(function ($p) use ($precios, $presentaciones, $unidades, $lotes, $hoy, $presentacionElegida, $deProducto, $series, $botica) {
            $suyos = Lotes::ordenar($lotes[$p->IdProducto] ?? collect());
            $stock = (int) $p->promocion === 0 ? (float) ($p->stock ?? 0) : null;
            $precio = $precios[$p->IdProducto] ?? (float) $p->propun;

            return [
                'id' => $p->IdProducto,
                'codigo' => $p->procod,
                'codigo_barra' => $p->codigo_barra,
                'nombre' => $p->pronom,
                'precio' => $precio,
                'precio_normal' => (float) $p->propun,
                'dinamico' => abs($precio - (float) $p->propun) > 0.001,
                'umecod' => $p->umecod,
                'unidad' => $unidades[$p->umecod] ?? $p->umecod,
                'imagen' => $p->imagenproducto ? asset($p->imagenproducto) : null,
                'presentaciones' => $presentaciones[$p->IdProducto] ?? [],
                // Precio 2 y 3 (por mayor, especial…): la caja elige con cuál cobrar la unidad base
                'precios' => self::preciosExtra($p),
                // Lista de precios del cliente (Por mayor / Especial): la caja los aplica sola
                'precio2' => (float) $p->precio2 > 0 ? round((float) $p->precio2, 2) : null,
                'precio3' => (float) $p->precio3 > 0 ? round((float) $p->precio3, 2) : null,
                // Precio x Mayor automático: desde esa cantidad (unidad base) la caja lo cobra sola
                'mayor' => (float) ($p->mayor_desde ?? 0) > 0 && (float) $p->precio2 > 0 ? ['desde' => (float) $p->mayor_desde, 'precio' => round((float) $p->precio2, 2)] : null,
                // Código de barras de una presentación: la caja la agrega ya elegida
                'presentacion' => $deProducto === (int) $p->IdProducto ? $presentacionElegida : null,
                // Preparados y combos no llevan stock propio
                'stock' => $stock,
                'control_lote' => (bool) $p->control_lote,
                'lotes' => $suyos->map(fn ($l) => [
                    'lote' => $l->lote, 'vence' => $l->vencimiento, 'stock' => (float) $l->stock,
                    'dias' => $l->vencimiento ? (int) now()->startOfDay()->diffInDays($l->vencimiento, false) : null,
                    'vencido' => $l->vencimiento && $l->vencimiento < $hoy,
                ])->values(),
                'sin_lote' => $stock !== null ? max(0, round($stock - $suyos->sum('stock'), 3)) : 0,
                'control_serie' => (bool) $p->control_serie,
                'garantia' => (int) $p->garantia_meses,
                'series' => $p->control_serie ? ($series[$p->IdProducto] ?? collect())->all() : [],
                'principio' => $botica[$p->principio_activo_id ?? 0] ?? null,
                'laboratorio' => $botica[$p->laboratorio_id ?? 0] ?? null,
                'concentracion' => $p->concentracion ?? null,
            ];
        })->values()->all();
    }
}

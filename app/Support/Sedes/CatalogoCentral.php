<?php

namespace App\Support\Sedes;

use App\Models\Producto;
use App\Models\User;
use App\Support\Bitacora;
use App\Support\Buscar;
use App\Support\ImagenProducto;
use App\Support\Recetas;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo central: cada sede sigue teniendo sus propios productos (así funciona todo lo demás), pero desde aquí se
 * crea o cambia un producto una vez y se copia a las otras sedes: nombre, categoría, foto, receta y, si se quiere,
 * el precio. El mismo producto en otra sede se reconoce por su código; si no, por su nombre.
 * También se ven y cambian los precios de todas las sedes juntos, y se programan cambios de precio o promociones.
 */
class CatalogoCentral
{
    /** Columnas que son del producto y no de la sede (el precio va aparte) */
    private const COMUNES = ['codigo_barra', 'pronom', 'descripcion', 'umecod', 'ume_equivalente', 'factor_equivalente', 'promocion', 'minutos', 'debe', 'haber',
        'lleva_entrada', 'en_trio', 'trio_cantidad', 'controla_porciones', 'control_lote', 'control_serie', 'garantia_meses', 'es_combustible', 'unspsc',
        'tipo_existencia', 'icbper', 'principio_activo_id', 'laboratorio_id', 'tipo_medicamento_id', 'concentracion', 'registro_sanitario', 'codigo_digemid'];

    public const PRECIOS = ['propun', 'precio2', 'precio3', 'mayor_desde'];

    /** Combos (llevan productos de su sede) y tipos internos no se copian */
    public const SIN_COPIA = [6, 8];

    public const LIMITE = 200;

    /** @return Collection<int, object> las sedes activas de la empresa */
    public static function sedes(string $ruc): Collection
    {
        return DB::table('empresa_negocios')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->whereNull('estado')->orWhere('estado', 'Activo'))
            ->orderBy('id_empresa_negocio')->get(['id_empresa_negocio', 'nombre_comercial']);
    }

    /**
     * Los productos de una sede con su precio en cada una de las otras (null = no lo tiene).
     *
     * @return Collection<int, object>
     */
    public static function tabla(string $ruc, int $origen, string $buscar = '', ?int $categoria = null): Collection
    {
        $productos = DB::table('productos as p')->leftJoin('categorias as c', 'c.cat_id', '=', 'p.cat_id')
            ->where('p.id_empresa_negocio', $origen)->where('p.proest', 'Activo')->whereNotIn('p.promocion', self::SIN_COPIA)
            ->when($categoria, fn ($q) => $q->where('p.cat_id', $categoria))
            ->tap(fn ($q) => Buscar::palabras($q, $buscar, ['p.pronom'], ['p.procod', 'p.codigo_barra']))
            ->orderBy('c.cat_nom')->orderBy('p.pronom')->limit(self::LIMITE)
            ->get(['p.IdProducto', 'p.procod', 'p.pronom', 'p.propun', 'p.imagenproducto', 'p.promocion', 'c.cat_nom']);
        $otras = self::sedes($ruc)->pluck('id_empresa_negocio')->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === $origen);
        $pares = [];
        foreach ($otras as $sede) {
            $pares[$sede] = self::emparejar($sede, $productos);
        }

        return $productos->each(function ($p) use ($otras, $pares) {
            $p->en = [];
            foreach ($otras as $sede) {
                $par = $pares[$sede][$p->IdProducto] ?? null;
                $p->en[$sede] = $par ? ['id' => (int) $par->IdProducto, 'precio' => (float) $par->propun] : null;
            }
        });
    }

    /**
     * El producto equivalente en otra sede: por código; si no, por nombre.
     *
     * @return array<int, object> IdProducto de origen => fila del producto en la otra sede
     */
    public static function emparejar(int $sede, Collection $productos): array
    {
        $catalogo = DB::table('productos')->where('id_empresa_negocio', $sede)->whereNotIn('promocion', self::SIN_COPIA)
            ->get(['IdProducto', 'procod', 'pronom', 'propun', 'imagenproducto', 'proest']);
        $porCodigo = $catalogo->filter(fn ($p) => trim((string) $p->procod) !== '')->keyBy(fn ($p) => mb_strtoupper(trim($p->procod)));
        $porNombre = $catalogo->keyBy(fn ($p) => mb_strtoupper(trim($p->pronom)));
        $pares = [];
        foreach ($productos as $p) {
            $codigo = mb_strtoupper(trim((string) $p->procod));
            $par = ($codigo !== '' ? $porCodigo->get($codigo) : null) ?? $porNombre->get(mb_strtoupper(trim($p->pronom)));
            if ($par) {
                $pares[$p->IdProducto] = $par;
            }
        }

        return $pares;
    }

    /**
     * Copia los productos elegidos a las sedes elegidas: los crea donde no están y los actualiza donde ya están.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $destinos
     * @return array{creados: int, actualizados: int}
     */
    public static function copiar(User $user, int $origen, array $ids, array $destinos, bool $conPrecio): array
    {
        $validas = self::sedes((string) $user->IdEmpresa)->pluck('id_empresa_negocio')->map(fn ($id) => (int) $id)->all();
        if (! in_array($origen, $validas, true)) {
            throw new \RuntimeException('Esa sede no es de tu empresa.');
        }
        $destinos = array_values(array_diff(array_intersect(array_map('intval', $destinos), $validas), [$origen]));
        if (! $destinos) {
            throw new \RuntimeException('Elige al menos una sede de destino.');
        }
        $productos = Producto::where('id_empresa_negocio', $origen)->whereNotIn('promocion', self::SIN_COPIA)->whereIn('IdProducto', $ids)->get();
        if ($productos->isEmpty()) {
            throw new \RuntimeException('Elige al menos un producto.');
        }
        $columnas = array_flip(Schema::getColumnListing('productos'));
        $creados = $actualizados = 0;

        DB::transaction(function () use ($productos, $destinos, $conPrecio, $columnas, &$creados, &$actualizados) {
            foreach ($destinos as $sede) {
                $pares = self::emparejar($sede, $productos);
                foreach ($productos as $p) {
                    $datos = array_intersect_key($p->only(array_merge(self::COMUNES, self::PRECIOS)), $columnas);
                    if (! $conPrecio) {
                        $datos = array_diff_key($datos, array_flip(self::PRECIOS));
                    }
                    [$cat, $sub] = self::categoria($p, $sede);
                    $datos += ['cat_id' => $cat, 'subcat_id' => $sub];
                    $par = $pares[$p->IdProducto] ?? null;
                    if ($par) {
                        $copia = Producto::find($par->IdProducto);
                        $copia->update($datos + ['proest' => 'Activo']);
                        $actualizados++;
                    } else {
                        $copia = Producto::create($datos + array_intersect_key([
                            'procod' => $p->procod, 'costo' => $p->costo ?: 0, 'stock_min' => 0, 'proest' => 'Activo',
                            'propun' => $p->propun ?: 0, 'IdEmpresa' => $p->IdEmpresa, 'id_empresa_negocio' => $sede,
                            'tip_pro_id' => $p->tip_pro_id,
                        ], $columnas));
                        $creados++;
                    }
                    self::foto($p, $copia);
                    self::receta($p, $copia, $sede);
                }
            }
        });

        Bitacora::registrar('producto.catalogo_central', "Copió {$productos->count()} producto(s) a ".count($destinos)." sede(s): {$creados} nuevos y {$actualizados} actualizados"
            .($conPrecio ? ', con precio' : ', sin tocar precios'));

        return ['creados' => $creados, 'actualizados' => $actualizados];
    }

    /** La categoría (y subcategoría) con el mismo nombre en la otra sede; si no existe, se crea */
    private static function categoria(Producto $p, int $sede): array
    {
        $catOrigen = $p->cat_id ? DB::table('categorias')->where('cat_id', $p->cat_id)->first() : null;
        if (! $catOrigen) {
            return [null, null];
        }
        $catId = DB::table('categorias')->where('id_empresa_negocio', $sede)->where('cat_nom', $catOrigen->cat_nom)->value('cat_id')
            ?? DB::table('categorias')->insertGetId([
                'cat_nom' => $catOrigen->cat_nom, 'tip_pro_id' => $catOrigen->tip_pro_id ?? null, 'tipo' => $catOrigen->tipo ?? null,
                'color' => $catOrigen->color ?? null, 'visible' => $catOrigen->visible ?? 1, 'IdEmpresa' => $p->IdEmpresa, 'id_empresa_negocio' => $sede,
            ]);
        $subNombre = $p->subcat_id ? DB::table('subcategorias')->where('subcat_id', $p->subcat_id)->value('subcat_nom') : null;
        $subId = $subNombre ? (DB::table('subcategorias')->where('cat_id', $catId)->where('subcat_nom', $subNombre)->value('subcat_id')
            ?? DB::table('subcategorias')->insertGetId(['subcat_nom' => $subNombre, 'cat_id' => $catId, 'id_empresa_negocio' => $sede, 'IdEmpresa' => $p->IdEmpresa])) : null;

        return [(int) $catId, $subId ? (int) $subId : null];
    }

    /** La foto se copia como archivo propio de la otra sede (si una sede la cambia, no se borra la de las demás) */
    private static function foto(Producto $origen, Producto $copia): void
    {
        $ruta = (string) $origen->imagenproducto;
        if ($ruta === '' || ! is_file(public_path($ruta))) {
            return;
        }
        $actual = (string) $copia->imagenproducto;
        if ($actual !== '' && is_file(public_path($actual)) && md5_file(public_path($actual)) === md5_file(public_path($ruta))) {
            return;
        }
        $nueva = dirname($ruta).'/'.$copia->IdProducto.'_'.uniqid().'.'.pathinfo($ruta, PATHINFO_EXTENSION);
        if (! @copy(public_path($ruta), public_path($nueva))) {
            return;
        }
        $copia->update(['imagenproducto' => $nueva]);
        // La anterior se borra solo si ya nadie más la usa
        if ($actual !== '' && $actual !== $ruta && ! DB::table('productos')->where('imagenproducto', $actual)->exists()) {
            ImagenProducto::borrar($actual);
        }
    }

    /** La receta con los insumos equivalentes de la otra sede (los que no tenga se le crean, sin stock) */
    private static function receta(Producto $origen, Producto $copia, int $sede): void
    {
        if (! Schema::hasTable('producto_receta')) {
            return;
        }
        $lineas = DB::table('producto_receta')->where('IdProducto', $origen->IdProducto)->get(['IdInsumo', 'cantidad', 'umecod']);
        if ($lineas->isEmpty()) {
            return;
        }
        $insumos = Producto::whereIn('IdProducto', $lineas->pluck('IdInsumo'))->get()->keyBy('IdProducto');
        $pares = self::emparejar($sede, $insumos->values());
        $nuevas = [];
        foreach ($lineas as $l) {
            $insumo = $insumos[$l->IdInsumo] ?? null;
            if (! $insumo) {
                continue;
            }
            $id = isset($pares[$insumo->IdProducto]) ? (int) $pares[$insumo->IdProducto]->IdProducto : self::copiarInsumo($insumo, $sede);
            $nuevas[] = ['insumo' => $id, 'cantidad' => $l->cantidad, 'umecod' => $l->umecod];
        }
        Recetas::guardar((int) $copia->IdProducto, $sede, $nuevas);
    }

    private static function copiarInsumo(Producto $insumo, int $sede): int
    {
        $columnas = array_flip(Schema::getColumnListing('productos'));
        [$cat, $sub] = self::categoria($insumo, $sede);

        return (int) Producto::create(array_intersect_key($insumo->only(array_merge(self::COMUNES, self::PRECIOS)), $columnas) + [
            'procod' => $insumo->procod, 'costo' => $insumo->costo ?: 0, 'stock_min' => 0, 'proest' => 'Activo', 'propun' => $insumo->propun ?: 0,
            'cat_id' => $cat, 'subcat_id' => $sub, 'IdEmpresa' => $insumo->IdEmpresa, 'id_empresa_negocio' => $sede,
        ])->IdProducto;
    }

    /**
     * Cambia precios en varias sedes a la vez.
     *
     * @param  array<int|string, mixed>  $precios  IdProducto (de cualquier sede de la empresa) => precio
     */
    public static function guardarPrecios(User $user, array $precios): int
    {
        $sedes = self::sedes((string) $user->IdEmpresa)->pluck('id_empresa_negocio');
        $cambios = collect($precios)->mapWithKeys(fn ($v, $id) => [(int) $id => $v])->filter(fn ($v) => $v !== null && $v !== '' && is_numeric($v) && $v >= 0);
        $productos = DB::table('productos')->whereIn('IdProducto', $cambios->keys())->whereIn('id_empresa_negocio', $sedes)->get(['IdProducto', 'pronom', 'propun', 'id_empresa_negocio']);
        $hechos = 0;
        DB::transaction(function () use ($productos, $cambios, &$hechos) {
            foreach ($productos as $p) {
                $nuevo = round((float) $cambios[$p->IdProducto], 2);
                if (abs($nuevo - (float) $p->propun) < 0.001) {
                    continue;
                }
                DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['propun' => $nuevo, 'updated_at' => now()]);
                $hechos++;
            }
        });
        if ($hechos) {
            Bitacora::registrar('producto.catalogo_precios', "Cambió {$hechos} precio(s) desde el catálogo central");
        }

        return $hechos;
    }

    /** Programa un precio (o una promoción con fin) para un producto en todas las sedes que lo tienen */
    public static function programar(User $user, int $idProducto, float $precio, string $desde, ?string $hasta): int
    {
        $p = DB::table('productos')->where('IdProducto', $idProducto)
            ->whereIn('id_empresa_negocio', self::sedes((string) $user->IdEmpresa)->pluck('id_empresa_negocio'))->first(['IdProducto', 'pronom']);
        if (! $p) {
            throw new \RuntimeException('El producto no es de tu empresa.');
        }

        return (int) DB::table('sedes_precios_programados')->insertGetId([
            'IdEmpresa' => $user->IdEmpresa, 'IdProducto' => $p->IdProducto, 'pronom' => $p->pronom, 'precio' => round($precio, 2),
            'desde' => Carbon::parse($desde), 'hasta' => $hasta ? Carbon::parse($hasta) : null, 'estado' => 'PENDIENTE',
            'IdUsuario' => $user->IdUsuario, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Aplica los precios que ya tocan y, al terminar una promoción, devuelve a cada sede el precio que tenía.
     * Lo corre la tarea programada cada pocos minutos. Devuelve cuántos cambios hizo.
     */
    public static function aplicarProgramados(?Carbon $ahora = null): int
    {
        $ahora ??= now();
        if (! Schema::hasTable('sedes_precios_programados')) {
            return 0;
        }
        $hechos = 0;
        $pendientes = DB::table('sedes_precios_programados')->where('estado', 'PENDIENTE')->where('desde', '<=', $ahora)->get();
        foreach ($pendientes as $prog) {
            DB::transaction(function () use ($prog, $ahora, &$hechos) {
                $origen = Producto::find($prog->IdProducto);
                $anteriores = [];
                if ($origen) {
                    $iguales = collect([$origen->IdProducto => $origen]);
                    foreach (self::sedes((string) $prog->IdEmpresa) as $s) {
                        if ((int) $s->id_empresa_negocio !== (int) $origen->id_empresa_negocio && ($par = self::emparejar((int) $s->id_empresa_negocio, collect([$origen]))[$origen->IdProducto] ?? null)) {
                            $iguales[$par->IdProducto] = $par;
                        }
                    }
                    foreach ($iguales as $id => $p) {
                        $anteriores[$id] = (float) $p->propun;
                        DB::table('productos')->where('IdProducto', $id)->update(['propun' => $prog->precio, 'updated_at' => $ahora]);
                    }
                }
                $terminada = $prog->hasta && Carbon::parse($prog->hasta)->lte($ahora);
                DB::table('sedes_precios_programados')->where('id', $prog->id)->update([
                    'estado' => $terminada ? 'TERMINADO' : ($prog->hasta ? 'APLICADO' : 'HECHO'), 'anteriores' => json_encode($anteriores), 'aplicado_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $hechos += count($anteriores);
                if ($terminada) {
                    self::devolver($anteriores, $ahora);
                }
            });
        }
        $vencidos = DB::table('sedes_precios_programados')->where('estado', 'APLICADO')->whereNotNull('hasta')->where('hasta', '<=', $ahora)->get();
        foreach ($vencidos as $prog) {
            DB::transaction(function () use ($prog, $ahora, &$hechos) {
                $hechos += self::devolver(json_decode((string) $prog->anteriores, true) ?: [], $ahora, (float) $prog->precio);
                DB::table('sedes_precios_programados')->where('id', $prog->id)->update(['estado' => 'TERMINADO', 'updated_at' => $ahora]);
            });
        }

        return $hechos;
    }

    /**
     * Devuelve el precio anterior. Si alguien cambió el precio a mano durante la promoción, se respeta ese cambio.
     *
     * @param  array<int|string, float>  $anteriores
     */
    private static function devolver(array $anteriores, Carbon $ahora, ?float $promo = null): int
    {
        $n = 0;
        foreach ($anteriores as $id => $precio) {
            $n += DB::table('productos')->where('IdProducto', (int) $id)
                ->when($promo !== null, fn ($q) => $q->where('propun', $promo))
                ->update(['propun' => $precio, 'updated_at' => $ahora]);
        }

        return $n;
    }

    /** Anula un cambio programado que aún no se aplicó (o termina antes una promoción en curso) */
    public static function anularProgramado(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $prog = DB::table('sedes_precios_programados')->where('id', $id)->where('IdEmpresa', $user->IdEmpresa)->lockForUpdate()->first();
            if (! $prog || ! in_array($prog->estado, ['PENDIENTE', 'APLICADO'], true)) {
                throw new \RuntimeException('Ese cambio ya no se puede anular.');
            }
            if ($prog->estado === 'APLICADO' && $prog->hasta) {
                self::devolver(json_decode((string) $prog->anteriores, true) ?: [], now(), (float) $prog->precio);
            }
            DB::table('sedes_precios_programados')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
        });
    }

    /** @return Collection<int, object> lo programado de la empresa, lo que viene primero */
    public static function programados(string $ruc): Collection
    {
        if (! Schema::hasTable('sedes_precios_programados')) {
            return collect();
        }

        return DB::table('sedes_precios_programados')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->whereIn('estado', ['PENDIENTE', 'APLICADO'])->orWhere('updated_at', '>=', now()->subDays(15)))
            ->orderByRaw("FIELD(estado, 'APLICADO', 'PENDIENTE', 'TERMINADO', 'ANULADO')")->orderBy('desde')->limit(100)->get();
    }
}

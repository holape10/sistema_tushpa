<?php

namespace App\Support\Antiguo;

use App\Http\Controllers\InventarioController;
use App\Http\Controllers\UsuarioController;
use App\Models\Categoria;
use App\Models\Combo;
use App\Models\Empresa;
use App\Models\Modulo;
use App\Models\Producto;
use App\Models\ProductoPrecioDinamico;
use App\Models\ProductoPresentacion;
use App\Models\Subcategoria;
use App\Models\User;
use App\Support\Bitacora;
use App\Support\ImagenProducto;
use App\Support\Kardex;
use App\Support\MenusUsuarios;
use App\Support\Recetas;
use App\Support\Seguridad\Dispositivos;
use App\Support\Unidades;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pasa los datos maestros del sistema antiguo (una base ya cargada) a la sucursal del usuario.
 * Lee siempre por nombre de columna (cada respaldo antiguo tiene las columnas en distinto orden y algunas faltan).
 * Se puede correr varias veces: busca lo que ya existe (nombre + tipo, documento) y solo crea o completa.
 * El procod antiguo NO es único (PROD0001 se repite por categoría): se conserva solo si está libre; si no, A{IdProducto}.
 *
 * Diferencias del modelo antiguo que se traducen aquí:
 *  - promocion: 0/1 producto, 2 preparado, 3 combo, 4 insumo  →  nuevo: 0 producto, 2 preparado, 6 combo, 4 insumo
 *  - las presentaciones eran filas de productos con tipo = 2, pro_rel = producto padre y factor; o la tabla presentaciones
 *  - umecod_cons / factor_cons de los insumos  →  unidad equivalente (1 KG = 1000 GR)
 *  - precios_dia_semana  →  precios dinámicos por día y hora
 *  - producto_empresa (precio, precio2, precio3 por sucursal) → el precio de cada sucursal y su precio 2 y 3
 *  - productos de una sola tabla para todas las sucursales → cada sucursal recibe los que tiene en producto_empresa o producto_stock
 */
class Importador
{
    public const CONEXION = 'antiguo';

    /**
     * Hasta esta fecha (migración de clientes) se aceptan productos con el MISMO nombre y distinto código: el producto
     * se reconoce por su código. Después vuelve la regla de siempre (mismo nombre y tipo = mismo producto).
     */
    public const NOMBRES_REPETIDOS_HASTA = '2026-11-30';

    public static function nombresRepetidos(): bool
    {
        return now()->toDateString() <= self::NOMBRES_REPETIDOS_HASTA;
    }

    public const SECCIONES = [
        'categorias' => 'Categorías y subcategorías',
        'productos' => 'Productos, presentaciones, códigos de barras, precios dinámicos y combos',
        'clientes' => 'Clientes',
        'proveedores' => 'Proveedores',
        'medios' => 'Medios de pago y formas de pago',
        'mesas' => 'Pisos y mesas',
        'usuarios' => 'Usuarios y empleados (con sus mismas contraseñas y rol)',
        // Después de categorías y usuarios: cada categoría y cada cajero se quedan con su impresora
        'impresoras' => 'Impresoras y ticketeras (con la impresora de cada categoría para las comandas y la de cada cajero)',
        // Lo de Mantenimiento › Empresas: así solo falta subir el certificado (.pfx)
        'credenciales' => 'Credenciales SUNAT: usuario secundario y clave SOL, API SUNAT (client_id y client_secret) y la contraseña del certificado',
        // Al final: necesita clientes, productos, proveedores y medios de pago ya importados para enlazarlos
        'historial' => 'Historial: ventas, notas de crédito, turnos de caja, proformas, compras, cuentas por cobrar/pagar, guías, gastos y kardex (con estado SUNAT y correlativos)',
        // Después del historial: cuadra el stock con el que tenía el sistema antiguo (también en negativo)
        'stock' => 'Stock actual (igual al del sistema antiguo, también en negativo)',
    ];

    private const TIPOS = [0 => 0, 1 => 0, 2 => 2, 3 => 6, 4 => 4, 6 => 6];

    private const IMAGENES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    private array $columnas = [];

    private array $reporte = [];

    private array $avisos = [];

    /** IdProducto antiguo => nuevo */
    private array $mapa = [];

    private array $mapaCat = [];

    private array $mapaSub = [];

    /** Productos nuevos con kardex histórico importado en esta corrida (su stock se cuadra aunque ya tengan movimientos) */
    private array $productosKardex = [];

    /** Código de unidad antiguo que no es oficial de SUNAT => el oficial equivalente (por su nombre) */
    private array $unidadesAntiguas = [];

    /** Productos del sistema antiguo que entraron como Servicio */
    private int $servicios = 0;

    public static function conectar(string $bd): void
    {
        // Una sola sentencia por vez: un respaldo no puede colar "...; DROP DATABASE otra" en la misma línea
        config(['database.connections.'.self::CONEXION => array_merge(config('database.connections.mysql'), ['database' => $bd,
            'options' => array_replace(config('database.connections.mysql.options') ?? [], [\PDO::MYSQL_ATTR_MULTI_STATEMENTS => false])])]);
        DB::purge(self::CONEXION);
        DB::connection(self::CONEXION)->getPdo();
    }

    private function src(string $tabla)
    {
        return DB::connection(self::CONEXION)->table($tabla);
    }

    private function hay(string $tabla): bool
    {
        return $this->cols($tabla) !== [];
    }

    private function cols(string $tabla): array
    {
        return $this->columnas[$tabla] ??= array_map('strtolower', Schema::connection(self::CONEXION)->getColumnListing($tabla));
    }

    private function col(string $tabla, string $col): bool
    {
        return in_array(strtolower($col), $this->cols($tabla), true);
    }

    /** Valor de una fila antigua aunque la columna no exista en ese respaldo */
    private static function v(object $fila, string $col, $defecto = null)
    {
        return property_exists($fila, $col) && $fila->$col !== null ? $fila->$col : $defecto;
    }

    /** Filtra por la sucursal antigua (las filas sin sucursal también cuentan) */
    private function deSucursal($q, string $tabla, int $suc)
    {
        return $this->col($tabla, 'id_empresa_negocio')
            ? $q->where(fn ($w) => $w->where('id_empresa_negocio', $suc)->orWhereNull('id_empresa_negocio'))
            : $q;
    }

    /**
     * Productos de la sucursal antigua: los suyos, los sin sucursal y, si el sistema antiguo tenía una sola lista de
     * productos para todas, los que esa sucursal tiene en producto_empresa (precio) o producto_stock.
     */
    private function productosDeSucursal($q, int $suc)
    {
        if (! $this->col('productos', 'id_empresa_negocio')) {
            return $q;
        }
        $ids = [];
        foreach (['producto_empresa', 'producto_stock'] as $t) {
            if ($this->hay($t) && $this->col($t, 'id_empresa_negocio')) {
                $ids = array_merge($ids, $this->src($t)->where('id_empresa_negocio', $suc)->distinct()->pluck('IdProducto')->all());
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $q->where(fn ($w) => $w->where('id_empresa_negocio', $suc)->orWhereNull('id_empresa_negocio')
            ->when($ids, fn ($x) => $x->orWhereIn('IdProducto', $ids)));
    }

    /** Precio de venta, precio 2 y precio 3 de cada producto en esta sucursal (producto_empresa) */
    private function preciosDeSucursal(int $suc): array
    {
        if (! $this->hay('producto_empresa') || ! $this->col('producto_empresa', 'id_empresa_negocio')) {
            return [];
        }

        return $this->src('producto_empresa')->where('id_empresa_negocio', $suc)->get()->keyBy('IdProducto')->all();
    }

    // ------------------------------------------------------------------ resumen

    public function resumen(): array
    {
        $contar = fn (string $t, ?callable $f = null) => $this->hay($t) ? ($f ? $f($this->src($t)) : $this->src($t))->count() : null;

        return [
            'Productos' => $contar('productos', fn ($q) => $this->col('productos', 'tipo') ? $q->where(fn ($w) => $w->where('tipo', '!=', 2)->orWhereNull('tipo')) : $q),
            'Presentaciones' => ($this->col('productos', 'tipo') ? $this->src('productos')->where('tipo', 2)->count() : 0) + ($contar('presentaciones') ?? 0),
            'Categorías' => $contar('categorias'),
            'Clientes' => $contar('cliente'),
            'Proveedores' => $contar('proveedor'),
            'Precios por día' => $contar('precios_dia_semana'),
            'Medios de pago' => $contar('medios_pagos'),
            'Mesas' => $contar('mesas'),
            'Impresoras' => $contar('configuracion_impresoras'),
            'Ventas (comprobantes)' => $contar('cpe_cabecera', fn ($q) => $q->whereIn('tdocod', Historial::VENTAS)),
            'Proformas y notas de pedido' => $contar('cpe_cabecera', fn ($q) => $q->whereIn('tdocod', ['15', '16'])),
            'Vales y otros (no se importan)' => $contar('cpe_cabecera', fn ($q) => $q->whereNotIn('tdocod', array_merge(Historial::VENTAS, ['15', '16']))),
            'Turnos de caja' => $contar('turnos'),
            'Gastos' => $contar('gastos_cabecera'),
            'Kardex (movimientos)' => $contar('movimientos_productos'),
            'Compras' => $contar('compras_cabecera'),
            'Guías de remisión' => $contar('guias_remision'),
        ];
    }

    public function sucursales(): array
    {
        if (! $this->hay('empresa_negocios')) {
            return [['id' => 1, 'nombre' => 'Sucursal 1', 'ruc' => null]];
        }

        return $this->src('empresa_negocios')->orderBy('id_empresa_negocio')->get()
            ->map(fn ($s) => ['id' => (int) $s->id_empresa_negocio, 'nombre' => self::v($s, 'nombre_comercial') ?: (self::v($s, 'tipo_negocio') ?: 'Sucursal '.$s->id_empresa_negocio),
                'ruc' => self::v($s, 'IdEmpresa')])->all();
    }

    public function almacenes(int $suc): array
    {
        if (! $this->hay('almacenes')) {
            return [];
        }

        return $this->deSucursal($this->src('almacenes'), 'almacenes', $suc)->orderByDesc('predeterminado')->get()
            ->map(fn ($a) => ['id' => (int) $a->id_almacen, 'nombre' => self::v($a, 'descripcion') ?: 'Almacén '.$a->id_almacen])->all();
    }

    // ------------------------------------------------------------------ importar

    /**
     * @param  array  $opc  secciones[], dia0 ('domingo'|'lunes'), almacen (id antiguo), imagenes (ruta a un .zip o null)
     */
    /**
     * Varias sucursales a la vez: primero catálogos y usuarios de TODAS, luego historial y stock de cada una. Así cada
     * venta encuentra a su vendedor aunque el vendedor sea de otra sucursal. El administrador firma todo lo importado.
     *
     * @param  array<int, int>  $mapa  sucursal antigua => sucursal nueva
     * @param  array  $opc  secciones[], dia0, imagenes
     * @return array<int, array{nueva: int, secciones: array, avisos: array}> por sucursal antigua
     */
    public static function porSucursales(User $admin, array $mapa, array $opc): array
    {
        $secciones = $opc['secciones'] ?? array_keys(self::SECCIONES);
        $historicas = ['historial', 'stock'];
        $resultado = [];
        foreach ([array_values(array_diff($secciones, $historicas)), array_values(array_intersect($secciones, $historicas))] as $fase) {
            if (! $fase) {
                continue;
            }
            foreach ($mapa as $antigua => $nueva) {
                $usuario = clone $admin;
                $usuario->id_empresa_negocio = (int) $nueva;
                $r = (new self)->importar($usuario, (int) $antigua, ['secciones' => $fase] + $opc);
                $resultado[$antigua] ??= ['nueva' => (int) $nueva, 'secciones' => [], 'avisos' => []];
                $resultado[$antigua]['secciones'] += $r['secciones'];
                $resultado[$antigua]['avisos'] = array_merge($resultado[$antigua]['avisos'], $r['avisos']);
            }
        }

        return $resultado;
    }

    public function importar(User $user, int $suc, array $opc): array
    {
        $secciones = $opc['secciones'] ?? [];
        $rucAntiguo = collect($this->sucursales())->firstWhere('id', $suc)['ruc'] ?? null;
        $this->unidades();
        // Los comprobantes electrónicos son de un RUC: no se pasan a otra empresa
        if (in_array('historial', $secciones, true) && ! $this->mismoRuc($user, $suc)) {
            $secciones = array_values(array_diff($secciones, ['historial']));
            $this->aviso("Historial NO importado: el respaldo es del RUC {$rucAntiguo} y esta empresa es {$user->IdEmpresa}. "
                .'Las ventas, compras y cuentas de otro RUC no se pasan (sí los productos, clientes y lo demás).');
        }

        foreach (array_keys(self::SECCIONES) as $s) {
            if (! in_array($s, $secciones, true)) {
                continue;
            }
            $this->reporte[$s] = ['creados' => 0, 'actualizados' => 0, 'omitidos' => 0];
            try {
                DB::transaction(fn () => match ($s) {
                    'categorias' => $this->categorias($user, $suc),
                    'productos' => $this->productos($user, $suc, $opc),
                    'stock' => $this->stock($user, $suc, $opc),
                    'clientes' => $this->clientes($user, $rucAntiguo),
                    'proveedores' => $this->proveedores($user, $rucAntiguo),
                    'medios' => $this->medios($user, $suc, $rucAntiguo),
                    'mesas' => $this->mesas($user, $suc),
                    'usuarios' => $this->usuarios($user, $suc),
                    'impresoras' => $this->impresoras($user, $suc),
                    'credenciales' => $this->credenciales($user, $suc),
                    'historial' => $this->historial($user, $suc, $opc),
                });
            } catch (\Throwable $e) {
                report($e);
                // Primero y siempre (aunque ya haya muchos avisos): es lo que hay que ver
                array_unshift($this->avisos, '⚠ '.self::SECCIONES[$s].': no se importó por un error — '.mb_substr($e->getMessage(), 0, 250));
                $this->reporte[$s] = ['creados' => 0, 'actualizados' => 0, 'omitidos' => 0, 'error' => true];
            }
        }

        return ['secciones' => $this->reporte, 'avisos' => $this->avisos];
    }

    /** ¿El respaldo es de la misma empresa (RUC) a la que se importa? Sin RUC en el respaldo se asume que sí */
    public function mismoRuc(User $user, int $suc): bool
    {
        $ruc = collect($this->sucursales())->firstWhere('id', $suc)['ruc'] ?? null;

        return ! $ruc || (string) $ruc === (string) $user->IdEmpresa;
    }

    /**
     * Unidades del sistema antiguo que el nuevo no tiene (MIL millar, BE fardo, CEN ciento, DZN docena…): se agregan
     * para que los productos y sus presentaciones conserven su unidad SUNAT y no queden como "Unidad".
     */
    private function unidades(): void
    {
        // Primero las unidades más usadas en el Perú; luego las propias del sistema antiguo
        Unidades::completar();
        if (! $this->hay('unidad_medida')) {
            return;
        }
        $existentes = DB::table('unidad_medida')->pluck('umecod')->map(fn ($u) => strtoupper($u))->flip();
        // Nombre de cada unidad oficial (Kilogramo, Centímetro…) para reconocer las que el sistema antiguo inventó
        $porNombre = [];
        foreach (Unidades::CATALOGO as $codigo => [$nombre]) {
            $porNombre[self::sinTildes($nombre)] = $codigo;
        }
        foreach ($this->src('unidad_medida')->get() as $u) {
            $cod = strtoupper(trim((string) self::v($u, 'umecod', '')));
            if (! preg_match('/^[A-Z0-9]{2,3}$/', $cod) || isset($existentes[$cod])) {
                continue;
            }
            // Solo códigos oficiales del catálogo 03 de SUNAT; uno inventado (3H, CM, PLA…) se cambia por el oficial
            // que tenga su mismo nombre, o queda como Unidad
            if (! isset(Unidades::CATALOGO[$cod]) && ! in_array($cod, Unidades::VIGENTES_SUNAT, true)) {
                $oficial = Unidades::ALIAS[$cod] ?? $porNombre[self::sinTildes((string) self::v($u, 'umenom', ''))] ?? null;
                $this->unidadesAntiguas[$cod] = $oficial ?? 'NIU';
                $this->aviso("Unidad {$cod} (".trim((string) self::v($u, 'umenom', '')).') no es oficial de SUNAT: sus productos quedan como '
                    .($oficial ? Unidades::CATALOGO[$oficial][0] ?? $oficial : 'Unidad').'.');

                continue;
            }
            $fila = ['umecod' => $cod, 'umenom' => mb_convert_case(mb_strtolower(trim((string) self::v($u, 'umenom', $cod))), MB_CASE_TITLE),
                'umecin' => mb_substr(trim((string) self::v($u, 'umecin', $cod)), 0, 3) ?: $cod];
            if (Schema::hasColumn('unidad_medida', 'umeest')) {
                $fila['umeest'] = 'Activo';
            }
            DB::table('unidad_medida')->insert($fila);
            $existentes[$cod] = true;
            $this->aviso("Unidad agregada: {$cod} ({$fila['umenom']}).");
        }
    }

    private static function sinTildes(string $texto): string
    {
        return strtoupper(trim(strtr(mb_strtoupper($texto), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N'])));
    }

    /** Unidad del producto antiguo (KG, UND, MTS… se reconocen); si no se entiende, Unidad y queda el aviso */
    private function unidad($escrita, string $producto): string
    {
        $original = strtoupper(trim((string) $escrita));
        if (isset($this->unidadesAntiguas[$original])) {
            return $this->unidadesAntiguas[$original];
        }
        $cod = Unidades::codigo($escrita);
        if ($cod === null && trim((string) $escrita) !== '') {
            $this->aviso("{$producto}: la unidad \"{$escrita}\" no se reconoce, quedó como Unidad.");
        }

        return $cod ?? 'NIU';
    }

    private function sumar(string $s, string $k, int $n = 1): void
    {
        $this->reporte[$s][$k] = ($this->reporte[$s][$k] ?? 0) + $n;
    }

    private function aviso(string $texto): void
    {
        if (count($this->avisos) < 300) {
            $this->avisos[] = $texto;
        }
    }

    private static function clave(?string $t): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $t)));
    }

    // ---------- Categorías ----------
    private function categorias(User $user, int $suc): void
    {
        $this->cargarMapaCategorias($user, $suc, true);
    }

    /** Relaciona categorías antiguas con las nuevas por nombre; $crear = crea las que faltan */
    private function cargarMapaCategorias(User $user, int $suc, bool $crear): void
    {
        if (! $this->hay('categorias')) {
            return;
        }
        $nuevaSuc = $user->id_empresa_negocio;
        $existentes = Categoria::where('id_empresa_negocio', $nuevaSuc)->get()->keyBy(fn ($c) => self::clave($c->cat_nom));
        $usadas = $this->hay('productos') && $this->col('productos', 'cat_id')
            ? $this->productosDeSucursal($this->src('productos'), $suc)->whereNotNull('cat_id')->distinct()->pluck('cat_id')->all() : [];
        $subUsadas = $this->hay('productos') && $this->col('productos', 'subcat_id')
            ? $this->productosDeSucursal($this->src('productos'), $suc)->whereNotNull('subcat_id')->distinct()->pluck('subcat_id')->all() : [];
        $deLaSucursal = fn ($q, string $tabla, string $id, array $ids) => $this->col($tabla, 'id_empresa_negocio')
            ? $q->where(fn ($w) => $w->where('id_empresa_negocio', $suc)->orWhereNull('id_empresa_negocio')->when($ids, fn ($x) => $x->orWhereIn($id, $ids)))
            : $q;
        foreach ($deLaSucursal($this->src('categorias'), 'categorias', 'cat_id', $usadas)->get() as $c) {
            $nombre = mb_substr(self::clave($c->cat_nom), 0, 50);
            if ($nombre === '') {
                continue;
            }
            if (isset($existentes[$nombre])) {
                $this->mapaCat[$c->cat_id] = $existentes[$nombre]->cat_id;
                $crear && $this->sumar('categorias', 'omitidos');

                continue;
            }
            if (! $crear) {
                continue;
            }
            $nueva = Categoria::create(['cat_nom' => $nombre, 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc,
                'color' => self::v($c, 'color'), 'visible' => (int) self::v($c, 'visible', 1)]);
            $existentes[$nombre] = $nueva;
            $this->mapaCat[$c->cat_id] = $nueva->cat_id;
            $this->sumar('categorias', 'creados');
        }

        if (! $this->hay('subcategorias')) {
            return;
        }
        $subs = Subcategoria::where('id_empresa_negocio', $nuevaSuc)->get()->keyBy(fn ($s) => self::clave($s->subcat_nom).'|'.$s->cat_id);
        foreach ($deLaSucursal($this->src('subcategorias'), 'subcategorias', 'subcat_id', $subUsadas)->get() as $s) {
            $nombre = mb_substr(self::clave($s->subcat_nom), 0, 50);
            $cat = $this->mapaCat[self::v($s, 'cat_id')] ?? null;
            if ($nombre === '') {
                continue;
            }
            $k = $nombre.'|'.$cat;
            if (isset($subs[$k])) {
                $this->mapaSub[$s->subcat_id] = $subs[$k]->subcat_id;

                continue;
            }
            if ($crear) {
                $nueva = Subcategoria::create(['subcat_nom' => $nombre, 'cat_id' => $cat, 'id_empresa_negocio' => $nuevaSuc,
                    'IdEmpresa' => $user->IdEmpresa, 'color' => self::v($s, 'color')]);
                $subs[$k] = $nueva;
                $this->mapaSub[$s->subcat_id] = $nueva->subcat_id;
                $this->sumar('categorias', 'creados');
            }
        }
    }

    // ---------- Productos ----------
    private function productos(User $user, int $suc, array $opc): void
    {
        if (! $this->hay('productos')) {
            $this->aviso('La base antigua no tiene la tabla productos.');

            return;
        }
        $nuevaSuc = $user->id_empresa_negocio;
        if (! $this->mapaCat) {
            $this->cargarMapaCategorias($user, $suc, false);
        }

        $unidades = DB::table('unidad_medida')->pluck('umenom', 'umecod');
        $imagenes = $this->indiceImagenes($opc['imagenes'] ?? null);
        $carpeta = 'imagenes/productos/'.preg_replace('/\D/', '', (string) $user->IdEmpresa);

        $existentes = Producto::where('id_empresa_negocio', $nuevaSuc)->get();
        $porCodigo = $existentes->filter(fn ($p) => $p->procod !== '')->keyBy(fn ($p) => self::clave($p->procod))->all();
        // Mismo nombre y mismo tipo = mismo producto (ALGARROBINA trago y ALGARROBINA insumo son distintos)
        $porNombre = $existentes->keyBy(fn ($p) => self::clave($p->pronom).'|'.(int) $p->promocion)->all();
        // Códigos de barras ya usados en la sucursal (no se repiten entre productos ni presentaciones)
        $usados = array_fill_keys(array_filter(array_merge(
            $existentes->pluck('codigo_barra')->all(),
            DB::table('producto_presentacion as pp')->join('productos as p', 'p.IdProducto', '=', 'pp.IdProducto')
                ->where('p.id_empresa_negocio', $nuevaSuc)->where('pp.estado', 1)->pluck('pp.codigo_barra')->all()
        )), true);
        $barraLibre = function (?string $c, ?int $deProducto = null) use (&$usados, $porCodigo) {
            $c = trim((string) $c);
            if ($c === '' || isset($usados[$c]) || (isset($porCodigo[self::clave($c)]) && $porCodigo[self::clave($c)]->IdProducto !== $deProducto)) {
                return null;
            }
            $usados[$c] = true;

            return mb_substr($c, 0, 50);
        };

        $codigosExtra = $this->hay('producto_codigo')
            ? $this->src('producto_codigo')->whereNotNull('cod_bar')->where('cod_bar', '!=', '')->orderBy('pro_cod_id')->get()->groupBy('IdProducto')
            : collect();

        $filas = $this->productosDeSucursal($this->src('productos'), $suc)->orderBy('IdProducto')->get();
        $preciosSuc = $this->preciosDeSucursal($suc);
        $conPrecioExtra = Schema::hasColumn('productos', 'precio2');
        $principales = $filas->filter(fn ($p) => (int) self::v($p, 'tipo', 1) !== 2);
        $presentacionesFila = $filas->filter(fn ($p) => (int) self::v($p, 'tipo', 1) === 2);

        foreach ($principales as $a) {
            $nombre = mb_substr(self::clave($a->pronom), 0, 150);
            if ($nombre === '') {
                continue;
            }
            $tipo = self::TIPOS[(int) self::v($a, 'promocion', 0)] ?? 0;
            // Un servicio (por su nombre o su unidad ZZ) entra como Servicio: así no queda con stock negativo
            if ($tipo === 0 && self::esServicio($a)) {
                $tipo = Producto::SERVICIO;
                $this->servicios++;
            }
            $codigo = mb_substr(trim((string) self::v($a, 'procod', '')), 0, 20);
            // Migración (hasta fin de mes): el producto es el de su código; dos productos con el mismo nombre se quedan separados
            $prod = self::nombresRepetidos() && $codigo !== ''
                ? ($porCodigo[self::clave('A'.$a->IdProducto)] ?? (isset($porCodigo[self::clave($codigo)]) && self::clave($porCodigo[self::clave($codigo)]->pronom) === $nombre
                    ? $porCodigo[self::clave($codigo)] : null))
                : ($porNombre[$nombre.'|'.$tipo] ?? ($tipo === Producto::SERVICIO ? ($porNombre[$nombre.'|0'] ?? null) : null));

            $ume = $this->unidad(self::v($a, 'umecod'), $nombre);
            $umeCons = Unidades::codigo(self::v($a, 'umecod_cons')) ?? '';
            $factorCons = (float) self::v($a, 'factor_cons', 0);
            $estado = self::clave(self::v($a, 'proest', 'Activo')) === 'INACTIVO' ? 'Inactivo' : 'Activo';

            // Precio de esta sucursal (producto_empresa) o el general del producto
            $deSuc = $preciosSuc[$a->IdProducto] ?? null;
            $precio = $deSuc && (float) self::v($deSuc, 'precio', 0) > 0 ? (float) $deSuc->precio : (float) self::v($a, 'propun', 0);
            $datos = [
                'pronom' => $nombre, 'umecod' => $ume, 'promocion' => $tipo,
                'costo' => (float) self::v($a, 'costo', 0), 'propun' => $precio,
                'cat_id' => $this->mapaCat[self::v($a, 'cat_id')] ?? ($prod->cat_id ?? null),
                'subcat_id' => $this->mapaSub[self::v($a, 'subcat_id')] ?? ($prod->subcat_id ?? null),
                'stock_min' => (float) self::v($a, 'stock_min', 0), 'proest' => $estado,
                'control_lote' => in_array($tipo, [0, 4]) && (int) self::v($a, 'requiere_lote_vencimiento', 0) === 1,
                'ume_equivalente' => $tipo === 4 && isset($unidades[$umeCons]) && $umeCons !== $ume && $factorCons > 0 ? $umeCons : null,
                'factor_equivalente' => $tipo === 4 && isset($unidades[$umeCons]) && $umeCons !== $ume && $factorCons > 0 ? $factorCons : 1,
                // Cuentas contables del producto (CONCAR)
                'debe' => mb_substr(trim((string) self::v($a, 'debe', '')), 0, 12) ?: null,
                'haber' => mb_substr(trim((string) self::v($a, 'haber', '')), 0, 12) ?: null,
            ];
            if ($conPrecioExtra) {
                // Precio 2 y 3: los de la sucursal o los del producto (propun1 / propun2 en el sistema antiguo)
                foreach (['precio2' => 'propun1', 'precio3' => 'propun2'] as $nuevo => $general) {
                    $valor = $deSuc ? (float) self::v($deSuc, $nuevo, 0) : 0;
                    $valor = $valor > 0 ? $valor : ($deSuc ? 0 : (float) self::v($a, $general, 0));
                    $datos[$nuevo] = $valor > 0 ? round($valor, 2) : null;
                }
            }

            if ($prod) {
                $prod->update($datos);
                $this->sumar('productos', 'actualizados');
            } else {
                // Código antiguo si nadie lo usa en la sucursal; si está repetido, uno propio que lo identifica
                $nuevoCodigo = $codigo !== '' && ! isset($porCodigo[self::clave($codigo)]) ? $codigo : 'A'.$a->IdProducto;
                if (isset($porCodigo[self::clave($nuevoCodigo)])) {
                    $nuevoCodigo = 'A'.$a->IdProducto.'-'.substr(uniqid(), -4);
                }
                $prod = Producto::create($datos + [
                    'procod' => $nuevoCodigo, 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc,
                ]);
                $this->sumar('productos', 'creados');
            }
            $porCodigo[self::clave($prod->procod)] = $prod;
            $porNombre[$nombre.'|'.$tipo] = $prod;
            $this->mapa[$a->IdProducto] = $prod;

            // Código de barras: el del producto o el primero de producto_codigo
            if (! $prod->codigo_barra) {
                $barra = $barraLibre(self::v($a, 'codigo_barra'), $prod->IdProducto);
                foreach ($codigosExtra[$a->IdProducto] ?? [] as $c) {
                    $barra ??= $barraLibre($c->cod_bar, $prod->IdProducto);
                }
                if ($barra) {
                    $prod->update(['codigo_barra' => $barra]);
                }
            }

            // Imagen: se busca por nombre de archivo dentro del ZIP
            $img = self::v($a, 'imagenproducto');
            if ($img && $imagenes && ! $prod->imagenproducto && ($contenido = $imagenes($img))) {
                $ext = strtolower(pathinfo($img, PATHINFO_EXTENSION));
                @mkdir(public_path($carpeta), 0775, true);
                $archivo = $carpeta.'/'.$prod->IdProducto.'_'.substr(md5($img), 0, 10).'.'.$ext;
                file_put_contents(public_path($archivo), $contenido);
                // Liviana como las que se suben desde el sistema (WEBP y su miniatura)
                $prod->update(['imagenproducto' => ImagenProducto::optimizarGuardada($archivo)]);
            } elseif ($img && $imagenes && ! $prod->imagenproducto) {
                $this->aviso("Imagen \"{$img}\" de {$nombre} no está en el ZIP.");
            }
        }

        $this->presentaciones($presentacionesFila, $barraLibre, $unidades);
        $this->preciosDinamicos($suc, $opc['dia0'] ?? 'domingo');
        $this->combos();
        $this->recetas($suc);
        if ($this->servicios) {
            $this->aviso("{$this->servicios} producto(s) entraron como SERVICIO (su nombre empieza con \"servicio\" o su unidad es ZZ): se facturan igual, pero no llevan stock.");
        }
    }

    /** ¿Es un servicio? Por su nombre ("SERVICIO DE…") o por la unidad SUNAT de servicios (ZZ) */
    private static function esServicio(object $a): bool
    {
        return str_starts_with(self::clave((string) self::v($a, 'pronom', '')), 'SERVICIO')
            || mb_strtoupper(trim((string) self::v($a, 'umecod', ''))) === 'ZZ';
    }

    /** Presentaciones antiguas: filas tipo = 2 de productos (pro_rel + factor) y la tabla presentaciones */
    private function presentaciones($filas, callable $barraLibre, $unidades): void
    {
        $guardar = function (Producto $padre, string $ume, string $nombre, float $factor, float $precio, ?string $barra) use ($barraLibre) {
            if ((int) $padre->promocion !== 0 || $factor <= 0) {
                return;
            }
            $existe = ProductoPresentacion::where('IdProducto', $padre->IdProducto)->where('umecod', $ume)->where('factor', round($factor, 3))->first();
            $datos = ['nombre' => mb_substr($nombre, 0, 60), 'precio' => $precio > 0 ? $precio : round($padre->propun * $factor, 2), 'estado' => true];
            if ($existe) {
                $existe->update($datos);
            } else {
                ProductoPresentacion::create($datos + ['IdProducto' => $padre->IdProducto, 'umecod' => $ume, 'factor' => round($factor, 3),
                    'codigo_barra' => $barraLibre($barra)]);
                $this->sumar('productos', 'presentaciones');
            }
        };

        foreach ($filas as $f) {
            $padre = $this->mapa[self::v($f, 'pro_rel')] ?? null;
            if (! $padre) {
                $this->aviso('Presentación "'.$f->pronom.'": su producto principal no se importó.');

                continue;
            }
            $ume = $this->unidad(self::v($f, 'umecod'), (string) $f->pronom);
            $guardar($padre, $ume, self::clave($f->pronom), (float) self::v($f, 'factor', 1),
                (float) self::v($f, 'propun', 0), self::v($f, 'codigo_barra'));
        }

        if ($this->hay('presentaciones')) {
            foreach ($this->src('presentaciones')->get() as $p) {
                $padre = $this->mapa[self::v($p, 'IdProducto')] ?? null;
                if (! $padre) {
                    continue;
                }
                $ume = $this->unidad(self::v($p, 'umecod'), 'presentación de '.$padre->pronom);
                $factor = (float) (self::v($p, 'pres_fac') ?: self::v($p, 'pres_can', 1));
                $guardar($padre, $ume, self::clave(($unidades[$ume] ?? $ume).' X '.rtrim(rtrim(number_format($factor, 3, '.', ''), '0'), '.')),
                    $factor, (float) self::v($p, 'pres_pre_pub', 0), null);
            }
        }
    }

    /** precios_dia_semana: el día 0 del sistema antiguo puede ser domingo o lunes (se elige al importar) */
    private function preciosDinamicos(int $suc, string $dia0): void
    {
        if (! $this->hay('precios_dia_semana')) {
            return;
        }
        $reglas = $this->deSucursal($this->src('precios_dia_semana'), 'precios_dia_semana', $suc)->get()
            ->filter(fn ($r) => self::clave(self::v($r, 'estado', 'Activo')) !== 'INACTIVO' && isset($this->mapa[$r->IdProducto]))
            ->groupBy('IdProducto');

        foreach ($reglas as $idAntiguo => $suyas) {
            $prod = $this->mapa[$idAntiguo];
            ProductoPrecioDinamico::where('IdProducto', $prod->IdProducto)->delete();
            foreach ($suyas as $r) {
                $d = (int) $r->dia_semana;
                $dia = $dia0 === 'lunes' ? min(7, $d + 1) : ($d === 0 ? 7 : min(7, $d));
                ProductoPrecioDinamico::create([
                    'IdProducto' => $prod->IdProducto, 'dia' => $dia,
                    'hora_inicio' => self::v($r, 'hora_inicio_vigencia') ?: '00:00:00',
                    'hora_fin' => self::v($r, 'hora_fin_vigencia') ?: '00:00:00',
                    'precio' => (float) $r->precio_especial, 'activo' => true,
                ]);
                $this->sumar('productos', 'precios_dinamicos');
            }
        }
    }

    /** Combos (promocion 3 en el sistema antiguo): se reemplaza su contenido con los productos ya importados */
    private function combos(): void
    {
        if (! $this->hay('combos')) {
            return;
        }
        $omitidos = 0;
        foreach ($this->src('combos')->get()->groupBy('IdProducto_rel') as $idPadre => $items) {
            $padre = $this->mapa[$idPadre] ?? null;
            if (! $padre) {
                continue;
            }
            if ((int) $padre->promocion !== 6) {
                // En el sistema antiguo también eran recetas de preparados: se importan como receta (ver recetas())
                if ((int) $padre->promocion !== 2) {
                    $omitidos += $items->count();
                }

                continue;
            }
            Combo::where('IdProducto_rel', $padre->IdProducto)->delete();
            foreach ($items as $i) {
                $hijo = $this->mapa[$i->IdProducto_comb] ?? null;
                if ($hijo && in_array((int) $hijo->promocion, [0, 2])) {
                    Combo::create(['IdProducto_rel' => $padre->IdProducto, 'IdProducto_comb' => $hijo->IdProducto, 'prod_comb_cant' => (float) $i->prod_comb_cant]);
                }
            }
        }
        if ($omitidos) {
            $this->aviso("{$omitidos} filas de combos pertenecían a productos que no son combo (recetas del sistema antiguo); no se importaron.");
        }
    }

    /**
     * Recetas de los preparados: la tabla recetas del sistema antiguo (plato, insumo, cantidad y unidad) y las filas
     * de combos que pertenecían a un preparado. Un plato que ya tiene receta en TUSHPA no se toca.
     */
    private function recetas(int $suc): void
    {
        $lineas = [];
        if ($this->hay('recetas')) {
            foreach ($this->src('recetas')->get() as $r) {
                $plato = $this->mapa[self::v($r, 'prod_id')] ?? null;
                $insumo = $this->mapa[self::v($r, 'prod_insu')] ?? null;
                $cantidad = (float) self::v($r, 'rec_cant', 0);
                if ($plato && $insumo && (int) $plato->promocion === 2 && in_array((int) $insumo->promocion, [0, 4], true) && $cantidad > 0) {
                    $lineas[$plato->IdProducto][$insumo->IdProducto] = [$cantidad, self::unidadAntigua(self::v($r, 'unidadmedida'), $insumo->umecod ?: 'NIU')];
                }
            }
        }
        if ($this->hay('combos')) {
            foreach ($this->src('combos')->get() as $c) {
                $plato = $this->mapa[$c->IdProducto_rel] ?? null;
                $insumo = $this->mapa[$c->IdProducto_comb] ?? null;
                if ($plato && $insumo && (int) $plato->promocion === 2 && in_array((int) $insumo->promocion, [0, 4], true)
                    && (float) $c->prod_comb_cant > 0 && ! isset($lineas[$plato->IdProducto][$insumo->IdProducto])) {
                    $lineas[$plato->IdProducto][$insumo->IdProducto] = [(float) $c->prod_comb_cant, $insumo->umecod ?: 'NIU'];
                }
            }
        }

        foreach ($lineas as $idPlato => $items) {
            if (DB::table('producto_receta')->where('IdProducto', $idPlato)->exists()) {
                $this->sumar('productos', 'recetas_omitidas');

                continue;
            }
            Recetas::guardar($idPlato, $suc, collect($items)->map(fn ($v, $idInsumo) => ['insumo' => $idInsumo, 'cantidad' => $v[0], 'umecod' => $v[1]])->values()->all());
            $this->sumar('productos', 'recetas');
        }
    }

    /** Unidad escrita en el sistema antiguo (GR, KG, ML, LT...) si corresponde al insumo; si no, la del insumo */
    private static function unidadAntigua(?string $texto, string $umeInsumo): string
    {
        $t = self::clave(str_replace('.', '', (string) $texto));
        $ume = match (true) {
            in_array($t, ['G', 'GR', 'GRS', 'GRM', 'GRAMO', 'GRAMOS'], true) => 'GRM',
            in_array($t, ['KG', 'KGS', 'KGM', 'KILO', 'KILOS', 'KILOGRAMO', 'KILOGRAMOS'], true) => 'KGM',
            in_array($t, ['ML', 'MLT', 'MILILITRO', 'MILILITROS'], true) => 'MLT',
            in_array($t, ['L', 'LT', 'LTS', 'LTR', 'LITRO', 'LITROS'], true) => 'LTR',
            default => $umeInsumo,
        };

        return array_key_exists($ume, Recetas::unidadesPara($umeInsumo)) ? $ume : $umeInsumo;
    }

    // ---------- Stock ----------
    private function stock(User $user, int $suc, array $opc): void
    {
        if (! $this->hay('producto_stock')) {
            return;
        }
        $this->relacionarProductos($user, $suc);

        $almacen = Kardex::almacenPredeterminado($user->id_empresa_negocio);
        if (! $almacen) {
            $this->aviso('No hay almacén en la sucursal para cargar el stock.');

            return;
        }
        $almacenAntiguo = (int) ($opc['almacen'] ?? 0) ?: ($this->almacenes($suc)[0]['id'] ?? null);

        $stock = $this->deSucursal($this->src('producto_stock'), 'producto_stock', $suc)
            ->when($almacenAntiguo && $this->col('producto_stock', 'id_almacen'), fn ($q) => $q->where('id_almacen', $almacenAntiguo))
            ->selectRaw('IdProducto, SUM(stock) as stock')->groupBy('IdProducto')->pluck('stock', 'IdProducto');

        $items = [];
        foreach ($stock as $idAntiguo => $cantidad) {
            $prod = $this->mapa[$idAntiguo] ?? null;
            // También el stock negativo (lo vendido sin stock en el sistema antiguo); en cero no hay nada que cargar
            if (! $prod || ! in_array((int) $prod->promocion, [0, 4]) || abs((float) $cantidad) < 0.0005) {
                $this->sumar('stock', 'omitidos');

                continue;
            }
            if (! isset($this->productosKardex[$prod->IdProducto])
                && DB::table('movimientos_productos')->where('IdProducto', $prod->IdProducto)->where('id_almacen', $almacen->id_almacen)->exists()) {
                $this->aviso("Stock de {$prod->pronom}: ya tiene movimientos en {$almacen->descripcion}; no se cambió (usa Inventarios).");
                $this->sumar('stock', 'omitidos');

                continue;
            }
            $items[$prod->IdProducto] = ['IdProducto' => $prod->IdProducto, 'cantidad' => round((float) $cantidad, 3), 'costo' => null];
        }

        // Con kardex histórico: los que quedaron con saldo y el sistema antiguo dice 0 también se cuadran
        foreach (array_keys($this->productosKardex) as $id) {
            if (! isset($items[$id]) && abs((float) DB::table('producto_stock')->where('IdProducto', $id)->where('id_almacen', $almacen->id_almacen)->value('stock')) >= 0.0005) {
                $items[$id] = ['IdProducto' => $id, 'cantidad' => 0.0, 'costo' => null];
            }
        }

        if ($items) {
            $productos = Producto::whereIn('IdProducto', array_keys($items))->get()->keyBy('IdProducto');
            InventarioController::procesar($almacen, now()->toDateString(), 'STOCK INICIAL - IMPORTACIÓN DEL SISTEMA ANTIGUO',
                'ANTIGUO', array_values($items), $productos);
            $this->sumar('stock', 'creados', count($items));
            $negativos = collect($items)->filter(fn ($i) => $i['cantidad'] < 0)->count();
            if ($negativos) {
                $this->aviso("{$negativos} productos quedaron con stock NEGATIVO, igual que en el sistema antiguo (se vendió más de lo que se registró como ingreso).");
            }
        }
    }

    /** Sin importar productos en esta corrida: relaciona los antiguos con los que ya existen (nombre + tipo) */
    private function relacionarProductos(User $user, int $suc): void
    {
        if ($this->mapa || ! $this->hay('productos')) {
            return;
        }
        $todos = Producto::where('id_empresa_negocio', $user->id_empresa_negocio)->get();
        $porNombre = $todos->keyBy(fn ($p) => self::clave($p->pronom).'|'.(int) $p->promocion);
        $porCodigo = $todos->keyBy(fn ($p) => self::clave($p->procod));
        foreach ($this->productosDeSucursal($this->src('productos'), $suc)->get() as $a) {
            $tipo = self::TIPOS[(int) self::v($a, 'promocion', 0)] ?? 0;
            // Con nombres repetidos (migración) se reconoce por su código: el mismo, o A{IdProducto} si estaba ocupado
            $codigo = self::clave(self::v($a, 'procod', ''));
            $porSuCodigo = self::nombresRepetidos()
                ? ($porCodigo[self::clave('A'.$a->IdProducto)] ?? (isset($porCodigo[$codigo]) && self::clave($porCodigo[$codigo]->pronom) === self::clave($a->pronom) ? $porCodigo[$codigo] : null))
                : null;
            if ($p = $porSuCodigo ?? $porNombre[self::clave($a->pronom).'|'.$tipo] ?? null) {
                $this->mapa[$a->IdProducto] = $p;
            }
        }
    }

    // ---------- Historial ----------
    private function historial(User $user, int $suc, array $opc = []): void
    {
        $this->relacionarProductos($user, $suc);
        $historial = new Historial($user,
            fn (string $t) => $this->src($t),
            fn (string $t) => $this->hay($t),
            fn ($q, string $t) => $this->deSucursal($q, $t, $suc),
            fn (string $t) => $this->aviso($t),
            $this->mapa,
            ['almacen' => (int) ($opc['almacen'] ?? 0) ?: ($this->almacenes($suc)[0]['id'] ?? null),
                'negocio' => $this->hay('empresa_negocios') ? $this->src('empresa_negocios')->where('id_empresa_negocio', $suc)->first() : null],
        );
        $r = $historial->importar();
        $this->productosKardex = $historial->productosKardex;

        $this->reporte['historial'] = ['creados' => $r['ventas'] + $r['compras'], 'actualizados' => 0, 'omitidos' => $r['repetidos'],
            'ventas' => $r['ventas'], 'compras' => $r['compras'], 'cuentas' => $r['cuentas'], 'guias' => $r['guias'],
            'turnos' => $r['turnos'], 'proformas' => $r['proformas'], 'gastos' => $r['gastos'], 'kardex' => $r['kardex']];
        $this->aviso("Historial: {$r['ventas']} comprobantes con {$r['detalle']} líneas y {$r['medios']} pagos; {$r['compras']} compras; {$r['cuentas']} cuentas por cobrar/pagar; {$r['guias']} guías de remisión"
            .($r['repetidos'] ? "; {$r['repetidos']} ya estaban (no se duplicaron)." : '.'));
    }

    // ---------- Clientes y proveedores ----------
    /**
     * Usuarios con su empleado, rol y módulos. La contraseña se copia tal cual (mismo cifrado de Laravel):
     * cada uno entra con la misma clave del sistema antiguo. Los usuarios que ya existen aquí no se tocan.
     */
    /**
     * Credenciales que no son de la empresa: las de prueba que traía de fábrica el sistema antiguo (FACTURA1), las de la
     * beta de SUNAT (MODDATOS) y la que pone el sistema nuevo mientras no se configura (TUSHPA01).
     */
    private const CREDENCIALES_DE_PRUEBA = ['FACTURA1', 'MODDATOS', 'TUSHPA01'];

    private static function sinPoner(mixed $valor): bool
    {
        $valor = strtoupper(trim((string) $valor));

        return $valor === '' || in_array($valor, self::CREDENCIALES_DE_PRUEBA, true);
    }

    /**
     * Credenciales SUNAT de la empresa (Mantenimiento › Empresas): usuario secundario y clave SOL, API SUNAT y la
     * contraseña del certificado. Solo del mismo RUC, solo llena lo que aquí está vacío (lo ya puesto no se pisa) y nunca
     * las credenciales de prueba que el sistema antiguo traía de fábrica. Las claves se guardan cifradas.
     */
    private function credenciales(User $user, int $suc): void
    {
        if (! $this->hay('empresa')) {
            $this->aviso('El respaldo no tiene la tabla empresa: no hay credenciales SUNAT que importar.');

            return;
        }
        if (! $this->mismoRuc($user, $suc)) {
            $this->aviso('Credenciales SUNAT NO importadas: el respaldo es de otro RUC.');
            $this->sumar('credenciales', 'omitidos');

            return;
        }
        $antigua = $this->src('empresa')->where('IdEmpresa', $user->IdEmpresa)->first();
        $empresa = Empresa::find($user->IdEmpresa);
        if (! $antigua || ! $empresa) {
            $this->aviso('Credenciales SUNAT: el respaldo no tiene la empresa '.$user->IdEmpresa.'.');

            return;
        }
        // Las mismas reglas que al cambiarlas a mano: solo desde un equipo de confianza. En segundo plano (cola) no hay
        // equipo: eso se revisó al lanzar la importación (ImportarAntiguoController::ejecutar)
        if (! app()->runningInConsole()) {
            Dispositivos::exigirConfianza('cambiar las credenciales de SUNAT');
        }

        $campos = ['wsusuario' => 'Usuario secundario SOL', 'claveSunat' => 'Clave SOL', 'client_id' => 'ID de la API SUNAT',
            'client_secret' => 'Clave de la API SUNAT', 'passcert' => 'Contraseña del certificado'];
        $traidos = [];
        $antes = [];
        foreach ($campos as $col => $nombre) {
            $valor = trim((string) self::v($antigua, $col, ''));
            if (self::sinPoner($valor) || ! Schema::hasColumn('empresa', $col)) {
                continue;
            }
            if (! self::sinPoner($empresa->{$col})) {
                $this->sumar('credenciales', 'omitidos');

                continue;   // ya está puesta aquí: no se pisa
            }
            $antes[$col] = $empresa->{$col};
            $empresa->{$col} = $col === 'wsusuario' ? strtoupper($valor) : $valor;
            $traidos[$col] = $nombre;
        }
        if (! $traidos) {
            $this->aviso('Credenciales SUNAT: no había nada nuevo que traer (ya estaban puestas o el sistema antiguo no las tenía).');

            return;
        }
        $empresa->save();
        $this->sumar('credenciales', 'actualizados', count($traidos));
        Bitacora::registrar('config.empresa', 'Importó del sistema antiguo las credenciales SUNAT: '.implode(', ', $traidos),
            Bitacora::diferencias($antes, array_intersect_key($empresa->getAttributes(), $traidos), $traidos));
        $this->aviso('Credenciales SUNAT importadas: '.implode(', ', $traidos).'. Solo falta subir el certificado (.pfx) en Mantenimiento › Empresas'
            .(isset($traidos['passcert']) ? ' (su contraseña ya está puesta).' : '.')
            .((string) self::v($antigua, 'produccion', '') === '1' ? ' En el sistema antiguo enviaba en PRODUCCIÓN: cámbialo a producción después de subir el certificado.' : ''));
    }

    private function usuarios(User $user, int $suc): void
    {
        if (! $this->hay('users')) {
            $this->aviso('El respaldo no tiene la tabla users: vuelve a subir el SQL completo para importar usuarios.');

            return;
        }
        $nuevaSuc = (int) $user->id_empresa_negocio;
        $existentes = DB::table('users')->pluck('email')->map(fn ($e) => mb_strtolower(trim($e)))->flip();
        $roles = $this->hay('role_user') ? $this->src('role_user')->pluck('role_id', 'user_IdUsuario') : collect();
        $empleados = $this->hay('empleado') ? $this->src('empleado')->get()->keyBy('emp_id') : collect();
        $colsEmp = array_flip(Schema::getColumnListing('empleado'));
        // Rol nuevo: administrador, caja, mozo o vendedor; el controlador logístico (7) es el almacenero; los demás, caja
        $hayRol = DB::table('roles')->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $rolDe = fn ($r) => match (true) {
            in_array((int) $r, [2, 4, 8], true) => (int) $r,
            (int) $r === 5 && isset($hayRol[5]) => 5,
            (int) $r === 7 && isset($hayRol[17]) => 17,
            default => 4,
        };
        // Solo el menú que tiene la empresa (el de su administrador principal, elegido en el panel): el administrador
        // importado recibe ese menú y los demás, lo de su rol que esté en él. "Inicio" siempre.
        $menuEmpresa = MenusUsuarios::deLaEmpresa();
        $modulos = Modulo::orderBy('mod_id')->when($menuEmpresa, fn ($q) => $q->whereIn('mod_id', $menuEmpresa))->get();
        $presets = [2 => $modulos->pluck('mod_id')->all()];
        foreach (UsuarioController::PRESETS as $rol => $nombres) {
            $presets[$rol] = $modulos->whereIn('mod_nom', $nombres)->pluck('mod_id')->all();
        }
        $inicio = Modulo::where('mod_url', '/inicio')->value('mod_id');

        foreach ($this->deSucursal($this->src('users'), 'users', $suc)->orderBy('IdUsuario')->get() as $a) {
            $email = mb_substr(trim((string) self::v($a, 'email', '')), 0, 100);
            if ($email === '') {
                $this->sumar('usuarios', 'omitidos');

                continue;
            }
            if (isset($existentes[mb_strtolower($email)])) {
                // Ya existe: solo se completa el código del mozo si se importó antes sin él
                $codigo = trim((string) self::v($a, 'codigo_movil', ''));
                if (ctype_digit($codigo) && strlen($codigo) <= 8 && DB::table('users')->where('email', $email)->whereNull('codigo_movil')->update(['codigo_movil' => $codigo])) {
                    $this->sumar('usuarios', 'actualizados');

                    continue;
                }
                $this->sumar('usuarios', 'omitidos');
                $this->aviso("El usuario {$email} ya existe en el sistema nuevo: no se modificó.");

                continue;
            }
            $rol = $rolDe($roles[$a->IdUsuario] ?? 4);

            // Empleado (datos personales para asistencia y planilla)
            $e = $empleados[self::v($a, 'emp_id', 0)] ?? null;
            $emp = ['id_empresa_negocio' => $nuevaSuc, 'rol_id' => $rol, 'created_at' => now(), 'updated_at' => now()];
            foreach (['emp_nom', 'emp_ape_pat', 'emp_ape_mat', 'emp_dir', 'emp_tel', 'emp_cel', 'sex_cod', 'emp_cor', 'emp_est', 'emp_num_doc', 'tdicod', 'est_cod', 'emp_fec_nac'] as $c) {
                $v = $e ? self::v($e, $c) : null;
                if (isset($colsEmp[$c]) && $v !== null && ! (is_string($v) && str_starts_with($v, '0000-00-00'))) {
                    $emp[$c] = $v;
                }
            }
            $emp['emp_nom'] ??= mb_substr((string) self::v($a, 'name', $email), 0, 255);
            $empId = DB::table('empleado')->insertGetId($emp);

            $hash = (string) self::v($a, 'password', '');
            $valido = preg_match('/^\$2[aby]\$\d{2}\$/', $hash) === 1;
            $nuevoId = DB::table('users')->insertGetId([
                'name' => mb_substr((string) self::v($a, 'name', $email), 0, 100),
                'apeusu' => mb_substr(trim((string) self::v($a, 'apeusu', '')) ?: $email, 0, 100),
                'email' => $email,
                'password' => $valido ? $hash : Hash::make(Str::random(24)),
                'estusu' => (string) self::v($a, 'estusu', '1') === '1' ? 1 : 0,
                'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc, 'emp_id' => $empId,
                // Código con el que el mozo entra desde la tablet o el celular (desde 1 dígito)
                'codigo_movil' => preg_match('/^\d{1,8}$/', trim((string) self::v($a, 'codigo_movil', ''))) ? trim((string) self::v($a, 'codigo_movil')) : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('role_user')->insert(['role_id' => $rol, 'user_IdUsuario' => $nuevoId, 'id_empresa_negocio' => $nuevaSuc]);
            foreach (array_unique(array_filter(array_merge($presets[$rol] ?? [], [$inicio]))) as $mod) {
                DB::table('modulos_usuario')->insert(['user_IdUsuario' => $nuevoId, 'mod_id' => $mod, 'created_at' => now(), 'updated_at' => now()]);
            }
            if (! $valido) {
                $this->aviso("El usuario {$email} no tenía una contraseña compatible: pónle una nueva en Usuarios.");
            }
            $existentes[mb_strtolower($email)] = true;
            $this->sumar('usuarios', 'creados');
        }
    }

    private function clientes(User $user, ?string $rucAntiguo): void
    {
        if (! $this->hay('cliente')) {
            return;
        }
        $tipos = DB::table('tipo_documento_identidad')->pluck('tdicod')->map(fn ($t) => (string) $t)->all();
        $existentes = array_fill_keys(DB::table('cliente')->where('rucemp', $user->IdEmpresa)->pluck('clinum')->all(), true);
        $nuevos = [];
        $vistos = [];
        // Facturación mensual (venta masiva): comprobante, mensual y monto del sistema antiguo
        $mensualDe = function (object $c) {
            $comp = (string) self::v($c, 'comprobante', '');

            return [
                'comprobante' => in_array($comp, ['01', '03', '13'], true) ? $comp : null,
                'mensual' => (int) self::v($c, 'mensual', 0) === 1,
                'monto' => round((float) self::v($c, 'monto', 0), 2),
            ];
        };

        $this->src('cliente')
            ->when($rucAntiguo && $this->col('cliente', 'rucemp'), fn ($q) => $q->where(fn ($w) => $w->where('rucemp', $rucAntiguo)->orWhere('rucemp', '')->orWhereNull('rucemp')))
            ->orderBy('clicod')->chunk(1000, function ($filas) use (&$existentes, &$nuevos, &$vistos, $tipos, $user, $mensualDe) {
                foreach ($filas as $c) {
                    $num = preg_replace('/\s+/', '', (string) self::v($c, 'clinum', ''));
                    $nom = mb_substr(self::clave(self::v($c, 'clinom', '')), 0, 200);
                    // El mismo documento dos veces en el sistema antiguo: queda el primero (un cliente = una fila)
                    if ($num !== '' && isset($vistos[$num])) {
                        if ((int) self::v($c, 'mensual', 0) === 1) {
                            $this->aviso("Cliente {$nom} ({$num}) está repetido en el sistema antiguo con otro monto mensual (S/ "
                                .number_format((float) self::v($c, 'monto', 0), 2).'); se dejó el primero. Revísalo en Venta Masiva.');
                        }
                        $this->sumar('clientes', 'omitidos');

                        continue;
                    }
                    $vistos[$num] = true;
                    if ($num !== '' && isset($existentes[$num]) && (int) self::v($c, 'mensual', 0) === 1) {
                        // Ya existe: solo se completa su facturación mensual
                        DB::table('cliente')->where('rucemp', $user->IdEmpresa)->where('clinum', $num)->update($mensualDe($c));
                        $this->sumar('clientes', 'actualizados');

                        continue;
                    }
                    if ($num === '' || $num === '00000000' || $nom === '' || isset($existentes[$num])) {
                        $this->sumar('clientes', 'omitidos');

                        continue;
                    }
                    $td = (string) self::v($c, 'tdicod', '');
                    $td = in_array($td, $tipos, true) ? $td : (strlen($num) === 11 ? '6' : '1');
                    $existentes[$num] = true;
                    $nuevos[] = [
                        'tdicod' => $td, 'clinum' => mb_substr($num, 0, 20), 'clinom' => $nom, 'rucemp' => $user->IdEmpresa,
                        'clidir' => mb_substr(trim((string) self::v($c, 'clidir', '')) ?: '--', 0, 200),
                        'clicor' => mb_substr((string) self::v($c, 'clicor', ''), 0, 50) ?: null,
                        'telefono' => mb_substr((string) self::v($c, 'telefono', ''), 0, 20) ?: null,
                        'cliest' => 'Activo',
                    ] + $mensualDe($c);
                    if (count($nuevos) >= 500) {
                        DB::table('cliente')->insert($nuevos);
                        $this->sumar('clientes', 'creados', count($nuevos));
                        $nuevos = [];
                    }
                }
            });
        if ($nuevos) {
            DB::table('cliente')->insert($nuevos);
            $this->sumar('clientes', 'creados', count($nuevos));
        }
    }

    private function proveedores(User $user, ?string $rucAntiguo): void
    {
        if (! $this->hay('proveedor')) {
            return;
        }
        $existentes = array_fill_keys(DB::table('proveedor')->where('IdEmpresa', $user->IdEmpresa)->pluck('prov_ruc')->all(), true);
        $q = $this->src('proveedor')->when($rucAntiguo && $this->col('proveedor', 'IdEmpresa'), fn ($q) => $q->where('IdEmpresa', $rucAntiguo));
        foreach ($q->orderBy('prov_id')->get() as $p) {
            $ruc = preg_replace('/\s+/', '', (string) self::v($p, 'prov_ruc', ''));
            $raz = self::clave(self::v($p, 'prov_raz', ''));
            if ($ruc === '' || $raz === '' || isset($existentes[$ruc])) {
                $this->sumar('proveedores', 'omitidos');

                continue;
            }
            $existentes[$ruc] = true;
            DB::table('proveedor')->insert([
                'tdicod' => self::v($p, 'tdicod') ?: (strlen($ruc) === 11 ? '6' : '1'), 'prov_ruc' => mb_substr($ruc, 0, 11),
                'prov_raz' => mb_substr($raz, 0, 255), 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $user->id_empresa_negocio,
                'prov_dir' => self::v($p, 'prov_dir') ?: '--', 'prov_cor' => self::v($p, 'prov_cor'),
                'prov_num_con' => self::v($p, 'prov_num_con'), 'prov_con' => self::v($p, 'prov_con'), 'prov_est' => '1',
            ]);
            $this->sumar('proveedores', 'creados');
        }
    }

    // ---------- Medios de pago y formas de pago ----------
    private function medios(User $user, int $suc, ?string $rucAntiguo): void
    {
        $nuevaSuc = $user->id_empresa_negocio;
        if ($this->hay('medios_pagos')) {
            $existentes = DB::table('medios_pagos')->where('id_empresa_negocio', $nuevaSuc)->pluck('nom_med_pag')->map(fn ($n) => self::clave($n))->flip();
            $q = $this->deSucursal($this->src('medios_pagos'), 'medios_pagos', $suc)
                ->when($rucAntiguo && $this->col('medios_pagos', 'IdEmpresa'), fn ($q) => $q->where(fn ($w) => $w->where('IdEmpresa', $rucAntiguo)->orWhereNull('IdEmpresa')));
            foreach ($q->get() as $m) {
                $nom = mb_substr(self::clave($m->nom_med_pag), 0, 255);
                // El medio ya existe aquí (TARJETA, por ejemplo): toma la comisión que cobraba, si no tiene una puesta
                if (isset($existentes[$nom]) && (float) self::v($m, 'comision', 0) > 0) {
                    DB::table('medios_pagos')->where('id_empresa_negocio', $nuevaSuc)->whereRaw('UPPER(TRIM(nom_med_pag)) = ?', [$nom])
                        ->where(fn ($w) => $w->whereNull('comision')->orWhere('comision', 0))->update(['comision' => self::v($m, 'comision')]);
                }
                if ($nom === '' || isset($existentes[$nom])) {
                    $this->sumar('medios', 'omitidos');

                    continue;
                }
                $existentes[$nom] = true;
                DB::table('medios_pagos')->insert([
                    'nom_med_pag' => $nom, 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc,
                    'comision' => self::v($m, 'comision'), 'predeterminado' => '0',
                    'cod_sunat' => self::v($m, 'cod_sunat'), 'tipo_medio' => self::v($m, 'tipo_medio'),
                ]);
                $this->sumar('medios', 'creados');
            }
        }

        if ($this->hay('credito_dias')) {
            $existentes = DB::table('credito_dias')->where('id_empresa_negocio', $nuevaSuc)->pluck('cre_dia_nom')->map(fn ($n) => self::clave($n))->flip();
            foreach ($this->deSucursal($this->src('credito_dias'), 'credito_dias', $suc)->get() as $c) {
                $nom = mb_substr(self::clave($c->cre_dia_nom), 0, 255);
                if ($nom === '' || isset($existentes[$nom])) {
                    $this->sumar('medios', 'omitidos');

                    continue;
                }
                $existentes[$nom] = true;
                DB::table('credito_dias')->insert([
                    'cre_dia_nom' => $nom, 'cre_dia_fac' => (int) self::v($c, 'cre_dia_fac', 0),
                    'cre_dia_tip' => self::v($c, 'cre_dia_tip') ?: 'PERSONALIZADO',
                    'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc,
                ]);
                $this->sumar('medios', 'creados');
            }
        }
    }

    // ---------- Pisos y mesas ----------
    /**
     * Impresoras y ticketeras del sistema antiguo (misma tabla configuracion_impresoras): la compartida de la PC de caja
     * ("PC/IMPRESORA") o la de red (IP). Además, la impresora de cada categoría (comandas de cocina o bar) y la de cada
     * cajero (terminal). Lo que ya está configurado en el sistema nuevo no se cambia.
     */
    private function impresoras(User $user, int $suc): void
    {
        if (! $this->hay('configuracion_impresoras')) {
            return;
        }
        $nuevaSuc = (int) $user->id_empresa_negocio;
        $normal = fn ($t) => mb_strtoupper(str_replace('\\', '/', trim((string) $t, " \t\\/")));
        $existentes = DB::table('configuracion_impresoras')->where('id_empresa_negocio', $nuevaSuc)->get();
        $porRuta = $existentes->keyBy(fn ($i) => $normal($i->ruta))->map(fn ($i) => (int) $i->Id)->all();
        $hayPredeterminada = $existentes->contains(fn ($i) => (int) $i->predeterminado === 1);
        $mapa = [];

        foreach ($this->deSucursal($this->src('configuracion_impresoras'), 'configuracion_impresoras', $suc)->orderBy('Id')->get() as $a) {
            $ruta = mb_substr(trim((string) self::v($a, 'ruta', '')), 0, 100);
            if ($ruta === '' || preg_match('/["<>|*?]/', $ruta)) {
                $this->sumar('impresoras', 'omitidos');
                $this->aviso('La impresora "'.self::v($a, 'descripcion', 'sin nombre').'" no tenía una ruta válida: configúrala en Impresoras.');

                continue;
            }
            if (isset($porRuta[$normal($ruta)])) {
                $mapa[$a->Id] = $porRuta[$normal($ruta)];
                $this->sumar('impresoras', 'omitidos');

                continue;
            }
            // Una IP (192.168.1.50 o 192.168.1.50:9100) es de red; lo demás, compartida desde una PC
            $red = preg_match('/^\d{1,3}(\.\d{1,3}){3}(:\d{2,5})?$/', $ruta) === 1;
            $columnas = (int) self::v($a, 'columnas', 42);
            $predeterminada = ! $hayPredeterminada && in_array((string) self::v($a, 'predeterminado', '0'), ['1', 'SI', 'S'], true);
            $id = DB::table('configuracion_impresoras')->insertGetId([
                'descripcion' => mb_substr(mb_strtoupper(trim((string) self::v($a, 'descripcion', ''))) ?: 'IMPRESORA '.$a->Id, 0, 30),
                'ruta' => $ruta, 'tip_conex_imp' => $red ? 'RED' : 'COMPARTIDO', 'columnas' => in_array($columnas, [32, 42, 48], true) ? $columnas : 42,
                'diseno' => 'CLASICO', 'abrir_cajon' => (int) (bool) self::v($a, 'abrir_cajon', 0), 'activo' => 1, 'predeterminado' => (int) $predeterminada,
                'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc,
            ]);
            $hayPredeterminada = $hayPredeterminada || $predeterminada;
            $mapa[$a->Id] = $porRuta[$normal($ruta)] = $id;
            $this->sumar('impresoras', 'creados');
        }
        if (! $mapa) {
            return;
        }
        if (! $hayPredeterminada) {
            DB::table('configuracion_impresoras')->where('Id', reset($mapa))->update(['predeterminado' => 1]);
        }

        // Comandas: la impresora de cada categoría (solo donde el sistema nuevo aún no tiene una)
        if ($this->col('categorias', 'impresora')) {
            if (! $this->mapaCat) {
                $this->cargarMapaCategorias($user, $suc, false);
            }
            foreach ($this->src('categorias')->whereNotNull('impresora')->get(['cat_id', 'impresora']) as $c) {
                if (isset($this->mapaCat[$c->cat_id], $mapa[$c->impresora])) {
                    DB::table('categorias')->where('cat_id', $this->mapaCat[$c->cat_id])->whereNull('impresora')->update(['impresora' => $mapa[$c->impresora]]);
                }
            }
        }
        // La impresora de cada cajero (por su usuario, que se importa con el mismo correo)
        if ($this->hay('users') && $this->col('users', 'terminal')) {
            foreach ($this->deSucursal($this->src('users'), 'users', $suc)->whereNotNull('terminal')->get(['email', 'terminal']) as $u) {
                if (isset($mapa[$u->terminal]) && trim((string) $u->email) !== '') {
                    DB::table('users')->where('email', trim((string) $u->email))->whereNull('terminal')->update(['terminal' => $mapa[$u->terminal]]);
                }
            }
        }
        $this->aviso('Impresoras: para que impriman, instala el agente de impresión (Impresoras › Descargar instalador) en la PC que tiene cada impresora compartida.');
    }

    private function mesas(User $user, int $suc): void
    {
        if (! $this->hay('pisos') && ! $this->hay('mesas')) {
            return;
        }
        $nuevaSuc = $user->id_empresa_negocio;
        $mapaPisos = [];
        if ($this->hay('pisos')) {
            $pisos = DB::table('pisos')->where('id_empresa_negocio', $nuevaSuc)->get()->keyBy(fn ($p) => self::clave($p->pis_nom));
            foreach ($this->deSucursal($this->src('pisos'), 'pisos', $suc)->get() as $p) {
                $nom = mb_substr(self::clave($p->pis_nom), 0, 255);
                if (isset($pisos[$nom])) {
                    $mapaPisos[$p->pis_id] = $pisos[$nom]->pis_id;

                    continue;
                }
                $mapaPisos[$p->pis_id] = DB::table('pisos')->insertGetId(['pis_nom' => $nom, 'emp_id' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc]);
                $pisos[$nom] = (object) ['pis_id' => $mapaPisos[$p->pis_id]];
                $this->sumar('mesas', 'creados');
            }
        }
        if ($this->hay('mesas')) {
            $mesas = DB::table('mesas')->where('id_empresa_negocio', $nuevaSuc)->get()->keyBy(fn ($m) => self::clave($m->mes_nom).'|'.$m->pis_id);
            foreach ($this->deSucursal($this->src('mesas'), 'mesas', $suc)->get() as $m) {
                $piso = $mapaPisos[self::v($m, 'pis_id')] ?? null;
                $k = self::clave($m->mes_nom).'|'.$piso;
                if (self::clave($m->mes_nom) === '' || isset($mesas[$k])) {
                    $this->sumar('mesas', 'omitidos');

                    continue;
                }
                DB::table('mesas')->insert(['mes_nom' => mb_substr(self::clave($m->mes_nom), 0, 255), 'mes_est' => 'Libre',
                    'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $nuevaSuc, 'pis_id' => $piso]);
                $mesas[$k] = true;
                $this->sumar('mesas', 'creados');
            }
        }
    }

    // ---------- Imágenes ----------
    /**
     * Índice de imágenes de un ZIP por nombre de archivo (sin carpetas, sin mayúsculas).
     * Devuelve una función nombre => contenido; no extrae nada al disco (evita rutas maliciosas dentro del ZIP).
     */
    private function indiceImagenes(?string $zip): ?\Closure
    {
        if (! $zip || ! is_file($zip)) {
            return null;
        }
        $z = new \ZipArchive;
        if ($z->open($zip) !== true) {
            $this->aviso('No se pudo abrir el ZIP de imágenes.');

            return null;
        }
        $indice = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nombre = $z->getNameIndex($i);
            $base = mb_strtolower(basename(str_replace('\\', '/', $nombre)));
            if (in_array(pathinfo($base, PATHINFO_EXTENSION), self::IMAGENES, true)) {
                $indice[$base] ??= $i;
            }
        }

        return function (string $archivo) use ($z, $indice) {
            $base = mb_strtolower(basename(str_replace('\\', '/', $archivo)));

            return isset($indice[$base]) ? $z->getFromIndex($indice[$base]) : null;
        };
    }
}

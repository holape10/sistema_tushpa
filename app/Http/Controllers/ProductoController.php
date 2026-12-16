<?php

namespace App\Http\Controllers;

use App\Models\Almacen;
use App\Models\Categoria;
use App\Models\Combo;
use App\Models\Producto;
use App\Models\ProductoPrecioDinamico;
use App\Models\ProductoPresentacion;
use App\Models\Subcategoria;
use App\Models\UnidadMedida;
use App\Support\Antiguo\Importador;
use App\Support\AvisosCelular;
use App\Support\Bitacora;
use App\Support\Buscar;
use App\Support\Excel;
use App\Support\ExcelLector;
use App\Support\Farmacia;
use App\Support\ImagenProducto;
use App\Support\Kardex;
use App\Support\KardexSunat;
use App\Support\Recetas;
use App\Support\Rubros;
use App\Support\Seguridad\Dispositivos;
use App\Support\Unidades;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class ProductoController extends Controller
{
    public function index(Request $request)
    {
        $sucursal = Auth::user()->id_empresa_negocio;
        $q = trim($request->get('q'));
        // (string): el formulario manda "tipo=" vacío y Laravel lo vuelve null; sin esto se filtraba promocion IS NULL
        $tipo = (string) $request->get('tipo', '');

        $productos = Producto::where('productos.id_empresa_negocio', $sucursal)
            ->leftJoin('categorias as cb', 'cb.cat_id', '=', 'productos.cat_id')->select('productos.*')
            // Stock de todos los almacenes de la sucursal (solo cuenta en productos e insumos)
            ->selectSub(fn ($s) => $s->from('producto_stock as ps')->whereColumn('ps.IdProducto', 'productos.IdProducto')
                ->where('ps.id_empresa_negocio', $sucursal)->selectRaw('SUM(ps.stock)'), 'stock_total')
            // Por palabras, sin tildes: "cafe leche" encuentra CAFÉ CON LECHE; también por categoría o código
            ->tap(fn ($query) => Buscar::palabras($query, $q, ['productos.pronom', 'cb.cat_nom'], ['productos.procod', 'productos.codigo_barra']))
            ->when($tipo !== '', fn ($query) => $query->where('productos.promocion', $tipo))
            ->orderBy('productos.pronom')
            ->paginate(100)
            ->withQueryString();

        $almacenes = Almacen::where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get();
        // Para «Ajustar stock» (solo el administrador): el stock de cada producto de la página en cada almacén
        $stockPorAlmacen = Auth::user()->esAdmin()
            ? DB::table('producto_stock')->whereIn('IdProducto', $productos->pluck('IdProducto'))->whereIn('id_almacen', $almacenes->pluck('id_almacen'))
                ->get(['IdProducto', 'id_almacen', 'stock'])->groupBy('IdProducto')
                ->map(fn ($filas) => $filas->mapWithKeys(fn ($f) => [(int) $f->id_almacen => (float) $f->stock]))->all()
            : [];

        return view('empresas.productos.index', compact('productos', 'q', 'tipo', 'almacenes', 'stockPorAlmacen'));
    }

    public function create()
    {
        $sucursal = Auth::user()->id_empresa_negocio;
        $categorias = Categoria::where('id_empresa_negocio', $sucursal)->get();
        $subcategorias = Subcategoria::where('id_empresa_negocio', $sucursal)->get();
        $unidades = Unidades::delRubro(UnidadMedida::orderBy('umenom')->get());

        // para armar combos: productos y preparados ya existentes
        $itemsParaCombo = Producto::where('id_empresa_negocio', $sucursal)
            ->whereIn('promocion', [0, 2]) // solo Producto y Preparado entran a un combo
            ->orderBy('pronom')->get();
        // Para el stock inicial (solo al crear): el predeterminado primero
        $almacenes = Almacen::where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->orderBy('descripcion')->get(['id_almacen', 'descripcion']);

        $codigosSunat = KardexSunat::codigosUsados((int) $sucursal);

        return view('empresas.productos.create', compact('categorias', 'subcategorias', 'unidades', 'itemsParaCombo', 'almacenes', 'codigosSunat'));
    }

    /** Reglas comunes de crear y editar; el precio de venta no aplica a insumos (no se venden) */
    /** Sin precio de compra, el insumo cuenta como gratis en las recetas y el food cost sale más bajo de lo real */
    private const MENSAJE_COSTO = [
        'costo.required' => 'Escribe el precio de compra del insumo (en la unidad que elegiste): sin él, el food cost de las recetas no es real.',
        'costo.gt' => 'Escribe el precio de compra del insumo (en la unidad que elegiste): sin él, el food cost de las recetas no es real.',
    ];

    /** El mismo medicamento (código DIGEMID) no se crea dos veces en la sucursal: el stock quedaría partido en dos */
    private function errorDigemidRepetido(Request $request, ?Producto $producto): ?string
    {
        $codigo = trim((string) $request->codigo_digemid);
        if ($codigo === '' || ($producto && trim((string) $producto->codigo_digemid) === $codigo)) {
            return null;
        }
        $otro = Farmacia::yaCreados((int) Auth::user()->id_empresa_negocio, [$codigo], $producto?->IdProducto)[$codigo] ?? null;

        return $otro ? "Ya tienes este medicamento: {$otro['nombre']}. Edítalo en vez de crear otro." : null;
    }

    /** Datos de botica (principio activo, laboratorio…): solo si el formulario los trae, para no borrarlos desde otro lado */
    private function datosBotica(Request $request): array
    {
        return $request->has('principio_activo') ? Farmacia::camposProducto($request->all(), (string) Auth::user()->IdEmpresa) : [];
    }

    /** Precio 2 o 3: vacío o 0 = sin ese precio; los insumos y lo que no se vende no lo llevan */
    private static function precioExtra($valor, int $tipo): ?float
    {
        return in_array($tipo, [4, 8], true) || ! is_numeric($valor) || (float) $valor <= 0 ? null : round((float) $valor, 2);
    }

    /** Desde cuántas unidades se cobra solo el Precio x Mayor (solo si hay Precio x Mayor) */
    private static function mayorDesde(Request $request, int $tipo): array
    {
        if (! Schema::hasColumn('productos', 'mayor_desde')) {
            return [];
        }
        $desde = self::precioExtra($request->precio2, $tipo) !== null && is_numeric($request->mayor_desde) && (float) $request->mayor_desde > 0
            ? round((float) $request->mayor_desde, 3) : null;

        return ['mayor_desde' => $desde];
    }

    /**
     * Sin precio de venta propio: insumos (no se venden) y lo que se vende solo por sus presentaciones (caja, pack,
     * unidad…), como los productos que llegan con precio 0 y sus presentaciones con precio.
     */
    private function sinPrecioVenta(Request $request, int $tipo): bool
    {
        return in_array($tipo, [4, 8], true)
            || collect($request->presentaciones ?? [])->contains(fn ($x) => is_array($x) && (float) ($x['precio'] ?? 0) > 0);
    }

    private function reglas(bool $sinPrecioVenta, bool $esInsumo = false): array
    {
        return [
            'pronom' => 'required|string|max:150',
            'descripcion' => 'nullable|string|max:255',
            'propun' => $sinPrecioVenta ? 'nullable|numeric|min:0' : 'required|numeric|min:0.01',
            'precio2' => 'nullable|numeric|min:0|max:999999',
            'mayor_desde' => 'nullable|numeric|min:1|max:99999',
            'precio3' => 'nullable|numeric|min:0|max:999999',
            'costo' => $esInsumo ? 'required|numeric|gt:0' : 'nullable|numeric|min:0',
            'debe' => 'nullable|string|min:4|max:12|regex:/^[0-9A-Za-z]+$/',
            'haber' => 'nullable|string|min:4|max:12|regex:/^[0-9A-Za-z]+$/',
            'codigo_barra' => 'nullable|string|max:50',
            'procod' => 'nullable|string|max:20',
            // Kardex SUNAT (PLE 12.1 / 13.1)
            'unspsc' => ['nullable', 'regex:'.KardexSunat::REGLA_CODIGO],
            'tipo_existencia' => 'nullable|in:'.implode(',', array_keys(KardexSunat::TIPOS_EXISTENCIA)),
            'umecod' => 'nullable|exists:unidad_medida,umecod',
            'ume_equivalente' => 'nullable|exists:unidad_medida,umecod',
            'factor_equivalente' => 'nullable|required_with:ume_equivalente|numeric|min:0.0001|max:99999999',
            // Fotos del celular de hasta 8 MB: al guardarse se achican a unos pocos KB
            'imagen' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:8192',
            'fotos_extra' => 'nullable|array|max:'.(Producto::MAX_IMAGENES - 1),
            'fotos_extra.*' => 'image|mimes:jpg,jpeg,png,webp|max:8192',
            'quitar_extra' => 'nullable|array',
            'presentaciones' => 'nullable|array|max:20',
            'presentaciones.*.id' => 'nullable|integer',
            'presentaciones.*.umecod' => 'required|exists:unidad_medida,umecod',
            'presentaciones.*.nombre' => 'nullable|string|max:60',
            'presentaciones.*.factor' => 'required|numeric|min:0.001|max:999999',
            'presentaciones.*.precio' => 'required|numeric|min:0.01|max:999999',
            'presentaciones.*.precio2' => 'nullable|numeric|min:0|max:999999',
            'presentaciones.*.precio3' => 'nullable|numeric|min:0|max:999999',
            'presentaciones.*.costo' => 'nullable|numeric|min:0|max:999999',
            'presentaciones.*.codigo_barra' => 'nullable|string|max:50',
            'precios' => 'nullable|array|max:50',
            'precios.*.dia' => 'required|integer|between:0,7',
            'precios.*.hora_inicio' => 'required|date_format:H:i',
            'precios.*.hora_fin' => 'required|date_format:H:i',
            'precios.*.precio' => 'required|numeric|min:0.01|max:999999',
        ];
    }

    private const NOMBRES = [
        'pronom' => 'Nombre del producto', 'unspsc' => 'Código de existencia (8 dígitos UNSPSC o 16 del CUBSO)', 'tipo_existencia' => 'Tipo de existencia', 'debe' => 'Cuenta Debe', 'haber' => 'Cuenta Haber', 'propun' => 'Precio de venta', 'precio2' => 'Precio x Mayor', 'precio3' => 'Precio Especial', 'promocion' => 'Tipo', 'codigo_barra' => 'Código de barras',
        'ume_equivalente' => 'Unidad equivalente', 'factor_equivalente' => 'Factor de equivalencia', 'imagen' => 'Imagen', 'fotos_extra' => 'Más fotos', 'fotos_extra.*' => 'Foto',
        'presentaciones.*.umecod' => 'Unidad de la presentación', 'presentaciones.*.factor' => 'Factor de la presentación',
        'presentaciones.*.precio' => 'Precio de la presentación', 'presentaciones.*.codigo_barra' => 'Código de barras de la presentación',
        'precios.*.dia' => 'Día del precio dinámico', 'precios.*.hora_inicio' => 'Hora inicio del precio dinámico',
        'precios.*.hora_fin' => 'Hora fin del precio dinámico', 'precios.*.precio' => 'Precio especial',
    ];

    /**
     * El código interno identifica al producto: no puede repetirse en la sucursal (ni ser el código de barras de otro
     * producto o presentación, porque las cajas buscan por ambos). El nombre sí puede repetirse. Al editar solo se revisa
     * si cambió el código: los repetidos que ya existían (importados) se siguen pudiendo editar.
     */
    private function errorCodigoInterno(Request $request, ?Producto $producto): ?string
    {
        $codigo = trim((string) $request->procod);
        if ($codigo === '' || ($producto && mb_strtoupper(trim((string) $producto->procod)) === mb_strtoupper($codigo))) {
            return null;
        }
        $sucursal = Auth::user()->id_empresa_negocio;
        $otro = Producto::where('id_empresa_negocio', $sucursal)
            ->when($producto, fn ($q) => $q->where('IdProducto', '!=', $producto->IdProducto))
            ->where(fn ($q) => $q->whereRaw('UPPER(TRIM(procod)) = ?', [mb_strtoupper($codigo)])->orWhere('codigo_barra', $codigo))
            ->first(['pronom', 'proest', 'procod']);
        if ($otro) {
            $donde = mb_strtoupper(trim((string) $otro->procod)) === mb_strtoupper($codigo) ? 'el código' : 'como código de barras el código';

            return "Ya existe un producto con {$donde} {$codigo}: {$otro->pronom}".($otro->proest !== 'Activo' ? ' (desactivado)' : '').'. Usa otro código.';
        }
        $pres = DB::table('producto_presentacion as pp')->join('productos as p', 'p.IdProducto', '=', 'pp.IdProducto')
            ->where('p.id_empresa_negocio', $sucursal)->where('pp.estado', 1)->where('pp.codigo_barra', $codigo)
            ->first(['p.pronom', 'pp.nombre']);

        return $pres ? "El código {$codigo} ya lo usa la presentación {$pres->nombre} de {$pres->pronom}. Usa otro código." : null;
    }

    /**
     * Un código de barras debe llevar a un solo producto o presentación de la sucursal
     * (tampoco puede ser el código interno de otro producto, porque las cajas buscan por ambos).
     */
    private function errorCodigos(Request $request, ?Producto $producto, bool $conPresentaciones): ?string
    {
        $codigos = collect([trim((string) $request->codigo_barra)]);
        if ($conPresentaciones) {
            $codigos = $codigos->merge(collect($request->presentaciones ?? [])->pluck('codigo_barra')->map(fn ($c) => trim((string) $c)));
        }
        $codigos = $codigos->filter(fn ($c) => $c !== '')->values();
        if ($codigos->isEmpty()) {
            return null;
        }
        if ($repetido = $codigos->duplicates()->first()) {
            return "El código de barras {$repetido} está repetido en este producto.";
        }

        $sucursal = Auth::user()->id_empresa_negocio;
        $otro = Producto::where('id_empresa_negocio', $sucursal)
            ->when($producto, fn ($q) => $q->where('IdProducto', '!=', $producto->IdProducto))
            ->where(fn ($q) => $q->whereIn('codigo_barra', $codigos)->orWhereIn('procod', $codigos))
            ->first(['pronom', 'codigo_barra', 'procod']);
        if ($otro) {
            $codigo = $codigos->contains($otro->codigo_barra) ? $otro->codigo_barra : $otro->procod;

            return "El código {$codigo} ya lo usa el producto {$otro->pronom}.";
        }

        $otraPres = DB::table('producto_presentacion as pp')->join('productos as p', 'p.IdProducto', '=', 'pp.IdProducto')
            ->where('p.id_empresa_negocio', $sucursal)->where('pp.estado', 1)->whereIn('pp.codigo_barra', $codigos)
            ->when($producto, fn ($q) => $q->where('pp.IdProducto', '!=', $producto->IdProducto))
            ->first(['p.pronom', 'pp.nombre', 'pp.codigo_barra']);

        return $otraPres ? "El código {$otraPres->codigo_barra} ya lo usa la presentación {$otraPres->nombre} de {$otraPres->pronom}." : null;
    }

    /**
     * Guarda la imagen en public/imagenes/productos/{RUC}/ ya optimizada (WEBP liviano y su miniatura para los botones)
     * y borra la anterior (no en public/productos: chocaría con la ruta /productos)
     */
    private function guardarImagen(Request $request, Producto $producto): void
    {
        $anterior = $producto->imagenproducto;
        if ($request->hasFile('imagen')) {
            $carpeta = 'imagenes/productos/'.preg_replace('/\D/', '', (string) Auth::user()->IdEmpresa);
            $producto->update(['imagenproducto' => ImagenProducto::guardar($request->file('imagen'), $carpeta, $producto->IdProducto.'_'.uniqid())]);
        } elseif ($request->boolean('quitar_imagen')) {
            $producto->update(['imagenproducto' => null]);
        } else {
            return;
        }
        ImagenProducto::borrar($anterior);
    }

    /** Fotos adicionales (hasta 3 más la principal): quita las marcadas y agrega las nuevas sin pasar el máximo */
    private function guardarFotosExtra(Request $request, Producto $producto): void
    {
        $actuales = $producto->fotos_extra;
        $quitar = array_intersect($actuales, (array) $request->input('quitar_extra', []));
        $quedan = array_values(array_diff($actuales, $quitar));
        $libres = Producto::MAX_IMAGENES - 1 - count($quedan);
        $carpeta = 'imagenes/productos/'.preg_replace('/\D/', '', (string) Auth::user()->IdEmpresa);
        foreach (array_slice($request->file('fotos_extra', []), 0, max(0, $libres)) as $archivo) {
            $quedan[] = ImagenProducto::guardar($archivo, $carpeta, $producto->IdProducto.'_'.uniqid());
        }
        if ($quedan === $actuales) {
            return;
        }
        $producto->update(['imagenes_extra' => $quedan ? json_encode($quedan) : null]);
        foreach ($quitar as $ruta) {
            ImagenProducto::borrar($ruta);
        }
    }

    /**
     * Presentaciones (productos que se venden tal cual y preparados: vaso, media jarra, jarra) y precios dinámicos (todo lo que se vende).
     * Las presentaciones se actualizan por id y las quitadas quedan inactivas, porque una proforma puede usarlas.
     */
    private function guardarExtras(Request $request, Producto $producto): void
    {
        $tipo = (int) $producto->promocion;

        // Platos: lleva entrada, puede ir en un trío, o es un "arma tu trío" (el cliente elige N platos)
        if ($tipo === 2) {
            $producto->update([
                'lleva_entrada' => $request->boolean('lleva_entrada'),
                'en_trio' => $request->boolean('en_trio'),
                'trio_cantidad' => $request->boolean('es_trio') ? max(2, min(5, (int) $request->input('trio_cantidad', 3))) : null,
            ]);
        }

        $vigentes = [];
        if (in_array($tipo, Producto::CON_PRESENTACIONES, true)) {
            $unidades = UnidadMedida::pluck('umenom', 'umecod');
            $conPrecios = Schema::hasColumn('producto_presentacion', 'precio2');
            // Vacío o 0 = no tiene (se usa el de la unidad x factor)
            $monto = fn ($v, int $decimales) => (float) ($v ?? 0) > 0 ? round((float) $v, $decimales) : null;
            foreach ($request->presentaciones ?? [] as $p) {
                $nombre = trim((string) ($p['nombre'] ?? '')) ?: ($unidades[$p['umecod']] ?? $p['umecod']);
                $datos = [
                    'umecod' => $p['umecod'],
                    'nombre' => mb_strtoupper($nombre),
                    'factor' => round((float) $p['factor'], 3),
                    'precio' => round((float) $p['precio'], 2),
                    'codigo_barra' => trim((string) ($p['codigo_barra'] ?? '')) ?: null,
                    'estado' => true,
                ] + ($conPrecios ? [
                    'precio2' => $monto($p['precio2'] ?? null, 2),
                    'precio3' => $monto($p['precio3'] ?? null, 2),
                    'costo' => $monto($p['costo'] ?? null, 4),
                ] : []);
                $existente = ! empty($p['id'])
                    ? ProductoPresentacion::where('id_presentacion', $p['id'])->where('IdProducto', $producto->IdProducto)->first()
                    : null;
                if ($existente) {
                    $existente->update($datos);
                } else {
                    $existente = ProductoPresentacion::create($datos + ['IdProducto' => $producto->IdProducto]);
                }
                $vigentes[] = $existente->id_presentacion;
            }
        }
        ProductoPresentacion::where('IdProducto', $producto->IdProducto)
            ->when($vigentes, fn ($q) => $q->whereNotIn('id_presentacion', $vigentes))
            ->update(['estado' => false]);

        ProductoPrecioDinamico::where('IdProducto', $producto->IdProducto)->delete();
        if ($tipo !== 4) {
            foreach ($request->precios ?? [] as $r) {
                ProductoPrecioDinamico::create([
                    'IdProducto' => $producto->IdProducto,
                    'dia' => (int) $r['dia'],
                    'hora_inicio' => $r['hora_inicio'],
                    'hora_fin' => $r['hora_fin'],
                    'precio' => round((float) $r['precio'], 2),
                    'activo' => ! empty($r['activo']),
                ]);
            }
        }
    }

    /** Equivalencia solo para insumos: 1 KGM = 1000 GRM */
    private function equivalencia(Request $request, int $tipo): array
    {
        $usa = $tipo === 4 && $request->ume_equivalente && $request->ume_equivalente !== $request->umecod;

        return [
            'ume_equivalente' => $usa ? $request->ume_equivalente : null,
            'factor_equivalente' => $usa ? (float) $request->factor_equivalente : 1,
        ];
    }

    private function esDeMiSucursal(Producto $producto): void
    {
        abort_unless((int) $producto->id_empresa_negocio === (int) Auth::user()->id_empresa_negocio, 404);
    }

    public function store(Request $request)
    {
        $request->validate(['promocion' => ['required', Rule::in(array_merge(Rubros::tiposProducto(), [8]))],
            // Stock inicial (opcional, solo al crear): entra como inventario inicial en el kardex
            'stock_inicial' => 'nullable|numeric|min:0|max:99999999', 'almacen_inicial' => 'nullable|integer']
            + $this->reglas($this->sinPrecioVenta($request, (int) $request->promocion), (int) $request->promocion === 4), ['promocion.in' => 'Ese tipo no se usa en este tipo de negocio.'] + self::MENSAJE_COSTO,
            self::NOMBRES + ['stock_inicial' => 'stock inicial']);

        if ($request->promocion == 6 && empty(array_filter((array) $request->combo_items))) {
            return back()->withInput()->withErrors(['combo_items' => 'Un combo debe tener al menos un producto o preparado dentro.']);
        }
        if ($error = $this->errorCodigoInterno($request, null)) {
            return back()->withInput()->withErrors(['procod' => $error]);
        }
        if ($error = $this->errorDigemidRepetido($request, null)) {
            return back()->withInput()->withErrors(['codigo_digemid' => $error]);
        }
        if ($error = $this->errorCodigos($request, null, in_array((int) $request->promocion, Producto::CON_PRESENTACIONES, true))) {
            return back()->withInput()->withErrors(['codigo_barra' => $error]);
        }

        $aviso = DB::transaction(function () use ($request) {
            $tipo = (int) $request->promocion;
            $producto = Producto::create([
                'procod' => $request->procod ?: 'P'.time(),
                'codigo_barra' => trim((string) $request->codigo_barra) ?: null,
                'pronom' => $request->pronom,
                'descripcion' => trim((string) $request->descripcion) ?: null,
                'umecod' => $request->umecod ?: 'NIU',
                'costo' => $request->costo ?: 0,
                'propun' => $this->sinPrecioVenta($request, $tipo) ? ($request->propun ?: 0) : $request->propun,
                'promocion' => $tipo,
                'precio2' => self::precioExtra($request->precio2, $tipo),
                'precio3' => self::precioExtra($request->precio3, $tipo),
                ...self::mayorDesde($request, $tipo),
                'cat_id' => $request->cat_id,
                'subcat_id' => $request->subcat_id,
                'stock_min' => $request->stock_min ?: 0,
                'unspsc' => in_array($tipo, [0, 4], true) ? ($request->unspsc ?: null) : null,
                'tipo_existencia' => in_array($tipo, [0, 4], true) ? ($request->tipo_existencia ?: null) : null,
                'debe' => trim((string) $request->debe) ?: null,
                'haber' => trim((string) $request->haber) ?: null,
                'control_lote' => in_array($tipo, [0, 4]) && $request->boolean('control_lote') && Rubros::permite('lotes'),
                'control_serie' => $tipo === 0 && $request->boolean('control_serie') && Rubros::permite('series'),
                'garantia_meses' => $tipo === 0 && $request->boolean('control_serie') && Rubros::permite('series') ? (min(120, max(0, (int) $request->garantia_meses)) ?: null) : null,
                'es_combustible' => $tipo === 0 && $request->boolean('es_combustible') && Rubros::permite('combustible'),
                'icbper' => $request->boolean('icbper'),
                'proest' => 'Activo',
                'IdEmpresa' => Auth::user()->IdEmpresa,
                'id_empresa_negocio' => Auth::user()->id_empresa_negocio,
            ] + $this->equivalencia($request, $tipo) + $this->datosBotica($request));

            // si es COMBO, guardamos qué productos/preparados lleva dentro
            if ($tipo === 6 && ! empty($request->combo_items)) {
                foreach ($request->combo_items as $itemId => $cantidad) {
                    if (! empty($cantidad) && $cantidad > 0) {
                        Combo::create([
                            'IdProducto_rel' => $producto->IdProducto,
                            'IdProducto_comb' => $itemId,
                            'prod_comb_cant' => $cantidad,
                        ]);
                    }
                }
            }

            $this->guardarExtras($request, $producto);
            $this->guardarImagen($request, $producto);
            $this->guardarFotosExtra($request, $producto);
            $this->costoAlDia($producto, (float) $producto->costo);

            return $this->stockInicial($request, $producto->refresh());
        });

        return redirect()->route('productos.index')->with('success', 'Registrado correctamente.'.$aviso);
    }

    /**
     * Stock con el que empieza un producto o insumo nuevo: se registra como inventario inicial (kardex) en el almacén
     * elegido (o el predeterminado). Vacío o 0 = no pasa nada. Con número de serie no aplica: sus unidades entran por compras.
     * Devuelve el texto que se agrega al mensaje de "Registrado".
     */
    private function stockInicial(Request $request, Producto $producto): string
    {
        $cantidad = round((float) $request->input('stock_inicial', 0), 5);
        if ($cantidad <= 0 || ! in_array((int) $producto->promocion, [0, 4], true)) {
            return '';
        }
        if ($producto->control_serie) {
            return ' El stock inicial no se cargó: un producto con número de serie suma stock al registrar la compra de cada unidad.';
        }
        $sucursal = (int) Auth::user()->id_empresa_negocio;
        $almacen = ($request->almacen_inicial ? Almacen::where('id_almacen', $request->almacen_inicial)->where('id_empresa_negocio', $sucursal)->first() : null)
            ?? Kardex::almacenPredeterminado($sucursal);
        if (! $almacen) {
            return ' El stock inicial no se cargó: la sucursal no tiene almacén.';
        }
        InventarioController::procesar($almacen, now()->toDateString(), 'STOCK INICIAL - '.mb_substr($producto->pronom, 0, 200), 'PRODUCTOS',
            [['IdProducto' => $producto->IdProducto, 'cantidad' => $cantidad, 'costo' => null]], [$producto->IdProducto => $producto]);

        return ' Stock inicial: '.rtrim(rtrim(number_format($cantidad, 3, '.', ''), '0'), '.').' en '.$almacen->descripcion.'.';
    }

    /** El combo cuesta lo que lleva; si cambió el costo de un producto o insumo, los platos y combos que lo usan se actualizan */
    private function costoAlDia(Producto $producto, float $costoAntes): void
    {
        $producto->refresh();
        if ((int) $producto->promocion === 6) {
            $producto->update(['costo' => Recetas::costosCombos([$producto->IdProducto])[$producto->IdProducto] ?? 0]);

            return;
        }
        if (abs((float) $producto->costo - $costoAntes) >= 0.005) {
            Recetas::registrarCambioCosto((int) $producto->IdProducto, $costoAntes, (float) $producto->costo, 'PRODUCTO', null, (int) $producto->id_empresa_negocio);
            Recetas::refrescarCostos([(int) $producto->IdProducto]);
        }
    }

    public function edit(Producto $producto)
    {
        $this->esDeMiSucursal($producto);
        $sucursal = Auth::user()->id_empresa_negocio;
        $categorias = Categoria::where('id_empresa_negocio', $sucursal)->get();
        $subcategorias = Subcategoria::where('id_empresa_negocio', $sucursal)->get();
        // Las del rubro, más las que ya usa el producto (unidad, equivalente y presentaciones)
        $unidades = Unidades::delRubro(UnidadMedida::orderBy('umenom')->get(), [$producto->umecod, $producto->ume_equivalente ?? null,
            ...DB::table('producto_presentacion')->where('IdProducto', $producto->IdProducto)->pluck('umecod')->all()]);
        $itemsParaCombo = Producto::where('id_empresa_negocio', $sucursal)
            ->whereIn('promocion', [0, 2])
            ->where('IdProducto', '!=', $producto->IdProducto)
            ->orderBy('pronom')->get();
        $comboActual = $producto->itemsCombo()->pluck('prod_comb_cant', 'IdProducto_comb');

        $codigosSunat = KardexSunat::codigosUsados((int) $sucursal);

        return view('empresas.productos.edit', compact('producto', 'categorias', 'subcategorias', 'unidades', 'itemsParaCombo', 'comboActual', 'codigosSunat'));
    }

    public function update(Request $request, Producto $producto)
    {
        $this->esDeMiSucursal($producto);
        $anterior = (int) $producto->promocion;
        // El tipo se puede corregir (ej. un plato que se registró como Producto)
        $tipo = $request->filled('promocion') ? (int) $request->promocion : $anterior;
        $request->validate(['promocion' => ['nullable', Rule::in(array_merge(Rubros::tiposProducto(), [8, $anterior]))]]
            + $this->reglas($this->sinPrecioVenta($request, $tipo), $tipo === 4), ['promocion.in' => 'Ese tipo no se usa en este tipo de negocio.'] + self::MENSAJE_COSTO, self::NOMBRES);
        if ($tipo !== $anterior && ($error = $this->errorCambioTipo($producto, $tipo))) {
            return back()->withInput()->withErrors(['promocion' => $error]);
        }
        if ($tipo === 6 && empty(array_filter((array) $request->combo_items))) {
            return back()->withInput()->withErrors(['combo_items' => 'Un combo debe tener al menos un producto o preparado dentro.']);
        }
        $aviso = '';

        if ($error = $this->errorCodigoInterno($request, $producto)) {
            return back()->withInput()->withErrors(['procod' => $error]);
        }
        if ($error = $this->errorDigemidRepetido($request, $producto)) {
            return back()->withInput()->withErrors(['codigo_digemid' => $error]);
        }
        if ($error = $this->errorCodigos($request, $producto, in_array($tipo, Producto::CON_PRESENTACIONES, true))) {
            return back()->withInput()->withErrors(['codigo_barra' => $error]);
        }

        $costoAntes = (float) $producto->costo;
        $fotoAntes = self::fotoProducto((int) $producto->IdProducto);
        DB::transaction(function () use ($request, $producto, $tipo, $anterior, &$aviso, $costoAntes) {
            if ($tipo !== $anterior) {
                $aviso = $this->cambiarTipo($producto, $anterior, $tipo);
            }
            // Costo y stock mínimo vacíos = 0 (como al crear); vacíos llegaban como null y la base los rechazaba
            $campos = $request->only(['pronom', 'umecod', 'costo', 'cat_id', 'subcat_id', 'stock_min', 'proest']);
            foreach (array_intersect_key(['costo' => 0, 'stock_min' => 0], $campos) as $campo => $cero) {
                $campos[$campo] = $campos[$campo] ?: $cero;
            }
            $producto->update($campos
                + ['propun' => $this->sinPrecioVenta($request, $tipo) ? ($request->propun ?: 0) : $request->propun,
                    'precio2' => self::precioExtra($request->precio2, $tipo), 'precio3' => self::precioExtra($request->precio3, $tipo),
                    'codigo_barra' => trim((string) $request->codigo_barra) ?: null,
                    ...self::mayorDesde($request, $tipo),
                    // El código interno se puede cambiar (vacío = se queda el actual; ya se revisó que no se repita)
                    'procod' => trim((string) $request->procod) ?: $producto->procod,
                    'descripcion' => trim((string) $request->descripcion) ?: null,
                    'debe' => trim((string) $request->debe) ?: null, 'haber' => trim((string) $request->haber) ?: null,
                    'unspsc' => in_array($tipo, [0, 4], true) ? ($request->unspsc ?: null) : null,
                    'tipo_existencia' => in_array($tipo, [0, 4], true) ? ($request->tipo_existencia ?: null) : null,
                    'control_lote' => in_array($tipo, [0, 4]) && $request->boolean('control_lote') && (Rubros::permite('lotes') || $producto->control_lote),
                    'control_serie' => $tipo === 0 && $request->boolean('control_serie') && (Rubros::permite('series') || $producto->control_serie),
                    'garantia_meses' => $tipo === 0 && $request->boolean('control_serie') && (Rubros::permite('series') || $producto->control_serie)
                        ? (min(120, max(0, (int) $request->garantia_meses)) ?: null) : null,
                    'es_combustible' => $tipo === 0 && $request->boolean('es_combustible') && (Rubros::permite('combustible') || $producto->es_combustible),
                    'icbper' => $request->boolean('icbper')]
                + $this->equivalencia($request, $tipo) + $this->datosBotica($request));

            if ($tipo === 6) {
                $producto->itemsCombo()->delete();
                foreach ($request->combo_items ?? [] as $itemId => $cantidad) {
                    if (! empty($cantidad) && $cantidad > 0) {
                        Combo::create([
                            'IdProducto_rel' => $producto->IdProducto,
                            'IdProducto_comb' => $itemId,
                            'prod_comb_cant' => $cantidad,
                        ]);
                    }
                }
            }

            $this->guardarExtras($request, $producto);
            $this->guardarImagen($request, $producto);
            $this->guardarFotosExtra($request, $producto);
            $this->costoAlDia($producto, $costoAntes);
        });
        Bitacora::siCambio('producto.editar', 'Editó el producto '.$producto->pronom, $fotoAntes, self::fotoProducto((int) $producto->IdProducto),
            self::ETIQUETAS_BITACORA, ['referencia' => ['producto', $producto->IdProducto]]);

        return redirect()->route('productos.index')->with('success', 'Actualizado correctamente.'.$aviso);
    }

    /** Lo que se compara en la bitácora */
    public const ETIQUETAS_BITACORA = ['pronom' => 'Nombre', 'propun' => 'Precio de venta', 'costo' => 'Costo', 'proest' => 'Estado', 'tipo' => 'Tipo',
        'categoria' => 'Categoría', 'umecod' => 'Unidad', 'stock_min' => 'Stock mínimo', 'procod' => 'Código', 'codigo_barra' => 'Código de barras',
        'descripcion' => 'Descripción', 'control_lote' => 'Control de lote', 'control_serie' => 'Control de serie', 'es_combustible' => 'Es combustible', 'icbper' => 'Bolsa plástica (ICBPER)'];

    /**
     * El producto con nombres en vez de números (tipo y categoría) para la bitácora.
     *
     * @return array<string, mixed>|null
     */
    public static function fotoProducto(int $id): ?array
    {
        $p = Bitacora::foto('productos', ['IdProducto' => $id]);
        if (! $p) {
            return null;
        }
        $p['tipo'] = self::TIPOS[(int) ($p['promocion'] ?? 0)] ?? ($p['promocion'] ?? null);
        $p['categoria'] = isset($p['cat_id']) ? (DB::table('categorias')->where('cat_id', $p['cat_id'])->value('cat_nom') ?? $p['cat_id']) : null;

        return $p;
    }

    /** Qué impide cambiar el tipo (null si se puede) */
    private function errorCambioTipo(Producto $producto, int $nuevo): ?string
    {
        $recetas = DB::table('producto_receta')->where('IdInsumo', $producto->IdProducto)->count();
        if ($recetas && ! in_array($nuevo, [0, 4], true)) {
            return "Se usa como ingrediente en {$recetas} receta(s): solo puede ser Producto o Insumo. Quítalo de esas recetas primero.";
        }
        $combos = Combo::where('IdProducto_comb', $producto->IdProducto)->count();
        if ($combos && ! in_array($nuevo, [0, 2], true)) {
            return "Está dentro de {$combos} combo(s): solo puede ser Producto o Preparado. Quítalo de esos combos primero.";
        }

        return null;
    }

    /** Ajustes al cambiar de tipo; devuelve un aviso para el usuario */
    private function cambiarTipo(Producto $producto, int $anterior, int $nuevo): string
    {
        $nombres = self::TIPOS;
        if ($anterior === 6) {
            $producto->itemsCombo()->delete();
        }
        // Solo los platos y entradas tienen receta; solo los platos llevan entrada o van en tríos
        if (! in_array($nuevo, [2, Producto::OPCION], true)) {
            DB::table('producto_receta')->where('IdProducto', $producto->IdProducto)->delete();
        }
        if ($nuevo !== 2) {
            $producto->update(['lleva_entrada' => false, 'en_trio' => false, 'trio_cantidad' => null]);
        }
        $producto->update(['promocion' => $nuevo]);

        $stock = (float) DB::table('producto_stock')->where('IdProducto', $producto->IdProducto)->sum('stock');
        $aviso = ' Ahora es '.($nombres[$nuevo] ?? 'otro tipo').' (antes '.($nombres[$anterior] ?? '').').';
        if (in_array($anterior, [0, 4], true) && ! in_array($nuevo, [0, 4], true) && abs($stock) > 0.0001) {
            $aviso .= ' Tenía stock '.rtrim(rtrim(number_format($stock, 3), '0'), '.').': los platos, combos y servicios no usan stock propio, revisa el almacén.';
        }

        return $aviso;
    }

    public function destroy(Producto $producto)
    {
        $this->esDeMiSucursal($producto);
        Bitacora::registrar('producto.eliminar', 'Eliminó el producto '.$producto->pronom,
            Bitacora::diferencias(self::fotoProducto((int) $producto->IdProducto), null, self::ETIQUETAS_BITACORA),
            ['referencia' => ['producto', $producto->IdProducto], 'alerta' => true]);
        $producto->itemsCombo()->delete();
        ProductoPresentacion::where('IdProducto', $producto->IdProducto)->delete();
        ProductoPrecioDinamico::where('IdProducto', $producto->IdProducto)->delete();
        ImagenProducto::borrar($producto->imagenproducto);
        $producto->delete();

        return back()->with('success', 'Eliminado.');
    }

    // ------------------------------------------------------------------
    // Excel: plantilla, exportación e importación de productos
    // ------------------------------------------------------------------

    private const TIPOS = [0 => 'Producto', 4 => 'Insumo', 2 => 'Preparado', 6 => 'Combo', 8 => 'Opción', 9 => 'Servicio'];

    /**
     * Columnas del Excel de productos, en el orden en que se llenan: primero lo obligatorio. El título lleva una
     * pista debajo; al importar solo cuenta lo que va antes del salto de línea, el paréntesis o el asterisco.
     */
    private const COLUMNAS = [
        "Nombre del producto *\n(ej.: SALCHIPAPA CLASICA)",
        "Precio de venta S/ *\n(ej.: 8.50)",
        "Categoría\n(ej.: BEBIDAS)",
        "Tipo\n(Preparado / Producto / Insumo)",
        "Descripción para la carta\n(opcional)",
        "Unidad\n(NIU = unidad, KGM = kilo)",
        "Costo S/\n(opcional)",
        "Stock inicial\n(solo Producto e Insumo)",
        "Stock mínimo\n(aviso de stock bajo)",
        "Estado\n(Activo / Inactivo)",
        "Control lote\n(Sí / No)",
        "Código\n(vacío = lo pone el sistema)",
    ];

    private function descargar(string $ruta, string $nombre)
    {
        return response()->download($ruta, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    /** Fila del Excel en el orden de COLUMNAS */
    private static function filaExcel(string $nombre, float $precio, string $categoria, string $tipo, string $descripcion = '', string $unidad = 'NIU',
        float|string $costo = '', float|string $stock = '', float|string $minimo = '', string $estado = 'Activo', string $lote = 'No', string $codigo = ''): array
    {
        return [$nombre, $precio, $categoria, $tipo, $descripcion, $unidad, $costo, $stock, $minimo, $estado, $lote, $codigo];
    }

    /** Hojas de ayuda comunes a la plantilla y la exportación */
    private function hojasAyuda(Excel $x): Excel
    {
        $sucursal = Auth::user()->id_empresa_negocio;

        return $x
            ->hoja('Cómo llenarlo', ['Paso', 'Qué hacer'], [
                ['1', 'En la hoja "Productos" escribe UN producto por fila, desde la fila 2. No cambies ni borres la fila 1 (los títulos).'],
                ['2', 'Solo son obligatorias las 2 primeras columnas: el NOMBRE y el PRECIO DE VENTA. Lo demás puedes dejarlo vacío.'],
                ['3', 'Categoría: escribe el grupo donde va (BEBIDAS, SALCHIPAPAS, CERVEZAS...). Si no existe, el sistema la crea sola.'],
                ['4', 'Tipo: PREPARADO = lo que se cocina o prepara (platos, hamburguesas, jugos). PRODUCTO = lo que compras y vendes igual (gaseosas, cervezas en botella); a este se le controla el stock. INSUMO = ingrediente que no se vende solo (papa, aceite, carne). Vacío = Producto.'],
                ['5', 'Precio: solo el número, con punto para los céntimos (8.50). Sin "S/".'],
                ['6', 'Guarda el archivo y en el sistema entra a Productos > Importar Excel y súbelo. Te dirá cuántos se crearon y si alguna fila tiene un error.'],
                ['7', 'Para CAMBIAR precios: usa Exportar Excel, cambia lo que necesites y vuelve a importarlo. Los productos se reconocen por el código (o por el nombre).'],
                ['', ''],
                ['Columna', 'Detalle'],
                ['Nombre del producto *', 'Obligatorio. Máximo 150 letras. Si ya existe un producto con ese nombre (y no pones código), se actualiza.'],
                ['Precio de venta S/ *', 'Obligatorio para Producto y Preparado (mayor a 0). Precio final al cliente, con impuestos.'],
                ['Categoría', 'Opcional. Agrupa los productos en el punto de venta y en la carta digital.'],
                ['Tipo', 'Preparado, Producto o Insumo (explicado en el paso 4). Los combos se crean desde el sistema.'],
                ['Descripción para la carta', 'Opcional. Texto corto que ve el cliente en la carta digital (ej.: Salchicha + papas + ensalada).'],
                ['Unidad', 'Opcional. NIU = unidad (por defecto), KGM = kilo, LTR = litro. Más en la hoja "Unidades".'],
                ['Costo S/', 'Opcional. Cuánto te cuesta (para ver tu ganancia).'],
                ['Stock inicial', 'Opcional. Solo para Producto e Insumo, y solo la primera vez. Para corregir stock usa Almacén > Inventarios.'],
                ['Stock mínimo', 'Opcional. Cuando el stock baja de este número, el sistema te avisa.'],
                ['Estado', 'Activo (se vende) o Inactivo (se oculta). Por defecto Activo.'],
                ['Control lote', 'Sí = farmacia: pide lote y vencimiento al comprar. Para un restaurante déjalo en No.'],
                ['Código', 'Déjalo vacío y el sistema pone uno. Si escribes un código que ya existe, ese producto se actualiza.'],
            ])
            ->hoja('Ejemplo', array_map(fn ($t) => strtok($t, "\n"), self::COLUMNAS), [
                self::filaExcel('SALCHIPAPA CLASICA', 8, 'SALCHIPAPAS', 'Preparado', 'Salchicha frankfurt + papas + ensalada'),
                self::filaExcel('INCA KOLA 500ML', 5, 'BEBIDAS', 'Producto', '', 'NIU', 3.2, 24, 6),
                self::filaExcel('PAPA AMARILLA', 0, 'INSUMOS', 'Insumo', '', 'KGM', 3.5, 20, 5),
            ])
            ->hoja('Categorías', ['Categorías que ya tienes'],
                Categoria::where('id_empresa_negocio', $sucursal)->orderBy('cat_nom')->pluck('cat_nom')->map(fn ($c) => [$c])->all())
            ->hoja('Unidades', ['Código', 'Unidad'],
                UnidadMedida::orderBy('umenom')->get(['umecod', 'umenom'])->map(fn ($u) => [$u->umecod, $u->umenom])->all());
    }

    public function plantilla()
    {
        // La hoja Productos va vacía: los ejemplos están en su propia hoja para que no se importen por error
        $x = (new Excel)->hoja('Productos', self::COLUMNAS, []);

        return $this->descargar($this->hojasAyuda($x)->guardar(), 'plantilla_productos.xlsx');
    }

    /** Exporta los productos con el mismo formato de la plantilla (se puede editar y volver a importar) */
    public function exportar(Request $request)
    {
        $sucursal = Auth::user()->id_empresa_negocio;
        $almacen = Kardex::almacenPredeterminado($sucursal);
        $tipo = (string) $request->get('tipo', '');

        $filas = Producto::where('productos.id_empresa_negocio', $sucursal)
            ->leftJoin('categorias as c', 'c.cat_id', '=', 'productos.cat_id')
            ->leftJoin('producto_stock as ps', function ($j) use ($almacen) {
                $j->on('ps.IdProducto', '=', 'productos.IdProducto')->where('ps.id_almacen', $almacen?->id_almacen ?? 0);
            })
            ->when($tipo !== '', fn ($q) => $q->where('productos.promocion', $tipo))
            ->orderBy('productos.pronom')
            ->get(['productos.*', 'c.cat_nom', DB::raw('ps.stock as stock_actual')])
            ->map(fn ($p) => self::filaExcel($p->pronom, (float) $p->propun, (string) ($p->cat_nom ?? ''), self::TIPOS[(int) $p->promocion] ?? 'Producto',
                (string) $p->descripcion, (string) $p->umecod, (float) $p->costo,
                in_array((int) $p->promocion, [0, 4]) ? (float) ($p->stock_actual ?? 0) : '', (float) $p->stock_min, (string) $p->proest,
                $p->control_lote ? 'Sí' : 'No', (string) $p->procod))
            ->all();

        // Con productos ya registrados, la columna de stock muestra el stock actual del almacén predeterminado
        $columnas = self::COLUMNAS;
        $columnas[7] = "Stock actual\n(".($almacen?->descripcion ?? 'almacén').')';
        $x = (new Excel)->hoja('Productos', $columnas, $filas);

        return $this->descargar($this->hojasAyuda($x)->guardar(), 'productos_'.now()->format('Ymd_His').'.xlsx');
    }

    /** Número del Excel: acepta "3.50", "3,50", "1,250.00" y "S/ 3.50"; null si está vacío, false si no es número */
    /** Desde cuántos productos con el mismo precio nuevo la importación se frena y pide confirmar */
    public const FRENO_MISMO_PRECIO = 50;

    /** Desde cuántos precios cambiados en una importación se exige un equipo de confianza (y se avisa si bajan mucho) */
    public const MUCHOS_PRECIOS = 10;

    private static function numero(string $v): float|false|null
    {
        $v = str_replace([' ', 'S/', 's/'], '', $v);
        $v = str_contains($v, ',') && ! str_contains($v, '.') ? str_replace(',', '.', $v) : str_replace(',', '', $v);

        return $v === '' ? null : (is_numeric($v) ? (float) $v : false);
    }

    private static function normalizar(string $t): string
    {
        return strtr(mb_strtolower(trim($t)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    }

    public function importar(Request $request)
    {
        $user = Auth::user();
        abort_unless($user->esAdmin(), 403, 'Solo el Administrador importa productos.');
        $request->validate([
            'archivo' => 'required|file|max:10240|extensions:'.ExcelLector::EXTENSIONES,
            'id_almacen' => 'nullable|integer',
        ], ['archivo.extensions' => 'Sube el Excel (.xlsx, .xls, .ods) o un .csv.'], ['archivo' => 'Archivo Excel']);

        $sucursal = $user->id_empresa_negocio;
        $almacen = $request->id_almacen
            ? Almacen::where('id_almacen', $request->id_almacen)->where('id_empresa_negocio', $sucursal)->first()
            : Kardex::almacenPredeterminado($sucursal);

        try {
            $filas = ExcelLector::filas($request->file('archivo')->getRealPath(), $request->file('archivo')->getClientOriginalExtension());
        } catch (\Throwable $e) {
            return back()->withErrors(['archivo' => 'No se pudo leer el archivo: '.$e->getMessage()]);
        }

        // Ubica cada columna por su título (el orden no importa; "Stock ALMACEN PRINCIPAL" de la exportación cuenta como stock)
        // Del título solo cuenta lo que va antes de la pista: "Precio de venta S/ *\n(ej.: 8.50)" → "precio de venta s/"
        $cab = array_map(fn ($t) => trim(preg_replace('/\s+/u', ' ', preg_split('/[(*\n]/u', self::normalizar((string) $t))[0])), $filas[0] ?? []);
        $col = function (array $nombres) use ($cab) {
            foreach ($nombres as $n) {
                foreach ($cab as $i => $t) {
                    if ($t === $n || str_starts_with($t, $n.' ')) {
                        return $i;
                    }
                }
            }

            return null;
        };
        $c = [
            'cod' => $col(['codigo']), 'nom' => $col(['nombre', 'producto']), 'tipo' => $col(['tipo']),
            'cat' => $col(['categoria']), 'ume' => $col(['unidad']), 'costo' => $col(['costo']),
            'precio' => $col(['precio venta', 'precio']), 'min' => $col(['stock minimo']), 'est' => $col(['estado']),
            'lote' => $col(['control lote']), 'desc' => $col(['descripcion']),
            // "Stock inicial" de la plantilla o "Stock <almacén>" de la exportación (nunca "Stock mínimo")
            'stock' => $col(['stock inicial']) ?? collect($cab)->search(fn ($t) => str_starts_with($t, 'stock') && ! str_starts_with($t, 'stock minimo')),
        ];
        $c['stock'] = $c['stock'] === false ? null : $c['stock'];
        if ($c['nom'] === null || $c['precio'] === null) {
            return back()->withErrors(['archivo' => 'El Excel debe tener al menos las columnas "Nombre" y "Precio venta". Descarga la plantilla.']);
        }
        if (count($filas) < 2) {
            return back()->withErrors(['archivo' => 'El Excel no tiene productos.']);
        }

        $tipos = ['producto' => 0, 'insumo' => 4, 'preparado' => 2, 'opcion' => 8, 'servicio' => 9];
        $unidades = UnidadMedida::get(['umecod', 'umenom']);
        $porCodUme = $unidades->keyBy(fn ($u) => mb_strtoupper($u->umecod));
        $porNomUme = $unidades->keyBy(fn ($u) => mb_strtoupper($u->umenom));
        $categorias = Categoria::where('id_empresa_negocio', $sucursal)->get()->keyBy(fn ($x) => mb_strtoupper(trim((string) $x->cat_nom)));
        $existentes = Producto::where('id_empresa_negocio', $sucursal)->get();
        $porCodigo = $existentes->filter(fn ($p) => $p->procod !== '')->keyBy(fn ($p) => mb_strtoupper(trim($p->procod)))->all();
        $porNombre = $existentes->keyBy(fn ($p) => mb_strtoupper(trim($p->pronom)))->all();
        $v = fn (array $f, string $k) => $c[$k] === null ? '' : trim((string) ($f[$c[$k]] ?? ''));

        $errores = [];
        $creados = $actualizados = 0;
        $preciosCambiados = [];
        $stockInicial = [];
        // Cuántos productos quedan con cada precio nuevo (el freno de abajo: un Excel con la misma celda arrastrada)
        $nuevosPrecios = [];
        $mismoPrecioOk = $request->boolean('mismo_precio');

        try {
            DB::transaction(function () use ($filas, $v, $c, $tipos, $porCodUme, $porNomUme, &$categorias, &$porCodigo, &$porNombre,
                $user, $sucursal, $almacen, &$errores, &$creados, &$actualizados, &$stockInicial, &$preciosCambiados, &$nuevosPrecios, $mismoPrecioOk) {

                foreach (array_slice($filas, 1) as $i => $f) {
                    $n = $i + 2;
                    if (implode('', $f) === '') {
                        continue;
                    }
                    $nombre = mb_strtoupper(preg_replace('/\s+/u', ' ', $v($f, 'nom')));
                    $codigo = mb_substr($v($f, 'cod'), 0, 20);
                    if ($nombre === '') {
                        $errores[] = "Fila {$n}: falta el nombre.";

                        continue;
                    }

                    $tipoTxt = self::normalizar($v($f, 'tipo'));
                    if ($tipoTxt === 'combo') {
                        $errores[] = "Fila {$n} ({$nombre}): los combos se crean y editan desde el sistema; se omitió.";

                        continue;
                    }
                    if ($tipoTxt !== '' && ! isset($tipos[$tipoTxt])) {
                        $errores[] = "Fila {$n} ({$nombre}): tipo \"{$v($f, 'tipo')}\" no válido (Producto, Insumo o Preparado).";

                        continue;
                    }

                    $costo = self::numero($v($f, 'costo'));
                    $precio = self::numero($v($f, 'precio'));
                    $min = self::numero($v($f, 'min'));
                    $stock = self::numero($v($f, 'stock'));
                    if ($costo === false || $precio === false || $min === false || $stock === false) {
                        $errores[] = "Fila {$n} ({$nombre}): costo, precio, stock mínimo y stock deben ser números.";

                        continue;
                    }

                    // Con código: ese producto. Hasta fin de mes (migración de clientes) un código nuevo crea otro producto aunque
                    // el nombre se repita; después, como siempre, el mismo nombre actualiza al que ya existe.
                    $producto = $codigo !== ''
                        ? ($porCodigo[mb_strtoupper($codigo)] ?? (Importador::nombresRepetidos() ? null : ($porNombre[$nombre] ?? null)))
                        : ($porNombre[$nombre] ?? null);
                    if ($producto && (int) $producto->promocion === 6) {
                        $errores[] = "Fila {$n} ({$nombre}): es un combo; los combos se editan desde el sistema.";

                        continue;
                    }
                    $tipo = $tipoTxt !== '' ? $tipos[$tipoTxt] : ($producto ? (int) $producto->promocion : 0);
                    $precioFinal = $precio ?? ($producto ? (float) $producto->propun : 0);
                    if (in_array($tipo, [0, 2, 9]) && $precioFinal <= 0) {
                        $errores[] = "Fila {$n} ({$nombre}): el precio de venta debe ser mayor a 0.";

                        continue;
                    }

                    // Unidad por código SUNAT o por nombre
                    $umeTxt = mb_strtoupper($v($f, 'ume'));
                    $ume = $umeTxt === '' ? null : ($porCodUme[$umeTxt] ?? $porNomUme[$umeTxt] ?? null);
                    if ($umeTxt !== '' && ! $ume) {
                        $errores[] = "Fila {$n} ({$nombre}): la unidad \"{$umeTxt}\" no existe (ver hoja Unidades).";

                        continue;
                    }

                    // Categoría por nombre; se crea si no existe
                    $catId = $producto?->cat_id;
                    $catTxt = mb_strtoupper(mb_substr($v($f, 'cat'), 0, 50));
                    if ($catTxt !== '') {
                        if (! isset($categorias[$catTxt])) {
                            $categorias[$catTxt] = Categoria::create(['cat_nom' => $catTxt, 'IdEmpresa' => $user->IdEmpresa,
                                'id_empresa_negocio' => $sucursal, 'visible' => 1]);
                        }
                        $catId = $categorias[$catTxt]->cat_id;
                    }

                    $estado = self::normalizar($v($f, 'est'));
                    $datos = [
                        'pronom' => mb_substr($nombre, 0, 150),
                        'promocion' => $tipo,
                        'cat_id' => $catId,
                        'umecod' => $ume->umecod ?? ($producto->umecod ?? 'NIU'),
                        'costo' => $costo ?? ($producto->costo ?? 0),
                        'propun' => $precioFinal,
                        'stock_min' => $min ?? ($producto->stock_min ?? 0),
                        'control_lote' => in_array($tipo, [0, 4]) && ($v($f, 'lote') === '' ? (bool) ($producto->control_lote ?? false)
                            : in_array(self::normalizar($v($f, 'lote')), ['si', 's', '1', 'x', 'verdadero'])),
                        'proest' => $estado === '' ? ($producto->proest ?? 'Activo') : ($estado === 'inactivo' ? 'Inactivo' : 'Activo'),
                    ];
                    // La descripción (carta digital) solo cambia si el Excel trae esa columna
                    if ($c['desc'] !== null) {
                        $datos['descripcion'] = mb_substr($v($f, 'desc'), 0, 255) ?: null;
                    }

                    if ($producto) {
                        if ($codigo !== '') {
                            $datos['procod'] = $codigo;
                        }
                        if (array_key_exists('propun', $datos) && abs((float) $producto->propun - (float) $datos['propun']) > 0.0001) {
                            $clavePrecio = number_format((float) $datos['propun'], 2, '.', '');
                            $nuevosPrecios[$clavePrecio] = ($nuevosPrecios[$clavePrecio] ?? 0) + 1;
                            if (count($preciosCambiados) < 500) {
                                $preciosCambiados[] = [$producto->pronom, (float) $producto->propun, (float) $datos['propun']];
                            }
                        }
                        $producto->update($datos);
                        $actualizados++;
                    } else {
                        $producto = Producto::create($datos + [
                            'procod' => $codigo !== '' ? $codigo : mb_substr('P'.time().$n, 0, 20),
                            'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $sucursal,
                        ]);
                        $creados++;
                    }
                    $porNombre[mb_strtoupper($producto->pronom)] = $producto;
                    $porCodigo[mb_strtoupper($producto->procod)] = $producto;

                    // Stock inicial: solo productos e insumos que aún no tienen kardex en el almacén
                    if ($stock !== null && $stock > 0 && in_array($tipo, [0, 4])) {
                        if (! $almacen) {
                            $errores[] = "Fila {$n} ({$nombre}): no hay almacén para cargar el stock inicial.";
                        } elseif (DB::table('movimientos_productos')->where('IdProducto', $producto->IdProducto)->where('id_almacen', $almacen->id_almacen)->exists()) {
                            $errores[] = "Fila {$n} ({$nombre}): ya tiene movimientos en {$almacen->descripcion}; su stock no se cambió (usa Inventarios).";
                        } else {
                            $stockInicial[$producto->IdProducto] = ['IdProducto' => $producto->IdProducto, 'cantidad' => $stock, 'costo' => null];
                        }
                    }
                }

                // Freno: si el Excel deja a muchos productos con el MISMO precio nuevo (una celda arrastrada hacia abajo), no se
                // guarda nada y se avisa. Si de verdad es así, se vuelve a subir marcando la casilla de confirmación.
                $cambios = array_sum($nuevosPrecios);
                // Seguridad: cambiar muchos precios a la vez solo desde un equipo de confianza (así se frenó el sabotaje de 122 precios)
                if ($cambios >= self::MUCHOS_PRECIOS) {
                    Dispositivos::exigirConfianza('cambiar el precio de '.$cambios.' productos a la vez');
                }
                if (! $mismoPrecioOk && $cambios >= self::FRENO_MISMO_PRECIO) {
                    arsort($nuevosPrecios);
                    $precioRepetido = (string) array_key_first($nuevosPrecios);
                    if ($nuevosPrecios[$precioRepetido] >= self::FRENO_MISMO_PRECIO && $nuevosPrecios[$precioRepetido] / $cambios >= 0.9) {
                        throw new \RuntimeException("No se importó nada: este Excel le pondría el mismo precio S/ {$precioRepetido} a "
                            .number_format($nuevosPrecios[$precioRepetido]).' productos. Revisa la columna Precio (¿se arrastró una celda hacia abajo?). '
                            .'Si de verdad quieres ese precio para todos, vuelve a subirlo marcando «Sí, quiero poner el mismo precio a muchos productos».');
                    }
                }

                if ($stockInicial) {
                    $productos = Producto::whereIn('IdProducto', array_keys($stockInicial))->get()->keyBy('IdProducto');
                    InventarioController::procesar($almacen, now()->toDateString(), 'STOCK INICIAL - IMPORTACIÓN DE PRODUCTOS',
                        'PRODUCTOS', array_values($stockInicial), $productos);
                }
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['archivo' => $e->getMessage()]);
        }

        $mensaje = "Importación terminada: {$creados} productos creados y {$actualizados} actualizados";
        if ($creados || $actualizados) {
            // Muchos precios que bajan a menos de la mitad: queda como alerta y se avisa al celular del dueño
            $bajan = collect($preciosCambiados)->filter(fn ($p) => $p[1] > 0 && $p[2] < $p[1] * 0.5)->count();
            $sospechoso = count($preciosCambiados) >= self::MUCHOS_PRECIOS && $bajan >= count($preciosCambiados) * 0.5;
            Bitacora::registrar('producto.importar', "Importó productos desde Excel: {$creados} creados, {$actualizados} actualizados"
                .($preciosCambiados ? ', '.count($preciosCambiados).' con precio nuevo' : '').($sospechoso ? " ({$bajan} bajaron a menos de la mitad)" : ''), null,
                ['datos' => ['archivo' => mb_substr((string) $request->file('archivo')->getClientOriginalName(), 0, 120), 'precios' => $preciosCambiados],
                    'alerta' => $sospechoso]);
            if ($sospechoso) {
                AvisosCelular::alDueno((int) $sucursal, '⚠️ Bajaron muchos precios', ($user->apeusu ?: $user->name)." importó un Excel: {$bajan} productos bajaron a menos de la mitad de su precio.",
                    route('bitacora.index'));
            }
        }
        $mensaje .= $stockInicial ? '; stock inicial cargado a '.count($stockInicial)." productos en {$almacen->descripcion}." : '.';

        return redirect()->route('productos.index')->with('success', $mensaje)->with('import_errores', $errores);
    }
}

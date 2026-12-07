<?php

namespace App\Support;

use App\Models\Empleado;
use App\Models\EmpresaNegocio;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Datos de ejemplo para la empresa demo (demos.tushpa.app): productos, clientes y lo propio de cada rubro
 * (mesas, farmacia con lotes, grifo, hotel, gimnasio, estacionamiento, club, clínica, comercio, courier, transportes y panadería).
 * Además, cada rubro tiene su propia sucursal con su administrador (usuario demo.{rubro}) y solo sus datos:
 * al elegir el rubro en el login de la demo se entra a esa sucursal y no se ven productos de otros negocios.
 * Se puede correr varias veces: lo que ya existe (por nombre) no se duplica. No emite comprobantes.
 */
class DemoDatos
{
    /** Usuarios administradores de cada rubro en la demo: demo.restobar, demo.farmacia… */
    public const PREFIJO_USUARIO = 'demo.';

    /** Rubro => [nombre de su sucursal demo, datos que se cargan en ella] */
    public const SUCURSALES = [
        'RESTOBAR' => ['EL SABOR AMAZÓNICO', ['restaurante']],
        'GENERAL' => ['COMERCIAL LA ECONOMÍA', ['comercio']],
        'FARMACIA' => ['BOTICA SALUD TOTAL', ['farmacia']],
        'GRIFO' => ['GRIFO EL AMAZONAS', ['grifo']],
        'HOTELERIA' => ['HOTEL RÍO MAR', ['hotel', 'restaurante']],
        'GIMNASIO' => ['GYM POWER FIT', ['gimnasio']],
        'ESTACIONAMIENTO' => ['ESTACIONAMIENTO CENTRAL', ['estacionamiento']],
        'CLUB' => ['CLUB SOCIAL LORETO', ['club', 'restaurante']],
        'CLINICA' => ['CLÍNICA SAN JUAN', ['clinica']],
        'PRESTAMOS' => ['PRÉSTAMOS DEL ORIENTE', ['prestamos']],
        'COLEGIO' => ['COLEGIO NUEVO HORIZONTE', ['colegio']],
        'COURIER' => ['ENVÍOS RÁPIDO AMAZÓNICO', ['courier']],
        'TRANSPORTES' => ['TURISMO SELVA EXPRESS', ['transportes']],
        'PANADERIA' => ['PANADERÍA EL TRIGAL', ['panaderia']],
        'CONTABLE' => ['ESTUDIO CONTABLE DEMO', []],
    ];

    private int $suc;

    private string $ruc;

    private int $almacen;

    /** @var array<string, int> */
    private array $resumen = [];

    public function __construct(private User $admin)
    {
        $this->suc = (int) $admin->id_empresa_negocio;
        $this->ruc = (string) $admin->IdEmpresa;
        $this->almacen = (int) (DB::table('almacenes')->where('id_empresa_negocio', $this->suc)->orderByDesc('predeterminado')->value('id_almacen')
            ?? DB::table('almacenes')->insertGetId(['descripcion' => 'ALMACÉN PRINCIPAL', 'id_empresa_negocio' => $this->suc, 'predeterminado' => 1]));
    }

    /**
     * @param  array<int, string>|null  $partes  qué rubros cargar (null = todos)
     * @return array<string, int> Cuántos registros nuevos se crearon de cada cosa
     */
    public function cargar(?array $partes = null): array
    {
        Auth::login($this->admin);
        $this->clientesYProveedores();
        foreach ($partes ?? ['restaurante', 'farmacia', 'grifo', 'comercio', 'hotel', 'gimnasio', 'estacionamiento', 'club', 'clinica', 'prestamos', 'colegio'] as $parte) {
            $this->{$parte}();
        }

        return $this->resumen;
    }

    /**
     * Crea (o deja al día) la sucursal y el administrador de cada rubro y les carga solo los datos de su negocio.
     *
     * @return array<string, array<string, int>> nombre de la sucursal => registros nuevos
     */
    public static function porRubros(User $admin): array
    {
        $resumen = [];
        foreach (self::SUCURSALES as $rubro => [$nombre, $partes]) {
            $usuario = self::prepararRubro($admin, $rubro, $nombre);
            $resumen[$nombre] = (new self($usuario))->cargar($partes);
        }

        return $resumen;
    }

    /** En el login de la demo: el administrador que entra eligiendo un rubro pasa al usuario de la sucursal de ese rubro */
    public static function usuarioDelRubro(User $quien, string $rubro): ?User
    {
        if (! isset(self::SUCURSALES[$rubro]) || ! $quien->esAdmin()) {
            return null;
        }

        return User::where('email', self::PREFIJO_USUARIO.strtolower($rubro))->where('estusu', 1)->first();
    }

    public static function esUsuarioDemo(User $usuario): bool
    {
        return str_starts_with((string) $usuario->email, self::PREFIJO_USUARIO) && isset(self::SUCURSALES[strtoupper(substr($usuario->email, strlen(self::PREFIJO_USUARIO)))]);
    }

    /** Sucursal del rubro (con sus series) y su administrador activo con el menú del rubro */
    private static function prepararRubro(User $admin, string $rubro, string $nombre): User
    {
        $ruc = (string) $admin->IdEmpresa;
        // La sucursal principal de la demo (la que tiene todo junto) nunca es la de un rubro
        $suc = EmpresaNegocio::where('IdEmpresa', $ruc)->where('nombre_comercial', $nombre)
            ->where('id_empresa_negocio', '!=', $admin->id_empresa_negocio)->value('id_empresa_negocio');
        if (! $suc) {
            $modelo = EmpresaNegocio::find($admin->id_empresa_negocio);
            $sucursal = SucursalNueva::crear($admin, ['nombre_comercial' => $nombre] + collect($modelo?->only(['direccion', 'ubigeo', 'departamento', 'provincia', 'distrito', 'telefono', 'correo', 'codigofiscal']))
                ->all() + SucursalNueva::seriesSugeridas($ruc));
            $suc = $sucursal->id_empresa_negocio;
            // El restobar muestra su carta digital con pedidos desde la mesa
            if ($rubro === 'RESTOBAR' && Schema::hasColumn('empresa_negocios', 'carta_pedido_mesa')) {
                $sucursal->update(['carta_activa' => 1, 'carta_pedido_mesa' => 1]);
            }
        }

        $email = self::PREFIJO_USUARIO.strtolower($rubro);
        $usuario = User::where('email', $email)->first();
        if (! $usuario) {
            $empleado = Empleado::create(['emp_nom' => 'DEMO', 'emp_ape_pat' => $nombre, 'emp_ape_mat' => '.', 'emp_num_doc' => $ruc, 'tdicod' => '6',
                'rol_id' => 2, 'est_cod' => '1', 'id_empresa_negocio' => $suc]);
            // Nadie escribe esta contraseña: se entra con el usuario de la demo eligiendo el rubro
            $usuario = User::create(['name' => 'DEMO', 'apeusu' => $nombre, 'email' => $email, 'password' => bcrypt(Str::random(40)), 'estusu' => 1,
                'IdEmpresa' => $ruc, 'id_empresa_negocio' => $suc, 'emp_id' => $empleado->emp_id]);
        }
        // Siempre en su sucursal y activo (aunque un visitante lo haya cambiado)
        $usuario->update(['estusu' => 1, 'id_empresa_negocio' => $suc]);
        DB::table('role_user')->where('user_IdUsuario', $usuario->IdUsuario)->delete();
        DB::table('role_user')->insert(['role_id' => 2, 'user_IdUsuario' => $usuario->IdUsuario, 'id_empresa_negocio' => $suc]);
        $usuario->modulos()->sync(Rubros::ids(Rubros::urls($rubro)));

        return $usuario->fresh();
    }

    /**
     * Préstamos de ejemplo: clientes al día, atrasados, morosos, uno que terminó y otro por renovar,
     * con sus pagos de días anteriores (para que el panel, la cobranza y los reportes se vean con movimiento).
     */
    private function prestamos(): void
    {
        if (! Schema::hasTable('prestamos')) {
            return;
        }
        Prestamos::config($this->suc);
        $planes = DB::table('prestamo_planes')->where('id_empresa_negocio', $this->suc)->pluck('plan_id', 'nombre');
        // [dni, nombre, celular, zona, negocio, monto, cuotas, días atrás, pagos: 1 = paga cada día, 0.7 = a veces, 0 = no paga]
        $lista = [
            ['45100201', 'ROSA ELENA HUAMÁN QUISPE', '987210301', 'MERCADO CENTRAL', 'PUESTO DE VERDURAS', 300, 24, 12, 1],
            ['45100202', 'JUAN CARLOS PAREDES LÓPEZ', '987210302', 'MERCADO CENTRAL', 'VENTA DE ABARROTES', 500, 24, 20, 1],
            ['45100203', 'MARÍA DEL PILAR TORRES VEGA', '987210303', 'MERCADO CENTRAL', 'JUGUERÍA', 200, 24, 8, 0.75],
            ['45100204', 'PEDRO PABLO SALDAÑA RÍOS', '987210304', 'AV. PRINCIPAL', 'MOTOTAXI', 100, 20, 15, 0.5],
            ['45100205', 'CARMEN ROSA DÍAZ FLORES', '987210305', 'AV. PRINCIPAL', 'BODEGA', 1000, 24, 22, 1],
            ['45100206', 'LUIS ALBERTO RAMOS CHÁVEZ', '987210306', 'AV. PRINCIPAL', 'TALLER DE CALZADO', 400, 24, 26, 0.3],
            ['45100207', 'ANA LUCÍA MENDOZA CRUZ', '987210307', 'BARRIO NORTE', 'PELUQUERÍA', 150, 20, 5, 1],
            ['45100208', 'JORGE LUIS VARGAS PINEDO', '987210308', 'BARRIO NORTE', 'VENTA DE COMIDA', 600, 24, 18, 0.85],
            ['45100209', 'SONIA BEATRIZ GÓMEZ SOTO', '987210309', 'BARRIO NORTE', 'TIENDA DE ROPA', 250, 24, 3, 1],
            ['45100210', 'RAÚL ERNESTO CASTRO NÚÑEZ', '987210310', 'MERCADO CENTRAL', 'FERRETERÍA', 800, 24, 10, 1],
        ];
        foreach ($lista as [$dni, $nombre, $tel, $zona, $negocio, $monto, $cuotas, $atras, $paga]) {
            $clicod = $this->cliente($dni, $nombre, $tel, $zona);
            if (DB::table('prestamo_clientes')->where('id_empresa_negocio', $this->suc)->where('clicod', $clicod)->exists()) {
                continue;
            }
            $pcl = DB::table('prestamo_clientes')->insertGetId(['clicod' => $clicod, 'direccion' => $zona.' · PUESTO '.substr($dni, -2), 'zona' => $zona,
                'negocio' => $negocio, 'estado' => 'ACTIVO', 'id_empresa_negocio' => $this->suc, 'creado' => now()->subDays($atras + 30)]);
            $preId = Prestamos::crear($this->admin, $pcl, ['monto' => $monto, 'plan_id' => $planes[$cuotas === 20 ? 'PRIMER PRÉSTAMO' : 'DIARIO 24 DÍAS'] ?? null,
                'interes_pct' => 20, 'cuotas' => $cuotas, 'frecuencia' => 'DIARIA', 'fecha' => now()->subDays($atras)->toDateString()]);
            DB::table('prestamos')->where('pre_id', $preId)->update(['creado' => now()->subDays($atras)]);
            $this->pagosDemo($preId, $paga);
            $this->sumar('préstamos de ejemplo');
        }
        // Un cliente que ya terminó su préstamo a tiempo (calificación excelente)
        $clicod = $this->cliente('45100211', 'GLADYS NOEMÍ PINTO ARÉVALO', '987210311', 'BARRIO NORTE');
        if (! DB::table('prestamo_clientes')->where('id_empresa_negocio', $this->suc)->where('clicod', $clicod)->exists()) {
            $pcl = DB::table('prestamo_clientes')->insertGetId(['clicod' => $clicod, 'direccion' => 'BARRIO NORTE · CASA 11', 'zona' => 'BARRIO NORTE',
                'negocio' => 'VENTA DE EMOLIENTE', 'estado' => 'ACTIVO', 'id_empresa_negocio' => $this->suc, 'creado' => now()->subDays(60)]);
            $preId = Prestamos::crear($this->admin, $pcl, ['monto' => 100, 'interes_pct' => 20, 'cuotas' => 20, 'frecuencia' => 'DIARIA', 'fecha' => now()->subDays(40)->toDateString()]);
            $this->pagosDemo($preId, 1);
            $this->sumar('préstamos de ejemplo');
        }
    }

    /** Pagos de días anteriores según qué tan cumplido es el cliente (en la fecha de cada cuota) */
    private function pagosDemo(int $preId, float $paga): void
    {
        $p = DB::table('prestamos')->where('pre_id', $preId)->first();
        $hoy = now()->toDateString();
        $deuda = 0.0;
        foreach (DB::table('prestamo_cuotas')->where('pre_id', $preId)->where('fecha', '<', $hoy)->orderBy('numero')->get() as $i => $c) {
            $deuda += (float) $c->monto;
            // Cumplido: paga lo que debe; el impuntual paga una cuota cuando puede y se le acumula el atraso
            if ($paga >= 1 || ($paga > 0 && (($i * 37 + $preId) % 100) / 100 < $paga)) {
                DB::table('prestamo_pagos')->insert(['pre_id' => $preId, 'fecha_hora' => $c->fecha.' '.sprintf('%02d:%02d:00', 8 + ($i % 9), ($i * 7) % 60),
                    'monto' => round($paga >= 0.8 ? $deuda : (float) $c->monto, 2), 'mora' => 0, 'medio' => $i % 4 === 0 ? 'YAPE' : 'EFECTIVO', 'operacion' => $i % 4 === 0 ? 'Y'.(100000 + $preId * 100 + $i) : null,
                    'tipo' => 'PAGO', 'IdUsuario' => $this->admin->IdUsuario, 'id_empresa_negocio' => $this->suc]);
                $deuda = $paga >= 0.8 ? 0 : round($deuda - (float) $c->monto, 2);
            }
        }
        Prestamos::recalcular($preId);
        if (DB::table('prestamos')->where('pre_id', $preId)->value('estado') === 'PAGADO') {
            DB::table('prestamos')->where('pre_id', $preId)->update(['cancelado' => DB::table('prestamo_pagos')->where('pre_id', $preId)->max('fecha_hora')]);
        }
    }

    private function sumar(string $que, int $n = 1): void
    {
        $this->resumen[$que] = ($this->resumen[$que] ?? 0) + $n;
    }

    private function categoria(string $nombre, string $color = '#4f46e5'): int
    {
        $id = DB::table('categorias')->where('id_empresa_negocio', $this->suc)->where('cat_nom', $nombre)->value('cat_id');
        if ($id) {
            return (int) $id;
        }
        $this->sumar('categorías');

        return DB::table('categorias')->insertGetId(['cat_nom' => $nombre, 'color' => $color, 'visible' => 1,
            'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
    }

    /** Crea el producto (si no existe por nombre) con su stock en el almacén principal */
    private function producto(int $cat, string $nombre, float $precio, float $costo = 0, int $tipo = 0, ?float $stock = 50, array $extra = []): int
    {
        $existe = Producto::where('id_empresa_negocio', $this->suc)->where('pronom', $nombre)->value('IdProducto');
        if ($existe) {
            return (int) $existe;
        }
        $p = Producto::create($extra + [
            'procod' => 'D'.strtoupper(Str::random(7)), 'pronom' => $nombre, 'umecod' => 'NIU', 'costo' => $costo, 'propun' => $precio,
            'promocion' => $tipo, 'cat_id' => $cat, 'stock_min' => $tipo === 0 ? 5 : 0, 'proest' => 'Activo',
            'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc,
        ]);
        if (in_array($tipo, [0, 4], true) && $stock !== null) {
            DB::table('producto_stock')->insert(['IdProducto' => $p->IdProducto, 'id_empresa_negocio' => $this->suc, 'id_almacen' => $this->almacen,
                'stock' => $stock, 'stock_inicial' => $stock]);
        }
        $this->sumar('productos');

        return (int) $p->IdProducto;
    }

    private function cliente(string $doc, string $nombre, ?string $telefono = null, string $direccion = '--'): int
    {
        $id = DB::table('cliente')->where('rucemp', $this->ruc)->where('clinum', $doc)->value('clicod');
        if ($id) {
            return (int) $id;
        }
        $this->sumar('clientes');

        return DB::table('cliente')->insertGetId(['tdicod' => strlen($doc) === 11 ? '6' : '1', 'clinum' => $doc, 'clinom' => $nombre,
            'rucemp' => $this->ruc, 'clidir' => $direccion, 'telefono' => $telefono, 'cliest' => 'Activo']);
    }

    private function clientesYProveedores(): void
    {
        foreach ([
            ['70000101', 'MARÍA FERNANDA RÍOS PANDURO', '965100101', 'JR. PRÓSPERO 410, IQUITOS'],
            ['70000102', 'JORGE LUIS TORRES VÁSQUEZ', '965100102', 'AV. QUIÑONES 1250, SAN JUAN'],
            ['70000103', 'ROSA ELENA DÍAZ GRÁNDEZ', '965100103', 'CALLE NAPO 220, IQUITOS'],
            ['70000104', 'CARLOS ALBERTO RUIZ PINEDO', '965100104', 'AV. LA MARINA 780, PUNCHANA'],
            ['20600000101', 'DISTRIBUIDORA AMAZÓNICA DEMO S.A.C.', '065231010', 'AV. FREYRE 1520, IQUITOS'],
        ] as [$doc, $nombre, $tel, $dir]) {
            $this->cliente($doc, $nombre, $tel, $dir);
        }
        foreach ([
            ['20600000201', 'BEBIDAS DEL ORIENTE DEMO S.A.C.', 'AV. PARTICIPACIÓN 300'],
            ['20600000202', 'DROGUERÍA SELVA SALUD DEMO E.I.R.L.', 'JR. ARICA 155'],
            ['20600000203', 'COMBUSTIBLES LORETO DEMO S.A.', 'CARRETERA IQUITOS - NAUTA KM 3'],
        ] as [$ruc, $razon, $dir]) {
            if (! DB::table('proveedor')->where('IdEmpresa', $this->ruc)->where('prov_ruc', $ruc)->exists()) {
                DB::table('proveedor')->insert(['tdicod' => '6', 'prov_ruc' => $ruc, 'prov_raz' => $razon, 'prov_dir' => $dir, 'prov_est' => '1',
                    'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
                $this->sumar('proveedores');
            }
        }
    }

    private function restaurante(): void
    {
        $entradas = $this->categoria('ENTRADAS', '#f59e0b');
        $ceviches = $this->categoria('CEVICHES', '#0ea5e9');
        $fondo = $this->categoria('PLATOS DE FONDO', '#ef4444');
        $bebidas = $this->categoria('BEBIDAS', '#22c55e');
        $tragos = $this->categoria('TRAGOS', '#a855f7');
        $insumos = $this->categoria('INSUMOS COCINA', '#64748b');
        // Los insumos no se venden: su categoría no sale en la comanda ni en los puntos de venta
        DB::table('categorias')->where('cat_id', $insumos)->update(['visible' => 0]);

        foreach ([[$entradas, 'TEQUEÑOS CON GUACAMOLE', 12], [$entradas, 'YUCA FRITA CON SALSA HUANCAÍNA', 9], [$entradas, 'CHONTA EN ENSALADA', 14],
            [$ceviches, 'CEVICHE CLÁSICO', 25], [$ceviches, 'CEVICHE MIXTO', 32], [$ceviches, 'LECHE DE TIGRE', 15],
            [$fondo, 'TACACHO CON CECINA Y CHORIZO', 24], [$fondo, 'JUANE DE GALLINA', 18], [$fondo, 'PATARASHCA DE DONCELLA', 30],
            [$fondo, 'LOMO SALTADO', 28], [$fondo, 'ARROZ CHAUFA DE POLLO', 20], [$fondo, 'PAICHE A LA PLANCHA', 35],
            [$bebidas, 'CHICHA MORADA (JARRA)', 10], [$bebidas, 'REFRESCO DE CAMU CAMU (JARRA)', 12],
            [$tragos, 'PISCO SOUR', 18], [$tragos, 'CHILCANO DE PISCO', 15], [$tragos, 'CHUCHUHUASI (COPA)', 8]] as [$cat, $nombre, $precio]) {
            $this->producto($cat, $nombre, $precio, round($precio * 0.38, 2), 2, null);
        }
        foreach ([['INCA KOLA 500 ML', 3.5, 2.2], ['COCA COLA 500 ML', 3.5, 2.2], ['AGUA SAN LUIS 625 ML', 2.5, 1.2], ['CERVEZA PILSEN 630 ML', 8, 5.2],
            ['CERVEZA CUSQUEÑA 620 ML', 9, 6]] as [$nombre, $precio, $costo]) {
            $this->producto($bebidas, $nombre, $precio, $costo, 0, 48);
        }
        foreach ([['PESCADO DONCELLA (KG)', 'KGM', 18], ['LIMÓN (KG)', 'KGM', 4], ['CEBOLLA ROJA (KG)', 'KGM', 3.5], ['ARROZ (KG)', 'KGM', 4.2]] as [$nombre, $ume, $costo]) {
            $this->producto($insumos, $nombre, 0, $costo, 4, 25, ['umecod' => $ume]);
        }
        $combo = $this->producto($fondo, 'COMBO FAMILIAR (2 CEVICHES + JARRA)', 65, 0, 6, null);
        if (! DB::table('combos')->where('IdProducto_rel', $combo)->exists()) {
            $ids = Producto::where('id_empresa_negocio', $this->suc)->whereIn('pronom', ['CEVICHE CLÁSICO', 'CHICHA MORADA (JARRA)'])->pluck('IdProducto', 'pronom');
            DB::table('combos')->insert([['IdProducto_rel' => $combo, 'IdProducto_comb' => $ids['CEVICHE CLÁSICO'], 'prod_comb_cant' => 2],
                ['IdProducto_rel' => $combo, 'IdProducto_comb' => $ids['CHICHA MORADA (JARRA)'], 'prod_comb_cant' => 1]]);
        }

        foreach (['SALÓN PRINCIPAL' => ['M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8'], 'TERRAZA' => ['T1', 'T2', 'T3', 'T4']] as $piso => $mesas) {
            $pisId = DB::table('pisos')->where('id_empresa_negocio', $this->suc)->where('pis_nom', $piso)->value('pis_id')
                ?? DB::table('pisos')->insertGetId(['pis_nom' => $piso, 'emp_id' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
            foreach ($mesas as $mesa) {
                if (! DB::table('mesas')->where('pis_id', $pisId)->where('mes_nom', $mesa)->exists()) {
                    DB::table('mesas')->insert(['mes_nom' => $mesa, 'mes_est' => 'Libre', 'pis_id' => $pisId, 'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
                    $this->sumar('mesas');
                }
            }
        }
    }

    private function farmacia(): void
    {
        $med = $this->categoria('MEDICAMENTOS', '#14b8a6');
        $cuidado = $this->categoria('CUIDADO PERSONAL', '#ec4899');
        $lotes = [['PARACETAMOL 500 MG (TABLETA)', 0.5, 0.15, 400, 'PA2401', 14], ['IBUPROFENO 400 MG (TABLETA)', 0.8, 0.25, 300, 'IB2402', 200],
            ['AMOXICILINA 500 MG (CÁPSULA)', 1.2, 0.4, 250, 'AM2403', 365], ['OMEPRAZOL 20 MG (CÁPSULA)', 1, 0.3, 200, 'OM2404', 25],
            ['LORATADINA 10 MG (TABLETA)', 0.7, 0.2, 180, 'LO2405', 420], ['SUERO ORAL 500 ML', 4.5, 2.6, 40, 'SU2406', 90],
            ['JARABE PARA LA TOS 120 ML', 12, 6.5, 30, 'JA2407', 300]];
        foreach ($lotes as [$nombre, $precio, $costo, $stock, $lote, $dias]) {
            $id = $this->producto($med, $nombre, $precio, $costo, 0, $stock, ['control_lote' => 1]);
            if (Schema::hasTable('producto_lote') && ! DB::table('producto_lote')->where('IdProducto', $id)->exists()) {
                DB::table('producto_lote')->insert(['IdProducto' => $id, 'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->suc, 'lote' => $lote,
                    'vencimiento' => now()->addDays($dias)->toDateString(), 'stock' => $stock, 'created_at' => now(), 'updated_at' => now()]);
                $this->sumar('lotes');
            }
        }
        foreach ([['ALCOHOL 70° 250 ML', 6, 3.2], ['BLOQUEADOR SOLAR SPF 50', 35, 21], ['REPELENTE DE INSECTOS 120 ML', 14, 8], ['PAÑALES TALLA M (UNIDAD)', 1.5, 0.9]] as [$nombre, $precio, $costo]) {
            $this->producto($cuidado, $nombre, $precio, $costo, 0, 60);
        }
    }

    private function grifo(): void
    {
        $comb = $this->categoria('COMBUSTIBLES', '#f97316');
        $lub = $this->categoria('LUBRICANTES', '#334155');
        foreach ([['GASOHOL 90', 16.5, 14.2], ['GASOHOL 95', 17.8, 15.3], ['DIÉSEL B5 S-50', 16.9, 14.6]] as [$nombre, $precio, $costo]) {
            $this->producto($comb, $nombre, $precio, $costo, 0, 3000, ['umecod' => 'GLL', 'es_combustible' => 1]);
        }
        foreach ([['ACEITE 20W-50 (GALÓN)', 85, 60], ['ACEITE 2T (1/4 GALÓN)', 18, 11], ['REFRIGERANTE (GALÓN)', 25, 15]] as [$nombre, $precio, $costo]) {
            $this->producto($lub, $nombre, $precio, $costo, 0, 24);
        }
    }

    private function comercio(): void
    {
        $abarrotes = $this->categoria('ABARROTES', '#eab308');
        $ferreteria = $this->categoria('FERRETERÍA', '#78716c');
        $tecno = $this->categoria('TECNOLOGÍA', '#2563eb');
        foreach ([['ARROZ COSTEÑO 5 KG', 22, 18], ['AZÚCAR RUBIA 1 KG', 4.2, 3.4], ['ACEITE PRIMOR 1 L', 9.5, 7.6], ['LECHE GLORIA 400 G', 4, 3.2],
            ['FIDEOS DON VITTORIO 500 G', 3.5, 2.6]] as [$nombre, $precio, $costo]) {
            $this->producto($abarrotes, $nombre, $precio, $costo, 0, 80);
        }
        foreach ([['MARTILLO DE UÑA 16 OZ', 25, 15], ['CLAVOS 2" (KG)', 8, 5], ['CEMENTO SOL 42.5 KG', 32, 27]] as [$nombre, $precio, $costo]) {
            $this->producto($ferreteria, $nombre, $precio, $costo, 0, 40);
        }
        $this->producto($tecno, 'CELULAR SAMSUNG GALAXY A15', 699, 560, 0, 0, ['control_serie' => 1, 'garantia_meses' => 12]);
        $this->producto($tecno, 'AUDÍFONOS BLUETOOTH', 59, 32, 0, 15);
    }

    private function hotel(): void
    {
        $hospedaje = $this->categoria('HOSPEDAJE', '#0891b2');
        foreach ([['HOSPEDAJE 3 HORAS', 30, 180], ['NOCHE (12 HORAS)', 60, 720], ['DÍA COMPLETO (24 HORAS)', 90, 1440], ['HORA EXTRA', 10, 60]] as [$nombre, $precio, $minutos]) {
            $this->producto($hospedaje, $nombre, $precio, 0, 2, null, ['minutos' => $minutos]);
        }
        foreach ([['101', 'SIMPLE', '1'], ['102', 'DOBLE', '1'], ['103', 'MATRIMONIAL', '1'], ['104', 'SIMPLE', '1'],
            ['201', 'DOBLE', '2'], ['202', 'MATRIMONIAL', '2'], ['203', 'SUITE', '2'], ['204', 'FAMILIAR', '2']] as [$nombre, $tipo, $piso]) {
            if (! DB::table('habitaciones')->where('id_empresa_negocio', $this->suc)->where('hab_nom', $nombre)->exists()) {
                DB::table('habitaciones')->insert(['hab_nom' => $nombre, 'hab_tip' => $tipo, 'hab_piso' => 'PISO '.$piso, 'hab_est' => 'Libre',
                    'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
                $this->sumar('habitaciones');
            }
        }
    }

    private function gimnasio(): void
    {
        if (! Schema::hasTable('gym_planes')) {
            return;
        }
        $suple = $this->categoria('SUPLEMENTOS Y BEBIDAS', '#f97316');
        foreach ([['PROTEÍNA WHEY (SCOOP)', 8, 4], ['BEBIDA ENERGIZANTE', 6, 3.5], ['AGUA CIELO 625 ML', 2, 1]] as [$nombre, $precio, $costo]) {
            $this->producto($suple, $nombre, $precio, $costo, 0, 40);
        }
        $planes = [];
        foreach ([['MENSUAL', 30, 80, 7], ['TRIMESTRAL', 90, 210, 15], ['RUTINA DEL DÍA', 1, 10, 0]] as [$nombre, $dias, $precio, $congelar]) {
            $plan = DB::table('gym_planes')->where('id_empresa_negocio', $this->suc)->where('nombre', $nombre)->first();
            if (! $plan) {
                $id = DB::table('gym_planes')->insertGetId(['nombre' => $nombre, 'dias' => $dias, 'precio' => $precio, 'congelar_max' => $congelar,
                    'activo' => 1, 'id_empresa_negocio' => $this->suc]);
                $plan = DB::table('gym_planes')->where('plan_id', $id)->first();
                DB::table('gym_planes')->where('plan_id', $id)->update(['IdProducto' => Gimnasio::productoDelPlan($this->admin, $plan)]);
                $this->sumar('planes de gimnasio');
            }
            $planes[$nombre] = $plan;
        }
        // Clientes con membresía vigente, por vencer y vencida (para ver los colores de la recepción)
        foreach ([['71000101', 'LUIS ÁNGEL PEZO MOZOMBITE', -5, 'MENSUAL'], ['71000102', 'KAREN SOFÍA AREVALO TELLO', -26, 'MENSUAL'],
            ['71000103', 'DIEGO ARMANDO SALAS VELA', -40, 'MENSUAL'], ['71000104', 'ANDREA LUCÍA FLORES CHUNG', -10, 'TRIMESTRAL'],
            ['71000105', 'MIGUEL ÁNGEL TUESTA ROJAS', -2, 'TRIMESTRAL']] as $i => [$dni, $nombre, $inicio, $planNombre]) {
            $clicod = $this->cliente($dni, $nombre, '96520010'.($i + 1));
            if (DB::table('socios')->where('id_empresa_negocio', $this->suc)->where('clicod', $clicod)->exists()) {
                continue;
            }
            $socId = DB::table('socios')->insertGetId(['codigo' => 'G'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'clicod' => $clicod,
                'fecha_ingreso' => now()->addDays($inicio)->toDateString(), 'fecha_nac' => now()->subYears(20 + $i * 4)->subDays($i * 37)->toDateString(),
                'estado' => 'ACTIVO', 'token' => Str::random(32), 'id_empresa_negocio' => $this->suc, 'creado' => now()]);
            $plan = $planes[$planNombre];
            $desde = now()->addDays($inicio)->startOfDay();
            DB::table('gym_membresias')->insert(['soc_id' => $socId, 'plan_id' => $plan->plan_id, 'plan' => $plan->nombre, 'dias' => $plan->dias,
                'congelar_max' => $plan->congelar_max, 'inicio' => $desde->toDateString(), 'fin' => $desde->copy()->addDays($plan->dias - 1)->toDateString(),
                'precio' => $plan->precio, 'estado' => 'ACTIVA', 'IdUsuario' => $this->admin->IdUsuario, 'creado' => $desde, 'id_empresa_negocio' => $this->suc]);
            $this->sumar('clientes de gimnasio');
        }
    }

    private function estacionamiento(): void
    {
        if (! Schema::hasTable('est_tarifas')) {
            return;
        }
        $tarifas = [];
        foreach ([['AUTO', 'auto', 'FRACCION', 3, 15, 10, 25], ['MOTO', 'moto', 'FRACCION', 1.5, 30, 10, 12], ['CAMIONETA', 'camioneta', 'HORA', 4, 60, 10, 30]] as $orden => [$nombre, $icono, $modo, $precio, $fraccion, $tolerancia, $tope]) {
            $tarifa = DB::table('est_tarifas')->where('id_empresa_negocio', $this->suc)->where('nombre', $nombre)->first();
            if (! $tarifa) {
                $id = DB::table('est_tarifas')->insertGetId(['nombre' => $nombre, 'icono' => $icono, 'modo' => $modo, 'precio' => $precio,
                    'fraccion_min' => $fraccion, 'tolerancia_min' => $tolerancia, 'tope_dia' => $tope, 'perdido' => 20, 'pension' => $precio * 40,
                    'activo' => 1, 'orden' => $orden + 1, 'id_empresa_negocio' => $this->suc]);
                $tarifa = DB::table('est_tarifas')->where('tar_id', $id)->first();
                Estacionamiento::productoDe($this->admin, $tarifa);
                $this->sumar('tarifas de estacionamiento');
            }
            $tarifas[$nombre] = $tarifa->tar_id;
        }
        foreach (range(1, 16) as $n) {
            $codigo = ($n <= 12 ? 'A' : 'M').str_pad((string) ($n <= 12 ? $n : $n - 12), 2, '0', STR_PAD_LEFT);
            if (! DB::table('est_espacios')->where('id_empresa_negocio', $this->suc)->where('codigo', $codigo)->exists()) {
                DB::table('est_espacios')->insert(['codigo' => $codigo, 'zona' => $n <= 12 ? 'AUTOS' : 'MOTOS', 'tar_id' => $tarifas[$n <= 12 ? 'AUTO' : 'MOTO'],
                    'estado' => 'ACTIVO', 'orden' => $n, 'id_empresa_negocio' => $this->suc]);
                $this->sumar('espacios de estacionamiento');
            }
        }
    }

    private function club(): void
    {
        if (! Schema::hasTable('socio_categorias')) {
            return;
        }
        $categorias = [];
        foreach ([['ACTIVO', 50], ['JUVENIL', 25], ['VITALICIO', 0]] as [$nombre, $cuota]) {
            $categorias[$nombre] = DB::table('socio_categorias')->where('id_empresa_negocio', $this->suc)->where('nombre', $nombre)->value('cat_soc_id')
                ?? DB::table('socio_categorias')->insertGetId(['nombre' => $nombre, 'cuota' => $cuota, 'activo' => 1, 'id_empresa_negocio' => $this->suc]);
        }
        foreach ([['72000101', 'PEDRO PABLO GUERRA LOZANO', 'ACTIVO'], ['72000102', 'LUCÍA ISABEL CARDENAS PINEDO', 'ACTIVO'],
            ['72000103', 'RENZO ALONSO PANDURO RÍOS', 'JUVENIL'], ['72000104', 'ELENA MARGARITA SOTO DEL ÁGUILA', 'VITALICIO']] as $i => [$dni, $nombre, $cat]) {
            $clicod = $this->cliente($dni, $nombre, '96530010'.($i + 1));
            if (! DB::table('socios')->where('id_empresa_negocio', $this->suc)->where('clicod', $clicod)->exists()) {
                DB::table('socios')->insert(['codigo' => 'S'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'clicod' => $clicod, 'cat_soc_id' => $categorias[$cat],
                    'fecha_ingreso' => now()->subYears($i + 1)->toDateString(), 'estado' => 'ACTIVO', 'token' => Str::random(32),
                    'id_empresa_negocio' => $this->suc, 'creado' => now()]);
                $this->sumar('socios del club');
            }
        }
    }

    /**
     * Courier de ejemplo: agencias aliadas en otras ciudades con su tarifa, y envíos en cada estado (pagan al recoger,
     * así no se emiten comprobantes).
     */
    private function courier(): void
    {
        if (! Schema::hasTable('cou_envios')) {
            return;
        }
        $origen = Courier::agenciasPropias($this->admin)->first();
        $destinos = [];
        foreach ([['LIMA', 'AGENCIA LA VICTORIA', 'AV. AVIACIÓN 1250', 15, 3.5, 3], ['PUCALLPA', 'AGENCIA CENTRO', 'JR. TACNA 480', 12, 2.5, 2],
            ['TARAPOTO', 'AGENCIA MORALES', 'JR. LEGUÍA 320', 12, 2.5, 2], ['YURIMAGUAS', 'AGENCIA PUERTO', 'AV. AÑO DEL PERÚ 150', 8, 1.5, 1]] as [$ciudad, $nombre, $dir, $base, $kg, $dias]) {
            $id = DB::table('cou_agencias')->where('IdEmpresa', $this->ruc)->where('ciudad', $ciudad)->whereNull('id_empresa_negocio')->value('age_id');
            if (! $id) {
                $id = DB::table('cou_agencias')->insertGetId(['nombre' => $nombre, 'ciudad' => $ciudad, 'direccion' => $dir, 'activo' => 1, 'IdEmpresa' => $this->ruc]);
                $this->sumar('agencias de courier');
            }
            if (! DB::table('cou_tarifas')->where('origen_id', $origen->age_id)->where('destino_id', $id)->exists()) {
                DB::table('cou_tarifas')->insert(['origen_id' => $origen->age_id, 'destino_id' => $id, 'base' => $base, 'kg_incluidos' => 1, 'por_kg' => $kg,
                    'sobre' => 8, 'domicilio' => 6, 'dias' => $dias, 'IdEmpresa' => $this->ruc]);
            }
            $destinos[$ciudad] = $id;
        }
        // Cliente empresa con crédito y un motorizado para el reparto a domicilio
        if (Schema::hasTable('cou_creditos')) {
            $empresa = $this->cliente('20600000101', 'DISTRIBUIDORA AMAZÓNICA DEMO S.A.C.', '065231010', 'AV. FREYRE 1520, IQUITOS');
            if (! DB::table('cou_creditos')->where('clicod', $empresa)->exists()) {
                DB::table('cou_creditos')->insert(['clicod' => $empresa, 'limite' => 3000, 'dias' => 30, 'activo' => 1, 'IdEmpresa' => $this->ruc, 'creado' => now()]);
                $this->sumar('clientes con crédito');
            }
            if (! DB::table('motorizados')->where('id_empresa_negocio', $this->suc)->exists()) {
                DB::table('motorizados')->insert(['nombre' => 'CARLOS REPARTIDOR', 'telefono' => '965400100', 'placa' => '1234-MT', 'activo' => 1, 'id_empresa_negocio' => $this->suc]);
                $this->sumar('motorizados');
            }
        }
        if (DB::table('cou_envios')->where('id_empresa_negocio', $this->suc)->exists()) {
            return;
        }
        // [destino, remitente, destinatario, celular, paquetes, a domicilio, hasta qué estado llega]
        foreach ([
            ['LIMA', ['70000101', 'MARÍA FERNANDA RÍOS PANDURO'], ['45100301', 'CARLOS ENRIQUE RÍOS VELA'], '987300301', [['tipo' => 'PAQUETE', 'cantidad' => 1, 'peso' => 6.5, 'descripcion' => 'CAJA CON ROPA']], false, 'REGISTRADO'],
            ['PUCALLPA', ['70000102', 'JORGE LUIS TORRES VÁSQUEZ'], ['45100302', 'ANA LUCÍA TORRES PEZO'], '987300302', [['tipo' => 'SOBRE', 'cantidad' => 2, 'descripcion' => 'DOCUMENTOS']], false, 'EN_TRANSITO'],
            ['TARAPOTO', ['70000103', 'ROSA ELENA DÍAZ GRÁNDEZ'], ['45100303', 'LUIS ALBERTO DÍAZ SOTO'], '987300303', [['tipo' => 'PAQUETE', 'cantidad' => 2, 'peso' => 3, 'largo' => 40, 'ancho' => 30, 'alto' => 30]], true, 'EN_DESTINO'],
            ['YURIMAGUAS', ['70000104', 'CARLOS ALBERTO RUIZ PINEDO'], ['45100304', 'PEDRO PABLO RUIZ MOZOMBITE'], '987300304', [['tipo' => 'PAQUETE', 'cantidad' => 1, 'peso' => 12, 'descripcion' => 'MOTOR FUERA DE BORDA (REPUESTOS)']], false, 'ENTREGADO'],
        ] as [$ciudad, [$remDoc, $remNom], [$desDoc, $desNom], $cel, $paquetes, $domicilio, $hasta]) {
            $r = Courier::registrar($this->admin, ['origen_id' => $origen->age_id, 'destino_id' => $destinos[$ciudad], 'rem_doc' => $remDoc, 'rem_nombre' => $remNom,
                'des_doc' => $desDoc, 'des_nombre' => $desNom, 'des_telefono' => $cel, 'entrega' => $domicilio ? 'DOMICILIO' : 'AGENCIA',
                'direccion_entrega' => $domicilio ? 'JR. LOS ÁNGELES 245, MORALES' : null, 'pago' => 'DESTINO', 'paquetes' => $paquetes]);
            $avance = ['REGISTRADO' => 0, 'EN_TRANSITO' => 1, 'EN_DESTINO' => 2, 'ENTREGADO' => 3][$hasta];
            foreach (['EN_TRANSITO' => 1, 'EN_DESTINO' => 2] as $paso => $orden) {
                if ($avance >= $orden) {
                    Courier::avanzar($this->admin, [$r['env_id']], $paso);
                }
            }
            if ($hasta === 'ENTREGADO') {
                // Entregado sin cobrar en la demo (como si el aliado lo hubiera cobrado): se marca directo
                DB::table('cou_envios')->where('env_id', $r['env_id'])->update(['estado' => 'ENTREGADO', 'entregado' => now(), 'entregado_a' => $desNom, 'entregado_doc' => $desDoc]);
                Courier::evento($r['env_id'], 'ENTREGADO', 'Entregado a '.Courier::enmascarar($desNom), $destinos[$ciudad], $this->admin->IdUsuario);
            }
            $this->sumar('envíos de courier');
        }
    }

    /**
     * Transportes de ejemplo: un bus de 2 pisos con paradas (venta por tramos), una van y una lancha con hamacas, salidas
     * de los días pasados (con gastos, para el reporte) y de las próximas dos semanas con asientos vendidos, reservas en
     * caja y reservas por internet esperando su pago. Los pasajes de la demo no tienen comprobante (no se envía nada a
     * SUNAT). Al volver a correrlo se agregan las salidas de los días que faltan y las reservas se renuevan.
     */
    private function transportes(): void
    {
        if (! Schema::hasTable('tra_pasajes') || ! Schema::hasColumn('tra_pasajes', 'codigo')) {
            return;
        }
        DB::table('tra_config')->updateOrInsert(['id_empresa_negocio' => $this->suc], ['reserva_min' => 120, 'web_activo' => 1, 'web_reserva_min' => 1440,
            'web_texto' => 'Yapea o plinea al 965 000 000 y espera nuestra llamada para confirmar tu pasaje.', 'updated_at' => now()]);
        foreach (['YAPE', 'PLIN'] as $medio) {
            if (! DB::table('medios_pagos')->where('id_empresa_negocio', $this->suc)->where('nom_med_pag', $medio)->exists()) {
                DB::table('medios_pagos')->insert(['nom_med_pag' => $medio, 'IdEmpresa' => $this->ruc, 'id_empresa_negocio' => $this->suc]);
            }
        }

        // [origen, destino, paradas, minutos, precio, plantilla, tipo, unidad, placa, precios por categoría, horas, cada cuántos días]
        $rutas = [
            ['LIMA', 'HUANCAYO', 'LA OROYA, JAUJA', 480, 60, 'BUS_2P', 'TERRESTRE', 'BUS 01 · DOS PISOS', 'BDF-701', ['CAMA' => 90, 'SEMICAMA' => 60], ['08:00', '21:00'], 1],
            ['IQUITOS', 'NAUTA', null, 120, 15, 'VAN', 'TERRESTRE', 'VAN 01', 'EGX-215', [], ['06:00', '12:00', '17:00'], 1],
            ['IQUITOS', 'YURIMAGUAS', 'NAUTA, LAGUNAS', 4320, 100, 'LANCHA', 'FLUVIAL', 'LANCHA SAN PEDRO', null, ['ECONOMICO' => 100, 'HAMACA' => 80], ['18:00'], 2],
        ];
        // Lo que ya partió (de una carga anterior) queda como partido
        DB::table('tra_salidas')->where('id_empresa_negocio', $this->suc)->where('estado', 'PROGRAMADA')->where('salida', '<', now())->update(['estado' => 'PARTIO']);
        $proximas = [];
        foreach ($rutas as [$origen, $destino, $paradas, $minutos, $precio, $plantilla, $tipo, $unidad, $placa, $precios, $horas, $cada]) {
            $rutaId = DB::table('tra_rutas')->where('id_empresa_negocio', $this->suc)->where('origen', $origen)->where('destino', $destino)->value('id');
            if (! $rutaId) {
                $rutaId = DB::table('tra_rutas')->insertGetId(['id_empresa_negocio' => $this->suc, 'origen' => $origen, 'destino' => $destino, 'paradas' => $paradas,
                    'duracion_min' => $minutos, 'precio' => $precio, 'activo' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $this->sumar('rutas');
            }
            $unidadId = DB::table('tra_unidades')->where('id_empresa_negocio', $this->suc)->where('nombre', $unidad)->value('id');
            if (! $unidadId) {
                $plano = Transportes::plantilla($plantilla);
                $unidadId = DB::table('tra_unidades')->insertGetId(['id_empresa_negocio' => $this->suc, 'tipo' => $tipo, 'nombre' => $unidad, 'placa' => $placa,
                    'plano' => json_encode($plano, JSON_UNESCAPED_UNICODE), 'asientos' => count(Transportes::asientosDe($plano)), 'activo' => 1,
                    'created_at' => now(), 'updated_at' => now()]);
                $this->sumar('unidades');
            }
            $asientos = array_values(Transportes::asientosDe(Transportes::plano(DB::table('tra_unidades')->where('id', $unidadId)->first())));
            foreach (range(-3, 14) as $dia) {
                // Cada cuántos días según la fecha (no según hoy), para que al repetir la carga caigan en los mismos días
                if (intdiv(now()->startOfDay()->addDays($dia)->timestamp, 86400) % $cada !== 0) {
                    continue;
                }
                foreach ($horas as $hora) {
                    $cuando = now()->startOfDay()->addDays($dia)->setTimeFromTimeString($hora);
                    $salidaId = DB::table('tra_salidas')->where('id_empresa_negocio', $this->suc)->where('ruta_id', $rutaId)->where('salida', $cuando)->value('id');
                    if (! $salidaId) {
                        $salidaId = DB::table('tra_salidas')->insertGetId(['id_empresa_negocio' => $this->suc, 'ruta_id' => $rutaId, 'unidad_id' => $unidadId,
                            'salida' => $cuando, 'conductor' => $tipo === 'FLUVIAL' ? 'CAP. JORGE PINEDO' : 'JUAN CARLOS RÍOS', 'precio' => $precio,
                            'precios' => $precios ? json_encode($precios) : null, 'estado' => $cuando->isPast() ? 'PARTIO' : 'PROGRAMADA',
                            'IdUsuario' => $this->admin->IdUsuario, 'created_at' => now(), 'updated_at' => now()]);
                        $this->sumar('salidas');
                        $this->pasajesDemo(DB::table('tra_salidas')->where('id', $salidaId)->first(), $asientos, $dia);
                    }
                    if ($cuando->isFuture()) {
                        $proximas[$destino][] = $salidaId;
                    }
                }
            }
        }
        $this->reservasDemo($proximas);
    }

    /** Asientos vendidos de una salida (más llena mientras más cerca) y, si ya partió, quiénes subieron y sus gastos */
    private function pasajesDemo(object $salida, array $asientos, int $dia): void
    {
        $nombres = [['45200101', 'CARLOS ALBERTO RÍOS VELA'], ['45200102', 'MARÍA ISABEL TORRES PEZO'], ['45200103', 'JOSÉ LUIS PANDURO SOTO'],
            ['45200104', 'ROSA MARÍA SANGAMA DÍAZ'], ['45200105', 'PEDRO PABLO VÁSQUEZ RUIZ'], ['45200106', 'LUCÍA FERNANDA PINEDO CRUZ'],
            ['45200107', 'JORGE ENRIQUE TELLO AREVALO'], ['45200108', 'ANA SOFÍA MOZOMBITE CHUNG'], ['45200109', 'RAÚL ANDRÉS GRÁNDEZ LÓPEZ'],
            ['45200110', 'CARMEN ROSA HUAMÁN QUISPE'], ['45200111', 'LUIS MIGUEL SALDAÑA RAMOS'], ['45200112', 'GLADYS NOEMÍ PIZANGO VEGA']];
        $ocupacion = $dia < 0 ? 0.75 : max(0.1, 0.6 - $dia * 0.05);
        $partio = $salida->estado === 'PARTIO';
        $n = (int) round(count($asientos) * $ocupacion);
        foreach ($asientos as $i => $a) {
            // Repartidos por todo el plano, no todos adelante
            if ((($i * 7 + $salida->id) % count($asientos)) >= $n) {
                continue;
            }
            [$doc, $nombre] = $nombres[($i + $salida->id) % count($nombres)];
            DB::table('tra_pasajes')->insert(['salida_id' => $salida->id, 'asiento' => $a['n'], 'piso' => $a['piso'], 'categoria' => $a['cat'],
                'posicion' => $a['pos'], 'precio' => Transportes::precio($salida, $a['cat']), 'tdicod' => '1', 'doc' => $doc, 'nombre' => $nombre,
                'telefono' => '9652001'.str_pad((string) ($i % 100), 2, '0', STR_PAD_LEFT), 'estado' => 'VENDIDO', 'IdUsuario' => $this->admin->IdUsuario,
                'codigo' => strtoupper(Str::random(10)), 'grupo' => strtoupper(Str::random(10)), 'origen_venta' => 'CAJA',
                'embarcado_at' => $partio && $i % 9 !== 0 ? $salida->salida : null, 'embarcado_por' => $partio ? $this->admin->IdUsuario : null,
                'created_at' => now()->parse($salida->salida)->subDays(2), 'updated_at' => now()]);
            $this->sumar('pasajes vendidos');
        }
        if ($partio) {
            foreach ([['COMBUSTIBLE', 0.25], ['PEAJES Y PUERTO', 0.05], ['VIÁTICOS DEL PERSONAL', 0.06]] as [$concepto, $parte]) {
                DB::table('tra_gastos')->insert(['salida_id' => $salida->id, 'concepto' => $concepto,
                    'monto' => round(count($asientos) * (float) $salida->precio * $parte, 2), 'IdUsuario' => $this->admin->IdUsuario, 'created_at' => now()]);
            }
        }
    }

    /**
     * Reservas que se ven al entrar: en caja y por internet (esperando que la caja confirme el pago). Se renuevan cada
     * vez que se carga la demo, así nunca están vencidas.
     *
     * @param  array<string, list<int>>  $proximas  destino => salidas futuras
     */
    private function reservasDemo(array $proximas): void
    {
        $salidas = DB::table('tra_salidas')->where('id_empresa_negocio', $this->suc)->pluck('id');
        DB::table('tra_pasajes')->whereIn('salida_id', $salidas)->where('estado', 'RESERVADO')->delete();
        $pasajero = DB::table('tra_web_usuarios')->where('doc', '70000101')->value('id')
            ?? DB::table('tra_web_usuarios')->insertGetId(['tdicod' => '1', 'doc' => '70000101', 'nombre' => 'MARÍA FERNANDA RÍOS PANDURO',
                'celular' => '965100101', 'password' => bcrypt(Str::random(40)), 'created_at' => now(), 'updated_at' => now()]);
        // [destino, cuántos asientos, por internet, medio, operación, tramo hasta]
        foreach ([['HUANCAYO', 2, true, 'YAPE', '04512873', null], ['NAUTA', 1, true, 'PLIN', null, null],
            ['HUANCAYO', 1, false, null, null, 1], ['YURIMAGUAS', 2, false, null, null, null]] as $k => [$destino, $cuantos, $web, $medio, $operacion, $hasta]) {
            $salidaId = $proximas[$destino][0] ?? null;
            if (! $salidaId) {
                continue;
            }
            $unidad = DB::table('tra_unidades')->where('id', DB::table('tra_salidas')->where('id', $salidaId)->value('unidad_id'))->first();
            $libres = array_values(array_diff(array_keys(Transportes::asientosDe(Transportes::plano($unidad))),
                array_keys(Transportes::ocupados($salidaId, 0, $hasta ?? 99))));
            $pasajeros = [];
            foreach (array_slice($libres, $k * 3, $cuantos) as $j => $asiento) {
                $pasajeros[] = ['asiento' => (string) $asiento, 'tdicod' => '1', 'doc' => $web && $j === 0 ? '70000101' : '4530010'.$k.$j,
                    'nombre' => $web && $j === 0 ? 'MARÍA FERNANDA RÍOS PANDURO' : ($web ? 'JOSÉ ANTONIO RÍOS PANDURO' : 'CLIENTE QUE RESERVÓ '.($k + 1)),
                    'telefono' => '96510010'.($k + 1)];
            }
            if (! $pasajeros) {
                continue;
            }
            Transportes::reservar($this->suc, $web ? null : (int) $this->admin->IdUsuario, $salidaId, ['pasajeros' => $pasajeros, 'hasta' => $hasta],
                $web ? ['origen' => 'WEB', 'minutos' => 1440, 'web_usuario_id' => $pasajero, 'medio_web' => $medio, 'operacion_web' => $operacion] : ['minutos' => 1440]);
            $this->sumar($web ? 'reservas por internet' : 'reservas en caja');
        }
    }

    /** Colegio de ejemplo: grados con sus precios y alumnos (dos hermanos) con padres y apoderado, ya matriculados */
    private function colegio(): void
    {
        if (! Schema::hasTable('col_alumnos')) {
            return;
        }
        $cfg = Colegio::config($this->suc);
        if (! DB::table('col_grados')->where('id_empresa_negocio', $this->suc)->exists()) {
            foreach (Colegio::GRADOS_TIPICOS as $i => [$nivel, $grado]) {
                [$pension, $matricula] = match ($nivel) {
                    'INICIAL' => [180, 200], 'PRIMARIA' => [220, 250], default => [250, 280]
                };
                DB::table('col_grados')->insert(['nivel' => $nivel, 'grado' => $grado, 'seccion' => 'ÚNICA', 'pension' => $pension, 'matricula' => $matricula,
                    'inscripcion' => 150, 'orden' => $i + 1, 'activo' => 1, 'id_empresa_negocio' => $this->suc]);
            }
            $this->sumar('grados del colegio', count(Colegio::GRADOS_TIPICOS));
        }
        $grados = DB::table('col_grados')->where('id_empresa_negocio', $this->suc)->get()->keyBy(fn ($g) => $g->nivel.' '.$g->grado);
        // [dni, alumno, grado, nuevo, hermano del anterior, [padre], [madre]]
        $lista = [
            ['80100101', 'SEBASTIÁN ANDRÉ RÍOS VELA', 'PRIMARIA SEGUNDO', false, false, ['44100101', 'CARLOS ALBERTO RÍOS PINEDO', '965500101'], ['44100102', 'MARÍA ELENA VELA SANGAMA', '965500102']],
            ['80100102', 'VALENTINA SOFÍA RÍOS VELA', 'INICIAL 5 AÑOS', true, true, ['44100101', 'CARLOS ALBERTO RÍOS PINEDO', '965500101'], ['44100102', 'MARÍA ELENA VELA SANGAMA', '965500102']],
            ['80100103', 'DIEGO ALONSO TORRES HUAMÁN', 'SECUNDARIA PRIMERO', false, false, ['44100103', 'JORGE LUIS TORRES CHÁVEZ', '965500103'], ['44100104', 'ROSA ISABEL HUAMÁN QUISPE', '965500104']],
            ['80100104', 'CAMILA NICOLE PANDURO SOTO', 'PRIMARIA CUARTO', true, false, ['44100105', 'RENZO PANDURO DEL ÁGUILA', '965500105'], ['44100106', 'LUCÍA SOTO PIZANGO', '965500106']],
        ];
        $anterior = null;
        foreach ($lista as $i => [$dni, $nombre, $grado, $nuevo, $hermano, $padre, $madre]) {
            $aluId = DB::table('col_alumnos')->where('id_empresa_negocio', $this->suc)->where('dni', $dni)->value('alu_id');
            if (! $aluId) {
                $grupo = $hermano && $anterior ? (DB::table('col_alumnos')->where('alu_id', $anterior)->value('grupo_id')
                    ?: tap(DB::table('col_grupos')->insertGetId(['nombre' => 'FAMILIA RÍOS VELA', 'id_empresa_negocio' => $this->suc]),
                        fn ($g) => DB::table('col_alumnos')->where('alu_id', $anterior)->update(['grupo_id' => $g]))) : null;
                $aluId = DB::table('col_alumnos')->insertGetId(['codigo' => str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT), 'dni' => $dni, 'nombres' => $nombre,
                    'sexo' => str_contains($nombre, 'SOFÍA') || str_contains($nombre, 'NICOLE') ? 'F' : 'M', 'grupo_id' => $grupo, 'estado' => 'ACTIVO',
                    'id_empresa_negocio' => $this->suc, 'creado' => now()]);
                foreach ([['PADRE', $padre], ['MADRE', $madre]] as $j => [$tipo, [$doc, $nom, $tel]]) {
                    DB::table('col_responsables')->insert(['alu_id' => $aluId, 'tipo' => $tipo, 'clicod' => $this->cliente($doc, $nom, $tel),
                        'paga' => $j === (int) ($i % 2), 'id_empresa_negocio' => $this->suc]);
                }
                $this->sumar('alumnos');
            }
            if (isset($grados[$grado]) && ! DB::table('col_matriculas')->where('alu_id', $aluId)->where('anio', $cfg->anio)->exists()) {
                Colegio::matricular($this->admin, (int) $aluId, (int) $grados[$grado]->grado_id, (int) $cfg->anio, $nuevo);
            }
            $anterior = $aluId;
        }
    }

    private function clinica(): void
    {
        if (! Schema::hasTable('especialidad')) {
            return;
        }
        $consultas = $this->categoria('CONSULTAS Y TRATAMIENTOS', '#0d9488');
        foreach ([['MEDICINA GENERAL', 'CONSULTA MEDICINA GENERAL', 40, 0, 0], ['ODONTOLOGÍA', 'CONSULTA ODONTOLÓGICA', 50, 1, 0],
            ['PEDIATRÍA', 'CONSULTA PEDIATRÍA', 60, 0, 0], ['VETERINARIA', 'CONSULTA VETERINARIA', 35, 0, 1]] as [$esp, $servicio, $precio, $odonto, $vet]) {
            $producto = $this->producto($consultas, $servicio, $precio, 0, 2, null);
            if (! DB::table('especialidad')->where('id_empresa_negocio', $this->suc)->where('esp_des', $esp)->exists()) {
                DB::table('especialidad')->insert(['esp_des' => $esp, 'IdProducto' => $producto, 'odontograma' => $odonto, 'veterinaria' => $vet,
                    'activo' => 1, 'id_empresa_negocio' => $this->suc]);
                $this->sumar('especialidades');
            }
        }
        foreach ([['PROFILAXIS DENTAL', 80], ['CURACIÓN CON RESINA', 120], ['EXTRACCIÓN SIMPLE', 90], ['ORTODONCIA (CUOTA MENSUAL)', 150]] as [$nombre, $precio]) {
            $this->producto($consultas, $nombre, $precio, 0, 2, null);
        }
        foreach ([['73000101', 'ANA MARÍA VELA SANGAMA', 'F', 34], ['73000102', 'JOSÉ MANUEL ACOSTA PIZANGO', 'M', 52], ['73000103', 'VALERIA NICOLE HUAYMACARI', 'F', 8]] as $i => [$dni, $nombre, $sexo, $edad]) {
            if (! DB::table('historia_clinica as h')->join('cliente as c', 'c.clicod', '=', 'h.clicod')->where('h.id_empresa_negocio', $this->suc)
                ->where('c.rucemp', $this->ruc)->where('c.clinum', $dni)->where('h.tipo', 'PERSONA')->exists()) {
                Clinica::crearPaciente($this->admin, ['clinum' => $dni, 'clinom' => $nombre, 'telefono' => '96540010'.($i + 1), 'sexo' => $sexo,
                    'fecha_nac' => now()->subYears($edad)->toDateString()]);
                $this->sumar('pacientes');
            }
        }
        if (! DB::table('historia_clinica')->where('id_empresa_negocio', $this->suc)->where('mascota', 'FIRULAIS')->exists()) {
            Clinica::crearPaciente($this->admin, ['tipo' => 'MASCOTA', 'clinum' => '70000101', 'clinom' => 'MARÍA FERNANDA RÍOS PANDURO', 'mascota' => 'FIRULAIS',
                'especie' => 'CANINO', 'raza' => 'MESTIZO', 'sexo' => 'M']);
            $this->sumar('pacientes');
        }
    }

    /**
     * Panadería: insumos, panes con su receta por bolsa, panaderos, bodegas con pedido fijo y las últimas 3 semanas
     * de producción, reparto liquidado, sobrantes, pagos y cobros (para que el cuadre, la sugerencia y los reportes
     * se vean con movimiento). La historia se arma una sola vez; hoy queda la producción de la madrugada y el reparto en ruta.
     */
    private function panaderia(): void
    {
        if (! Schema::hasTable('pan_fijos')) {
            return;
        }
        $catInsumos = $this->categoria('INSUMOS DE PANADERÍA', '#a16207');
        $insumos = [];
        foreach ([['HARINA PANADERA', 'KGM', 3.20, 3000], ['MANTECA VEGETAL', 'KGM', 9.50, 150], ['AZÚCAR RUBIA', 'KGM', 3.80, 200], ['SAL', 'KGM', 1.50, 60],
            ['LEVADURA FRESCA', 'KGM', 14.00, 60], ['HUEVOS', 'NIU', 0.50, 2000], ['MANTEQUILLA', 'KGM', 22.00, 40]] as [$nombre, $ume, $costo, $stock]) {
            $insumos[$nombre] = $this->producto($catInsumos, $nombre, 0, $costo, 4, $stock, ['umecod' => $ume]);
        }
        $catPanes = $this->categoria('PANES', '#d97706');
        $catPasteleria = $this->categoria('PASTELERÍA', '#db2777');
        $panes = [];
        foreach ([['PAN FRANCÉS', 0.20], ['PAN DE YEMA', 0.30], ['PAN INTEGRAL', 0.30], ['CACHITO', 0.50], ['PAN CHABATA', 0.40]] as [$nombre, $precio]) {
            $panes[$nombre] = $this->producto($catPanes, $nombre, $precio, 0, 0, 0);
        }
        foreach ([['TORTA DE CHOCOLATE', 60], ['TORTA TRES LECHES', 70], ['ALFAJOR', 1.00], ['BOCADITOS (CIENTO)', 45]] as [$nombre, $precio]) {
            $this->producto($catPasteleria, $nombre, $precio, 0, 0, 0);
        }

        // Receta de una bolsa (50 kg de harina) y cuántos panes salen
        foreach ([
            'PAN FRANCÉS' => [1000, [['HARINA PANADERA', 50, 'KGM'], ['MANTECA VEGETAL', 1500, 'GRM'], ['SAL', 750, 'GRM'], ['AZÚCAR RUBIA', 500, 'GRM'], ['LEVADURA FRESCA', 600, 'GRM']]],
            'PAN DE YEMA' => [600, [['HARINA PANADERA', 25, 'KGM'], ['AZÚCAR RUBIA', 3, 'KGM'], ['MANTECA VEGETAL', 2, 'KGM'], ['HUEVOS', 30, 'NIU'], ['LEVADURA FRESCA', 400, 'GRM'], ['SAL', 300, 'GRM']]],
            'PAN INTEGRAL' => [500, [['HARINA PANADERA', 25, 'KGM'], ['MANTECA VEGETAL', 1, 'KGM'], ['AZÚCAR RUBIA', 1, 'KGM'], ['LEVADURA FRESCA', 400, 'GRM'], ['SAL', 300, 'GRM']]],
            'CACHITO' => [400, [['HARINA PANADERA', 20, 'KGM'], ['MANTEQUILLA', 3, 'KGM'], ['AZÚCAR RUBIA', 2, 'KGM'], ['HUEVOS', 20, 'NIU'], ['LEVADURA FRESCA', 400, 'GRM']]],
            'PAN CHABATA' => [500, [['HARINA PANADERA', 25, 'KGM'], ['MANTECA VEGETAL', 500, 'GRM'], ['SAL', 400, 'GRM'], ['LEVADURA FRESCA', 400, 'GRM']]],
        ] as $pan => [$rendimiento, $lineas]) {
            if (DB::table('pan_recetas')->where('IdProducto', $panes[$pan])->exists()) {
                continue;
            }
            $receta = DB::table('pan_recetas')->insertGetId(['IdProducto' => $panes[$pan], 'rendimiento' => $rendimiento, 'tanda' => 'BOLSA',
                'id_empresa_negocio' => $this->suc, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($lineas as [$insumo, $cantidad, $ume]) {
                DB::table('pan_receta_insumos')->insert(['receta_id' => $receta, 'IdInsumo' => $insumos[$insumo], 'cantidad' => $cantidad, 'umecod' => $ume]);
            }
            $this->sumar('recetas de pan');
        }

        $panaderos = [];
        foreach ([['RAÚL PANDURO', 'MAESTRO', 'BOLSA', 25], ['LUIS TUESTA', 'AYUDANTE', 'BOLSA', 15], ['MARCO AHUANARI', 'HORNERO', 'TURNO', 40],
            ['PEPE SAAVEDRA', 'REPARTIDOR', 'MES', 1200]] as [$nombre, $cargo, $forma, $tarifa]) {
            $panaderos[$cargo] = (int) (DB::table('pan_panaderos')->where('id_empresa_negocio', $this->suc)->where('nombre', $nombre)->value('id')
                ?? DB::table('pan_panaderos')->insertGetId(['nombre' => $nombre, 'cargo' => $cargo, 'forma_pago' => $forma, 'tarifa' => $tarifa, 'activo' => true,
                    'id_empresa_negocio' => $this->suc, 'created_at' => now()->subDays(30), 'updated_at' => now()]));
        }

        // Bodegas con su pedido fijo de todos los días y su precio por mayor
        $bodegas = [];
        foreach ([['10700000301', 'BODEGA ROSITA', 'JR. PEVAS 320', 320, 60], ['10700000302', 'MINIMARKET DON PEPE', 'AV. GRAU 1105', 300, 50],
            ['10700000303', 'BODEGA LA ESQUINA', 'CALLE PUTUMAYO 88', 260, 50], ['10700000304', 'TIENDA SAN JUAN', 'AV. QUIÑONES 2410', 240, 40],
            ['10700000305', 'BODEGA EL AHORRO', 'JR. NANAY 512', 200, 40]] as [$doc, $nombre, $direccion, $frances, $yema]) {
            $clicod = $this->cliente($doc, $nombre, null, $direccion);
            $bodegas[] = $clicod;
            foreach ([['PAN FRANCÉS', 0.17], ['PAN DE YEMA', 0.25]] as [$pan, $precio]) {
                DB::table('pan_precios_cliente')->updateOrInsert(['clicod' => $clicod, 'IdProducto' => $panes[$pan]], ['precio' => $precio, 'id_empresa_negocio' => $this->suc]);
            }
            if (! DB::table('pan_fijos')->where('id_empresa_negocio', $this->suc)->where('clicod', $clicod)->exists()) {
                PanaderiaReparto::guardarFijo($this->admin, ['clicod' => $clicod, 'turno' => 'MADRUGADA', 'dias' => [1, 2, 3, 4, 5, 6, 7], 'repartidor' => 'PEPE SAAVEDRA',
                    'lineas' => [['IdProducto' => $panes['PAN FRANCÉS'], 'cantidad' => $frances], ['IdProducto' => $panes['PAN DE YEMA'], 'cantidad' => $yema]]]);
                $this->sumar('pedidos fijos');
            }
        }

        if (DB::table('pan_producciones')->where('id_empresa_negocio', $this->suc)->exists()) {
            return;
        }
        $hornean = [$panaderos['MAESTRO'], $panaderos['AYUDANTE']];
        for ($atras = 20; $atras >= 0; $atras--) {
            $fecha = now()->subDays($atras)->toDateString();
            Panaderia::producir($this->admin, $panes['PAN FRANCÉS'], ['fecha' => $fecha, 'turno' => 'MADRUGADA', 'tandas' => 1, 'producido' => 980,
                'panaderos' => [...$hornean, $panaderos['HORNERO']]]);
            Panaderia::producir($this->admin, $panes['PAN DE YEMA'], ['fecha' => $fecha, 'turno' => 'MADRUGADA', 'tandas' => 0.5, 'producido' => 290, 'panaderos' => $hornean]);
            Panaderia::producir($this->admin, $panes['PAN FRANCÉS'], ['fecha' => $fecha, 'turno' => 'TARDE', 'tandas' => 0.5, 'producido' => 485, 'panaderos' => $hornean]);
            $this->sumar('producciones', 3);
            PanaderiaReparto::cargarFijos($this->admin, $fecha);
            if ($atras === 0) {
                break;
            }
            // Al volver: unos panes devueltos; lo que sobró en la panadería se da de baja ese día
            foreach (DB::table('pan_repartos')->where('id_empresa_negocio', $this->suc)->where('fecha', $fecha)->where('estado', 'RUTA')->pluck('id') as $reparto) {
                $lineas = DB::table('pan_reparto_detalle')->where('reparto_id', $reparto)->get()
                    ->mapWithKeys(fn ($l) => [$l->id => ['devuelto' => (int) $l->IdProducto === $panes['PAN FRANCÉS'] ? (($reparto + $atras) % 4) * 3 : 0, 'malogrado' => 0]])->all();
                PanaderiaReparto::liquidar($this->admin, $reparto, $lineas, 0, null);
                $this->sumar('repartos');
            }
            foreach (Panaderia::cuadre($this->suc, $fecha) as $fila) {
                if ($fila->sobra > 0 && $fila->stock > 0) {
                    $merma = Mermas::registrar($this->admin, Producto::find($fila->IdProducto), ['cantidad' => min($fila->sobra, $fila->stock), 'umecod' => 'NIU',
                        'motivo' => 'MALOGRADO', 'observacion' => 'SOBRANTE DEL DÍA']);
                    DB::table('mermas')->where('merma_id', $merma)->update(['fecha' => $fecha]);
                }
            }
        }

        // Cobros de las bodegas (con un medio que no sea efectivo: la demo no tiene turno abierto) y pagos a panaderos
        $medio = (int) DB::table('medios_pagos')->where('id_empresa_negocio', $this->suc)->whereRaw("UPPER(nom_med_pag) != 'EFECTIVO'")->value('id_med_pag');
        if ($medio) {
            foreach (PanaderiaReparto::saldos($this->suc) as $i => $b) {
                if ($b->saldo > 0) {
                    PanaderiaReparto::cobrar($this->admin, (int) $b->clicod, round($b->saldo * ($i % 2 ? 0.6 : 0.85), 1), $medio, null, 'PAGO SEMANAL');
                    $this->sumar('cobros a bodegas');
                }
            }
        }
        $medio = $medio ?: (int) DB::table('medios_pagos')->where('id_empresa_negocio', $this->suc)->value('id_med_pag');
        if ($medio) {
            $pan = fn (string $cargo) => DB::table('pan_panaderos')->find($panaderos[$cargo]);
            foreach ([[20, 14], [13, 7]] as [$desde, $hasta]) {
                PanaderiaPagos::pagar($this->admin, $pan('MAESTRO'), now()->subDays($desde)->toDateString(), now()->subDays($hasta)->toDateString(), $medio);
                PanaderiaPagos::pagar($this->admin, $pan('AYUDANTE'), now()->subDays($desde)->toDateString(), now()->subDays($hasta)->toDateString(), $medio);
                $this->sumar('pagos a panaderos', 2);
            }
            PanaderiaPagos::movimiento($this->admin, $pan('AYUDANTE'), ['tipo' => 'ADELANTO', 'monto' => 50, 'fecha' => now()->subDays(3)->toDateString(),
                'nota' => 'PARA SU PASAJE', 'id_med_pag' => $medio]);
            PanaderiaPagos::movimiento($this->admin, $pan('MAESTRO'), ['tipo' => 'BONO', 'monto' => 30, 'fecha' => now()->subDays(1)->toDateString(), 'nota' => 'BUEN RENDIMIENTO']);
        }
    }
}

<?php

namespace App\Support;

use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipos de negocio: al crear una empresa desde el panel admin.tushpa.app se elige el rubro y su usuario administrador
 * arranca solo con el menú de ese rubro (luego el panel puede quitar o agregar opciones).
 * Los módulos se nombran por su URL, que es igual en todas las bases (los mod_id pueden variar).
 */
class Rubros
{
    /** Lo que usa cualquier negocio: ventas, caja, SUNAT, productos, compras y almacén */
    private const BASE = [
        '/inicio', '/dashboard', '/actividad', '/turnos', '/turnos/listado', '/ventas', '/notas', '/sunat/envios', '/sunat/resumenes', '/sunat/buzon',
        '/reportes/ventas', '/reportes/sunat', '/reportes/ventas-cliente', '/reportes/ventas-producto', '/reportes/productos-ranking',
        '/reportes/ventas-detallado', '/reportes/ventas-producto-detalle', '/reportes/registro-ventas', '/reportes/registro-compras', '/reportes/registro-no-domiciliados',
        '/clientes', '/proveedores', '/usuarios', '/empresas', '/sucursales', '/mediospagos', '/categorias', '/productos',
        '/impresoras', '/apariencia', '/avisos-telegram', '/sedes', '/compras', '/ordenes-compra', '/gastos', '/centros-costo', '/activos-fijos', '/almacenes', '/kardex', '/kardex/stock', '/kardex/inventario', '/kardex/sunat', '/cuentas/cobrar', '/cuentas/pagar', '/flujo-caja', '/bancos', '/soporte',
        '/respaldo', '/bitacora', '/mis-comprobantes', '/sunat/consulta-cpe', '/contabilidad-dbf', '/pedidos',
    ];

    /** Contabilidad completa: libros, registro de ventas y compras, SIRE, tributos, planilla, asistencia y CONCAR */
    private const CONTABLE = [
        '/contabilidad/plan', '/contabilidad/registro/ventas', '/contabilidad/registro/compras', '/contabilidad/centralizar/ventas',
        '/contabilidad/centralizar/compras', '/contabilidad/diario', '/contabilidad/mayor', '/contabilidad/balance', '/contabilidad/estados', '/concar', '/bancos', '/centros-costo', '/activos-fijos',
    ];

    /**
     * Módulos que se le pueden agregar a cualquier empresa desde el panel (si quiere ampliar su sistema).
     * Se suman al menú de sus administradores sin quitarle nada.
     */
    public const ADICIONALES = [
        'CONTABILIDAD' => ['icono' => 'fa-calculator', 'nombre' => 'Contabilidad', 'detalle' => 'Plan contable, registro de ventas y compras, libros diario y mayor, balance, estados financieros y CONCAR',
            'modulos' => self::CONTABLE],
        'SIRE' => ['icono' => 'fa-landmark', 'nombre' => 'SIRE y tributos', 'detalle' => 'Propuestas RVIE / RCE de SUNAT y resumen tributario del mes',
            'modulos' => ['/sire/ventas', '/sire/compras', '/sire/credenciales', '/tributos']],
        'PLANILLA' => ['icono' => 'fa-file-signature', 'nombre' => 'Planilla', 'detalle' => 'Trabajadores, planillas y boletas de pago',
            'modulos' => ['/planilla/trabajadores', '/planilla', '/planilla/parametros', '/planilla/costo-laboral']],
        'ASISTENCIA' => ['icono' => 'fa-user-clock', 'nombre' => 'Asistencia', 'detalle' => 'Marcación, turnos, tareo y reporte de jornadas',
            'modulos' => ['/asistencia', '/asistencia/motivos', '/asistencia/tareo', '/asistencia/jornadas', '/asistencia/matriz', '/asistencia/turnos', '/asistencia/configuracion']],
        'TIENDA' => ['icono' => 'fa-bag-shopping', 'nombre' => 'Tienda virtual', 'detalle' => 'Catálogo en línea con pedidos (según su plan)',
            'modulos' => ['/tienda/configuracion']],
        'FIDELIZACION' => ['icono' => 'fa-gift', 'nombre' => 'Puntos y premios', 'detalle' => 'Fidelización de clientes con puntos',
            'modulos' => ['/fidelizacion']],
        'GUIAS' => ['icono' => 'fa-truck', 'nombre' => 'Guías de remisión', 'detalle' => 'Guías electrónicas SUNAT',
            'modulos' => ['/guias']],
    ];

    public const RUBROS = [
        'RESTOBAR' => ['icono' => 'fa-utensils', 'nombre' => 'Restobar', 'ejemplos' => 'Restaurante, cafetería, discoteca, bar', 'modulos' => [
            '/comandas', '/comandas/punto-venta', '/promotores', '/discoteca', '/dedicatorias', '/pv', '/punto-venta', '/pisos', '/mesas', '/cocina', '/llamador', '/reservas', '/motorizados', '/delivery', '/delivery/liquidacion', '/delivery/reporte', '/carta/configuracion', '/recetas', '/entradas', '/preparados', '/mermas', '/reportes/consumo-insumos', '/productos?tipo=4', '/productos?tipo=6',
            '/reportes/ventas-vendedor', '/reportes/ventas-delivery', '/reportes/consumo-cajas', '/reportes/descuentos-cortesias', '/control-insumos',
            '/cupones', '/promociones', '/reportes/propinas', '/metas-mozos', '/encuestas', '/autoservicio', '/reportes/tiempos-cocina', '/cocina/que-preparar',
        ]],
        'GENERAL' => ['icono' => 'fa-cart-shopping', 'nombre' => 'Comercio general', 'ejemplos' => 'Comercio, ferretería, construcción, lavandería', 'modulos' => [
            '/punto-venta', '/punto-venta-ia', '/pv-movil', '/proformas', '/guias', '/inventarios', '/transferencias', '/kardex/movimiento?tipo=I',
            '/kardex/movimiento?tipo=E', '/productos?tipo=6', '/reportes/rentabilidad', '/reportes/compras', '/cuentas/cobrar/reporte',
            '/series', '/reportes/mercaderia-parada',
        ]],
        'FARMACIA' => ['icono' => 'fa-briefcase-medical', 'nombre' => 'Farmacia / botica', 'ejemplos' => 'Farmacia, botica (PV Farmacia con lotes y vencimientos)', 'modulos' => [
            '/pv-farmacia', '/lotes', '/farmacia/principios', '/farmacia/laboratorios', '/farmacia/tipos', '/inventarios', '/transferencias', '/kardex/movimiento?tipo=I', '/kardex/movimiento?tipo=E',
            '/proformas', '/reportes/rentabilidad', '/reportes/compras', '/reportes/mercaderia-parada',
        ]],
        'GRIFO' => ['icono' => 'fa-gas-pump', 'nombre' => 'Grifo', 'ejemplos' => 'Grifo, estación de servicio (PV Grifo)', 'modulos' => [
            '/pv-grifo', '/punto-venta', '/inventarios', '/kardex/movimiento?tipo=I', '/kardex/movimiento?tipo=E', '/cuentas/cobrar/reporte', '/guias',
        ]],
        'HOTELERIA' => ['icono' => 'fa-bed', 'nombre' => 'Hotelería', 'ejemplos' => 'Hotel, hospedaje con restaurante', 'modulos' => [
            '/hotel', '/hotel/reporte', '/reservas', '/comandas', '/comandas/punto-venta', '/promotores', '/pv', '/punto-venta', '/pisos', '/mesas', '/cocina', '/llamador', '/productos?tipo=4',
            '/reportes/consumo-cajas', '/control-insumos', '/reportes/tiempos-cocina', '/cocina/que-preparar',
        ]],
        'GIMNASIO' => ['icono' => 'fa-dumbbell', 'nombre' => 'Gimnasio', 'ejemplos' => 'Gimnasio, academia (membresías y control de ingreso)', 'modulos' => [
            '/gimnasio', '/gimnasio/acceso', '/gimnasio/entrenador', '/gimnasio/reporte', '/pv',
        ]],
        'ESTACIONAMIENTO' => ['icono' => 'fa-square-parking', 'nombre' => 'Estacionamiento', 'ejemplos' => 'Playa de estacionamiento, valet parking, cochera', 'modulos' => [
            '/estacionamiento', '/estacionamiento/abonados', '/estacionamiento/reporte',
        ]],
        'CLUB' => ['icono' => 'fa-people-group', 'nombre' => 'Club / asociación', 'ejemplos' => 'Club, asociación (socios y cuotas)', 'modulos' => [
            '/socios', '/punto-venta', '/comandas', '/pv',
        ]],
        'CLINICA' => ['icono' => 'fa-stethoscope', 'nombre' => 'Clínica / consultorio', 'ejemplos' => 'Clínica, consultorio, odontología', 'modulos' => [
            '/clinica', '/clinica/agenda', '/clinica/especialidades', '/clinica/tratamientos', '/clinica/reportes', '/punto-venta',
        ]],
        // Préstamos con cobro diario ("gota a gota"), semanal o mensual: no vende ni emite comprobantes
        'PRESTAMOS' => ['icono' => 'fa-hand-holding-dollar', 'nombre' => 'Préstamos', 'ejemplos' => 'Préstamos diarios, cobranza en ruta y morosidad', 'sin_base' => true, 'modulos' => [
            '/inicio', '/usuarios', '/empresas', '/sucursales', '/soporte', '/respaldo', '/bitacora',
            '/prestamos', '/prestamos/clientes', '/prestamos/cobranza', '/prestamos/reportes', '/prestamos/configuracion',
        ]],
        // Colegio: alumnos, matrícula, pensiones (con descuento de hermanos y por adelantado), sorteo y morosidad
        'COLEGIO' => ['icono' => 'fa-school', 'nombre' => 'Colegio', 'ejemplos' => 'Colegios, academias, nidos: matrículas y pensiones', 'modulos' => [
            '/colegio', '/colegio/reportes', '/colegio/sorteo', '/colegio/configuracion',
        ]],
        // Courier: envío de encomiendas y carga entre agencias, con rastreo público
        'COURIER' => ['icono' => 'fa-truck-fast', 'nombre' => 'Courier / envíos', 'ejemplos' => 'Encomiendas y carga entre agencias, con rastreo', 'modulos' => [
            '/courier', '/courier/manifiestos', '/courier/reparto', '/courier/reportes', '/courier/creditos', '/courier/reclamos', '/courier/tarifas',
            '/motorizados', '/punto-venta',
        ]],
        // Transportes: pasajes terrestres, fluviales, aéreos y en tren con número de asiento sobre el plano de cada unidad,
        // y las encomiendas que van en sus buses (el courier)
        'TRANSPORTES' => ['icono' => 'fa-bus', 'nombre' => 'Transportes', 'ejemplos' => 'Pasajes en bus, lancha, avión o tren con plano de asientos', 'modulos' => [
            '/transportes', '/transportes/embarque', '/transportes/salidas', '/transportes/unidades', '/transportes/rutas', '/transportes/reporte', '/punto-venta',
            '/courier', '/courier/manifiestos', '/courier/reportes', '/courier/creditos', '/courier/reclamos', '/courier/tarifas',
        ]],
        // Agencia de viajes: vende pasajes de otras empresas (aerolíneas, buses, lanchas) con varios pasajeros por venta,
        // su comisión y su cargo por servicio; cómo factura se elige en Configurar agencia
        'AGENCIA' => ['icono' => 'fa-plane-departure', 'nombre' => 'Agencia de viajes', 'ejemplos' => 'Venta de pasajes aéreos, de bus o lancha, con comisiones', 'modulos' => [
            '/agencia', '/agencia/proveedores', '/agencia/reporte', '/agencia/configuracion', '/punto-venta', '/proformas', '/cuentas/cobrar/reporte',
        ]],
        // Avícola: distribuidora de pollo vivo (venta por peso con jabas y precio del día), pollería (beneficio y partes) y granja
        'AVICOLA' => ['icono' => 'fa-pollo', 'nombre' => 'Avícola', 'ejemplos' => 'Pollo vivo por peso, jabas, pollería y granja', 'modulos' => [
            '/avicola', '/avicola/clientes', '/avicola/ingresos', '/avicola/beneficio', '/avicola/granja', '/avicola/mermas', '/avicola/reportes', '/avicola/configuracion',
            '/punto-venta', '/pv-movil', '/proformas', '/guias', '/inventarios', '/kardex/movimiento?tipo=I', '/kardex/movimiento?tipo=E',
            '/reportes/rentabilidad', '/reportes/compras', '/cuentas/cobrar/reporte',
        ]],
        // Panadería: receta por bolsa con su rendimiento, producción por turno (saca insumos y suma panes) y cuadre del día
        'PANADERIA' => ['icono' => 'fa-bread-slice', 'nombre' => 'Panadería / pastelería', 'ejemplos' => 'Producción por bolsa, costo por pan y sobrantes', 'modulos' => [
            '/panaderia/produccion', '/panaderia/recetas', '/panaderia/cuadre', '/panaderia/panaderos', '/panaderia/reparto', '/panaderia/encargos', '/panaderia/reportes', '/punto-venta', '/pv-movil', '/proformas', '/productos?tipo=4', '/mermas',
            '/inventarios', '/kardex/movimiento?tipo=I', '/kardex/movimiento?tipo=E', '/reportes/rentabilidad', '/reportes/compras', '/cuentas/cobrar/reporte',
        ]],
        // Estudio contable o empresa que solo lleva su contabilidad (sin vender con el sistema)
        'CONTABLE' => ['icono' => 'fa-calculator', 'nombre' => 'Contabilidad', 'ejemplos' => 'Estudio contable, contabilidad de la empresa, SIRE, planilla', 'sin_base' => true, 'modulos' => [
            '/inicio', '/usuarios', '/empresas', '/sucursales', '/clientes', '/proveedores', '/soporte', '/respaldo', '/bitacora',
            ...self::CONTABLE,
            '/sire/ventas', '/sire/compras', '/sire/credenciales', '/tributos', '/sunat/buzon',
            '/planilla/trabajadores', '/planilla', '/planilla/parametros',
            '/asistencia', '/asistencia/motivos', '/asistencia/tareo', '/asistencia/jornadas', '/asistencia/matriz', '/asistencia/turnos', '/asistencia/configuracion',
        ]],
        // Estudio contable con las empresas de sus clientes: cada una con su contabilidad, SIRE, planilla y asistencia
        'ESTUDIO' => ['icono' => 'fa-building-columns', 'nombre' => 'Estudio contable (multiempresa)', 'ejemplos' => 'Estudio contable que lleva muchas empresas: SIRE, DBF, contabilidad, planilla', 'sin_base' => true, 'estudio' => true, 'modulos' => [
            '/inicio', '/estudio', '/usuarios', '/empresas', '/sucursales', '/clientes', '/proveedores', '/soporte', '/respaldo', '/bitacora',
            ...self::CONTABLE,
            '/sire/ventas', '/sire/compras', '/sire/credenciales', '/tributos', '/sunat/buzon',
            '/planilla/trabajadores', '/planilla', '/planilla/parametros',
            '/asistencia', '/asistencia/motivos', '/asistencia/tareo', '/asistencia/jornadas', '/asistencia/matriz', '/asistencia/turnos', '/asistencia/configuracion',
        ]],
        'COMPLETO' => ['icono' => 'fa-table-cells', 'nombre' => 'Todo el menú', 'ejemplos' => 'Todas las opciones del sistema', 'modulos' => ['*']],
    ];

    /**
     * Qué opciones del sistema tienen sentido en cada rubro (para no mostrarle a una farmacia "Preparado" o "Es combustible").
     * Lo que no está aquí lo usan todos. COMPLETO o sin rubro = todo.
     */
    private const FUNCIONES = [
        'preparados' => ['RESTOBAR', 'HOTELERIA', 'CLUB'],
        'insumos' => ['RESTOBAR', 'HOTELERIA', 'CLUB', 'PANADERIA'],
        'combustible' => ['GRIFO'],
        'lotes' => ['FARMACIA', 'GENERAL', 'CLINICA'],
        'farmacia' => ['FARMACIA', 'CLINICA'],
        'series' => ['GENERAL'],
        'restaurante' => ['RESTOBAR', 'HOTELERIA', 'CLUB'],
        'doctores' => ['CLINICA'],
        'panaderia' => ['PANADERIA'],
        'agencia' => ['AGENCIA'],
        'entrenadores' => ['GIMNASIO'],
        'cobradores' => ['PRESTAMOS'],
    ];

    /** Rol => opción que lo habilita: mozo, promotor y motorizado son de restaurante; doctor de clínica; entrenador de gimnasio */
    private const ROLES = [8 => 'restaurante', 13 => 'restaurante', 12 => 'restaurante', 16 => 'restaurante', 10 => 'doctores', 11 => 'entrenadores', 14 => 'cobradores'];

    /** ¿Este rol tiene sentido en el rubro de la empresa? (administrador y cajero, siempre) */
    public static function permiteRol(int $rol): bool
    {
        return ! isset(self::ROLES[$rol]) || self::permite(self::ROLES[$rol]);
    }

    /**
     * Rubros que entran desde el celular con un código (login móvil): los que tienen mozos (restobar, hotel con
     * restaurante, club) y préstamos (cobradores en la calle). Los demás solo usan usuario y contraseña.
     */
    public const LOGIN_MOVIL = ['RESTOBAR', 'HOTELERIA', 'CLUB', 'PRESTAMOS'];

    /** ¿La empresa usa el login móvil? Sin rubro (se ve todo) también; en la demo, según el rubro elegido */
    public static function usaLoginMovil(?string $rubro = null): bool
    {
        $rubro ??= self::actual();

        return $rubro === null || in_array($rubro, self::LOGIN_MOVIL, true);
    }

    /** Clave de sesión con el rubro elegido en el login (empresa demo sin rubro) */
    public const SESION = 'rubro_elegido';

    /** ¿El login pide primero el tipo de negocio? Solo en la empresa del subdominio que no tiene rubro (ej. la demo) */
    public static function eligeEnLogin(): bool
    {
        $cliente = Tenancy::cliente();

        return $cliente !== null && blank($cliente->rubro);
    }

    /** Rubro de la empresa (o el elegido en el login de la demo); null = sin rubro, se ve todo */
    public static function actual(): ?string
    {
        $cliente = Tenancy::cliente();
        $rubro = $cliente === null ? null : ($cliente->rubro ?: session(self::SESION));

        return $rubro && isset(self::RUBROS[$rubro]) && $rubro !== 'COMPLETO' ? $rubro : null;
    }

    /** ¿Esta opción aplica al rubro de la empresa? (preparados, insumos, combustible, lotes, series, restaurante) */
    public static function permite(string $funcion): bool
    {
        $rubro = self::actual();

        return $rubro === null || ! isset(self::FUNCIONES[$funcion]) || in_array($rubro, self::FUNCIONES[$funcion], true);
    }

    /** @return array<int, int> Tipos de producto (promocion) que se pueden crear: 0 Producto, 4 Insumo, 2 Preparado, 6 Combo, 9 Servicio */
    public static function tiposProducto(): array
    {
        return array_values(array_filter([0, 4, 2, 6, 9], fn ($t) => match ($t) {
            4 => self::permite('insumos'),
            2 => self::permite('preparados'),
            default => true,
        }));
    }

    /**
     * El menú que se ve: en la demo, solo el del rubro elegido en el login; además lo que no corresponde al negocio
     * (MenuNegocio: tipo de local, «Tomar Pedido» sin pedidos, lo de otro rubro) se oculta.
     */
    public static function filtrarMenu(Collection $modulos): Collection
    {
        $rubro = session(self::SESION);
        if ($rubro && isset(self::RUBROS[$rubro]) && self::eligeEnLogin()) {
            $urls = self::urls($rubro);
            $modulos = $urls === ['*'] ? $modulos : $modulos->filter(fn ($m) => in_array($m->mod_url, $urls, true))->values();
        }

        return MenuNegocio::filtrar($modulos, Auth::user());
    }

    /**
     * Opciones propias de algún rubro (las que no son de todos ni se agregan desde el panel): a otro rubro no le sirven.
     *
     * @return array<int, string>
     */
    public static function exclusivas(): array
    {
        $deTodos = array_merge(self::BASE, ...array_column(self::ADICIONALES, 'modulos'));
        $propias = array_merge(...array_map(fn ($r) => $r['modulos'], array_values(array_filter(self::RUBROS, fn ($r) => $r['modulos'] !== ['*']))));

        return array_values(array_diff(array_unique($propias), $deTodos));
    }

    /** @return array<int, string> URLs del menú de un rubro */
    public static function urls(string $rubro): array
    {
        $r = self::RUBROS[$rubro] ?? self::RUBROS['GENERAL'];
        if ($r['modulos'] === ['*']) {
            return ['*'];
        }

        // El rubro contable no lleva ventas, caja ni almacén: solo su propio menú
        return array_values(array_unique(empty($r['sin_base']) ? array_merge(self::BASE, $r['modulos']) : $r['modulos']));
    }

    /**
     * Menú disponible agrupado como se ve en el sistema; sin las opciones "Pronto".
     * Si la base actual no tiene menú (el panel trabaja en la base central), se lee de la base del sistema.
     */
    public static function catalogo(): Collection
    {
        $base = config('tenancy.base_sistema');
        if (! Schema::hasTable('modulos') && $base && $base !== Tenancy::baseActual()) {
            return Tenancy::en($base, fn () => self::catalogo());
        }

        return DB::table('modulos')->whereNotNull('mod_url')->where('mod_url', '!=', '#')->where('mod_url', '!=', '')
            ->orderBy('mod_gen')->orderBy('mod_id')->get(['mod_id', 'mod_nom', 'mod_url', 'mod_gen'])->groupBy('mod_gen');
    }

    /** mod_id de la base actual para unas URLs ('*' = todo) */
    public static function ids(array $urls): array
    {
        return in_array('*', $urls, true)
            ? DB::table('modulos')->pluck('mod_id')->all()
            : DB::table('modulos')->whereIn('mod_url', $urls)->pluck('mod_id')->all();
    }
}

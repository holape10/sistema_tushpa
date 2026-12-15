<?php

namespace App\Http\Controllers;

use App\Support\Campanas;
use App\Support\Kardex;
use App\Support\Panaderia;
use App\Support\PanaderiaEncargos;
use App\Support\PreciosCompra;
use App\Support\Recetas;
use App\Support\Requerimientos;
use App\Support\Rubros;
use App\Support\Separados;
use App\Support\TableroInicio;
use App\View\Composers\MenuComposer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Pantalla de Inicio: cómo va el día, lo que hay que atender, lo que el sistema descubrió y los accesos que más usa
 * cada usuario. Todas sus opciones del menú siguen abajo, plegadas.
 */
class InicioController extends Controller
{
    /** Ícono (Font Awesome) y color de cada módulo, por su URL */
    private const ACCESOS = [
        '/dashboard' => ['fa-chart-line', '#f59e0b'],
        '/asistente' => ['fa-wand-magic-sparkles', '#7c3aed'],
        '/punto-venta' => ['fa-cash-register', '#0891b2'],
        '/pv-movil' => ['fa-mobile-screen-button', '#6366f1'],
        '/comandas' => ['fa-utensils', '#16a34a'],
        '/comandas/punto-venta' => ['fa-cash-register', '#ea580c'],
        '/promotores' => ['fa-star', '#c026d3'],
        '/turnos' => ['fa-money-bill-wave', '#2563eb'],
        '/turnos/listado' => ['fa-clock-rotate-left', '#14b8a6'],
        '/pv' => ['fa-rocket', '#dc2626'],
        '/pv-farmacia' => ['fa-prescription-bottle-medical', '#059669'],
        '/pv-grifo' => ['fa-gas-pump', '#ea580c'],
        '/hotel' => ['fa-hotel', '#7c3aed'],
        '/socios' => ['fa-id-card', '#db2777'],
        '/ventas' => ['fa-file-invoice-dollar', '#be185d'],
        '/notas' => ['fa-file-circle-minus', '#9f1239'],
        '/guias' => ['fa-truck-fast', '#0f766e'],
        '/proformas' => ['fa-file-signature', '#4f46e5'],
        '/ventas/masiva' => ['fa-layer-group', '#0891b2'],
        '/tienda/configuracion' => ['fa-store', '#64748b'],
        '/cuentas/cobrar' => ['fa-hand-holding-dollar', '#15803d'],
        '/cuentas/pagar' => ['fa-money-check-dollar', '#b91c1c'],
        '/compras' => ['fa-cart-shopping', '#c2410c'],
        '/gastos' => ['fa-receipt', '#a16207'],
        '/almacenes' => ['fa-warehouse', '#475569'],
        '/inventarios' => ['fa-clipboard-check', '#0369a1'],
        '/transferencias' => ['fa-right-left', '#7c3aed'],
        '/kardex' => ['fa-book', '#334155'],
        '/kardex/stock' => ['fa-boxes-stacked', '#ea580c'],
        '/kardex/sunat' => ['fa-file-contract', '#b91c1c'],
        '/kardex/movimiento' => ['fa-dolly', '#0d9488'],
        '/lotes' => ['fa-calendar-xmark', '#b45309'],
        '/productos' => ['fa-box-open', '#f97316'],
        '/categorias' => ['fa-table-list', '#7c3aed'],
        '/clientes' => ['fa-users', '#0284c7'],
        '/proveedores' => ['fa-truck-field', '#57534e'],
        '/usuarios' => ['fa-users-gear', '#3b82f6'],
        '/empresas' => ['fa-building', '#1e3a8a'],
        '/sucursales' => ['fa-shop', '#0e7490'],
        '/mediospagos' => ['fa-credit-card', '#9333ea'],
        '/tipo-cambio' => ['fa-dollar-sign', '#16a34a'],
        '/impresoras' => ['fa-print', '#374151'],
        '/importar-antiguo' => ['fa-file-import', '#64748b'],
        '/pisos' => ['fa-building-columns', '#a855f7'],
        '/mesas' => ['fa-chair', '#ca8a04'],
        '/cocina' => ['fa-fire-burner', '#dc2626'],
        '/reservas' => ['fa-calendar-check', '#0d9488'],
        '/motorizados' => ['fa-motorcycle', '#e11d48'],
        '/sunat/envios' => ['fa-cloud-arrow-up', '#1e3a8a'],
        '/sunat/resumenes' => ['fa-file-zipper', '#831843'],
        '/sire' => ['fa-landmark', '#1e40af'],
        '/tributos' => ['fa-scale-balanced', '#92400e'],
        '/fidelizacion' => ['fa-award', '#db2777'],
        '/gimnasio' => ['fa-dumbbell', '#ea580c'],
        '/gimnasio/acceso' => ['fa-door-open', '#16a34a'],
        '/gimnasio/entrenador' => ['fa-person-running', '#7c3aed'],
        '/clinica' => ['fa-stethoscope', '#059669'],
        '/clinica/agenda' => ['fa-calendar-days', '#0891b2'],
        '/asistencia' => ['fa-user-clock', '#52525b'],
        '/planilla' => ['fa-money-check', '#0f766e'],
        '/planilla/trabajadores' => ['fa-id-badge', '#2563eb'],
        '/contabilidad' => ['fa-scale-balanced', '#ea580c'],
        '/concar' => ['fa-file-export', '#475569'],
        '/soporte' => ['fa-headset', '#1f2937'],
        '/estacionamiento' => ['fa-square-parking', '#1d4ed8'],
        '/estacionamiento/abonados' => ['fa-id-card', '#0e7490'],
        '/courier' => ['fa-truck-fast', '#ea580c'],
        '/courier/tarifas' => ['fa-route', '#0f766e'],
        '/courier/manifiestos' => ['fa-clipboard-list', '#0369a1'],
        '/courier/reparto' => ['fa-motorcycle', '#e11d48'],
        '/courier/reportes' => ['fa-chart-column', '#7c3aed'],
        '/courier/creditos' => ['fa-handshake', '#15803d'],
        '/courier/reclamos' => ['fa-comment-dots', '#b45309'],
        '/avicola' => ['fa-scale-balanced', '#ea580c'],
        '/avicola/clientes' => ['fa-users', '#15803d'],
        '/avicola/ingresos' => ['fa-truck-ramp-box', '#0369a1'],
        '/avicola/beneficio' => ['fa-drumstick-bite', '#dc2626'],
        '/avicola/granja' => ['fa-egg', '#ca8a04'],
        '/avicola/mermas' => ['fa-skull-crossbones', '#64748b'],
        '/avicola/reportes' => ['fa-chart-column', '#7c3aed'],
        '/avicola/configuracion' => ['fa-gear', '#475569'],
        '/panaderia/produccion' => ['fa-bread-slice', '#b45309'],
        '/panaderia/recetas' => ['fa-scroll', '#0f766e'],
        '/panaderia/cuadre' => ['fa-scale-balanced', '#7c3aed'],
        '/panaderia/panaderos' => ['fa-users', '#15803d'],
        '/panaderia/reparto' => ['fa-truck', '#0369a1'],
        '/panaderia/encargos' => ['fa-cake-candles', '#db2777'],
        '/panaderia/reportes' => ['fa-chart-column', '#7c3aed'],
        '/agencia' => ['fa-plane-departure', '#2563eb'],
        '/agencia/proveedores' => ['fa-handshake', '#0f766e'],
        '/agencia/reporte' => ['fa-chart-column', '#7c3aed'],
        '/agencia/configuracion' => ['fa-gear', '#475569'],
    ];

    /** Ícono de reserva por grupo del menú, cuando el módulo no tiene uno propio */
    private const POR_GRUPO = [
        'Ventas' => 'fa-file-invoice-dollar', 'Compras' => 'fa-cart-shopping', 'Almacén' => 'fa-warehouse',
        'Mantenimiento' => 'fa-gear', 'Contactos' => 'fa-address-book', 'Asistencia' => 'fa-user-clock',
        'Planilla' => 'fa-money-check', 'Contabilidad' => 'fa-scale-balanced', 'SUNAT' => 'fa-cloud-arrow-up',
        'SIRE' => 'fa-landmark', 'Cuentas' => 'fa-hand-holding-dollar', 'Restaurante' => 'fa-utensils', 'Gimnasio' => 'fa-dumbbell', 'Estacionamiento' => 'fa-square-parking', 'Clínica' => 'fa-stethoscope',
        'Courier' => 'fa-truck-fast', 'Transportes' => 'fa-bus', 'Avícola' => 'fa-pollo', 'Panadería' => 'fa-bread-slice', 'Agencia de viajes' => 'fa-plane-departure',
    ];

    private const COLORES = ['#2563eb', '#16a34a', '#dc2626', '#7c3aed', '#ea580c', '#0891b2', '#db2777', '#ca8a04', '#0f766e', '#4f46e5'];

    public function index(): View
    {
        $user = Auth::user();
        $modulos = Rubros::filtrarMenu($user->modulos()->orderBy('mod_id')->get())
            ->filter(fn ($m) => $m->mod_url && $m->mod_url !== '#' && $m->mod_url !== '/inicio');

        $esReporte = fn ($m) => str_starts_with($m->mod_nom, 'Reporte') || str_contains($m->mod_url, 'reporte');
        $grupos = $modulos->reject($esReporte)->groupBy('mod_gen')
            ->map(fn (Collection $mods) => $mods->values()->map(fn ($m, $i) => $this->acceso($m, $i)));
        // Lo principal primero, luego el resto en el orden del menú
        $grupos = $grupos->sortBy(fn ($v, $grupo) => $grupo === 'Principal' ? 0 : 1);
        $reportes = $modulos->filter($esReporte)->values()->map(fn ($m) => [
            'nombre' => trim(preg_replace('/^Reporte:?\s*/i', '', $m->mod_nom)), 'url' => url($m->mod_url),
        ]);

        $suc = (int) $user->id_empresa_negocio;
        $porAcabarse = $user->esAdminOCaja() ? $this->porAcabarse($suc) : null;
        // Separados pendientes: cuánto falta cobrar, cuáles vencieron y cuáles ya se pueden entregar
        $separados = $user->puedeCobrar() ? Separados::resumen($suc) : null;
        // Los productos que ganan menos porque subió su costo
        $preciosCosto = $user->esAdmin() || $user->tieneModulo('/productos') ? PreciosCompra::sugerencias($suc)->count() : 0;
        // La próxima campaña (Navidad, escolar…) va con lo que el sistema descubrió
        $campana = $user->esAdmin() || $user->tieneModulo('/compras') ? $this->campana($suc) : null;
        $descubrimientos = $user->esAdmin() ? TableroInicio::descubrimientos($suc) : [];
        if ($campana) {
            array_unshift($descubrimientos, ['icono' => $campana['icono'], 'url' => route('campanas.index', ['campana' => $campana['clave']]),
                'texto' => $campana['nombre'].($campana['dias'] > 0 ? ' empieza en '.$campana['dias'].' día(s). ' : ' ya empezó. ')
                    .($campana['vendido_pasado'] > 0 ? 'El año pasado vendiste S/ '.number_format($campana['vendido_pasado'], 2).' en esas fechas. ' : '').'Mira qué conviene comprar.']);
        }

        return view('empresas.inicio', [
            'grupos' => $grupos,
            'reportes' => $reportes,
            // Cómo va el día (administrador y caja), lo que hay que atender y los accesos que más usa
            'dia' => $user->esAdminOCaja() ? TableroInicio::dia($suc) : null,
            'pendientesSunat' => $user->esAdminOCaja() ? (int) MenuComposer::pendientesSunat($user)['total'] : 0,
            'pendientes' => $user->esAdminOCaja() ? TableroInicio::pendientes($user, $porAcabarse, $preciosCosto, $separados) : [],
            'descubrimientos' => array_slice($descubrimientos, 0, 3),
            'rapidos' => TableroInicio::rapidos($user, $grupos->flatten(1)->values()),
            'caja' => $user->esAdminOCaja() && ! $user->esAdmin() ? TableroInicio::caja($user) : null,
            'vendedor' => $user->esVendedor() ? TableroInicio::vendedor($user) : null,
            'contador' => $user->esContador(),
            // Panadería: cuánto hornear hoy y qué encargos se entregan
            'panaderia' => $user->esAdminOCaja() && Rubros::permite('panaderia') && $user->tieneModulo('/panaderia/produccion') && Schema::hasTable('pan_encargos') ? [
                'sugerencia' => Panaderia::sugerencia($suc, now()->toDateString())->take(6),
                'encargos' => PanaderiaEncargos::lista($suc, 'pendientes', null, now()->toDateString()),
            ] : null,
            // Lo que pidió cocina o almacén, para salir a comprarlo
            'requerimientos' => Requerimientos::atiende($user) ? DB::table('requerimientos as r')->leftJoin('users as u', 'u.IdUsuario', '=', 'r.IdUsuario')
                // Por atender (lo de mi sede que se compra, o lo que otra sede me pide) y lo que viene en camino a mi sede
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('r.estado', 'PENDIENTE')
                    ->where(fn ($x) => $x->where(fn ($y) => $y->where('r.id_empresa_negocio', $user->id_empresa_negocio)->whereNull('r.sucursal_origen'))
                        ->orWhere('r.sucursal_origen', $user->id_empresa_negocio)))
                    ->orWhere(fn ($w) => $w->where('r.estado', 'EN CAMINO')->where('r.id_empresa_negocio', $user->id_empresa_negocio)))
                ->orderByDesc('r.urgente')->orderBy('r.fecha_para')->orderBy('r.id')
                ->leftJoin('empresa_negocios as sp', 'sp.id_empresa_negocio', '=', 'r.id_empresa_negocio')
                ->limit(6)->get(['r.id', 'r.numero', 'r.fecha_para', 'r.created_at', 'r.urgente', 'r.estado', 'r.sucursal_origen', 'sp.nombre_comercial as sede', 'u.apeusu as pidio',
                    DB::raw('(SELECT COUNT(*) FROM requerimientos_detalle d WHERE d.requerimiento_id = r.id) as lineas')]) : collect(),
        ]);
    }

    /**
     * @return array{nombre: string, url: string, icono: string, color: string, grupo: string}
     */
    private function acceso(object $modulo, int $posicion): array
    {
        $ruta = '/'.trim(parse_url($modulo->mod_url, PHP_URL_PATH) ?? '', '/');
        $propio = self::ACCESOS[$ruta] ?? collect(self::ACCESOS)->first(fn ($v, $url) => str_starts_with($ruta, $url.'/'));

        return [
            'nombre' => $modulo->mod_nom,
            'url' => url($modulo->mod_url),
            'icono' => $propio[0] ?? self::POR_GRUPO[$modulo->mod_gen] ?? 'fa-circle-right',
            'color' => $propio[1] ?? self::COLORES[($modulo->mod_id + $posicion) % count(self::COLORES)],
            'grupo' => (string) $modulo->mod_gen,
        ];
    }

    /**
     * Qué comprar: los productos que se acabaron, llegaron a su stock mínimo o no alcanzan para los próximos días según lo
     * que se vende por día (aunque no tengan stock mínimo), con cuánto conviene comprar; y los insumos de recetas sin stock.
     *
     * @return array{total: int, items: Collection<int, object>}
     */
    private function porAcabarse(int $sucursal): array
    {
        $almacen = Kardex::almacenPredeterminado($sucursal);
        if (! $almacen) {
            return ['total' => 0, 'items' => collect()];
        }
        $enRecetas = DB::table('producto_receta')->distinct()->pluck('IdInsumo')->flip();
        $lista = Requerimientos::sugerencias($sucursal, (int) $almacen->id_almacen)
            ->filter(fn ($p) => $p->estado !== 'ok' || ($p->tipo === 4 && $p->stock <= 0 && isset($enRecetas[$p->id])))
            ->values();

        return [
            'total' => $lista->count(),
            'items' => $lista->take(8)->map(fn ($p) => (object) ['nombre' => $p->nombre, 'stock' => $p->stock, 'minimo' => $p->minimo,
                'dias' => $p->estado === 'se_acaba' ? $p->dias : null, 'sugerido' => $p->sugerido, 'unidad' => Recetas::nombreUnidad($p->unidad)]),
        ];
    }

    /**
     * La campaña que viene (si el negocio revende productos): cuánto vendió en esas fechas el año pasado.
     *
     * @return array{clave: string, nombre: string, icono: string, dias: int, vendido_pasado: float}|null
     */
    private function campana(int $sucursal): ?array
    {
        $c = Campanas::proxima();
        if (! $c) {
            return null;
        }
        [$desde, $hasta] = Campanas::fechas($c['clave'], $c['inicio']->year - 1);
        $pasado = Campanas::totalVendido($sucursal, $desde, $hasta);
        if ($pasado <= 0 && Campanas::totalVendido($sucursal, now()->subDays(30), now()) <= 0) {
            return null;
        }

        return ['clave' => $c['clave'], 'nombre' => Campanas::LISTA[$c['clave']][0], 'icono' => Campanas::LISTA[$c['clave']][1],
            'dias' => max((int) now()->startOfDay()->diffInDays($c['inicio'], false), 0), 'vendido_pasado' => $pasado];
    }
}

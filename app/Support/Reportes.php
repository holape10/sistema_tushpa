<?php

namespace App\Support;

use App\Models\Producto;
use App\Support\Contabilidad\RegistrosSunat;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reportes de ventas y compras. Cada reporte devuelve columnas, filas y totales; la misma definición sirve
 * para la pantalla, el Excel y el PDF.
 *
 * Ventas: documentos vigentes (sin anular) de la sucursal y el rango; las notas de crédito RESTAN
 * (en cantidades solo cuando devuelven producto). Compras: registradas, convertidas a soles.
 */
class Reportes
{
    /** clave => [título, grupo, descripción, ícono] */
    public const CATALOGO = [
        'ventas' => ['Reporte de Ventas', 'Ventas', 'Todos los comprobantes del periodo con sus importes.', 'fa-receipt'],
        'ventas-vendedor' => ['Ventas por Vendedor', 'Ventas', 'Cuánto vendió cada cajero, mozo o promotor.', 'fa-user-tie'],
        'ventas-delivery' => ['Ventas Delivery', 'Ventas', 'Pedidos delivery con dirección, teléfono y motorizado.', 'fa-motorcycle'],
        'sunat' => ['Reporte SUNAT', 'Ventas', 'Solo comprobantes tributarios (facturas, boletas y notas), sin notas de venta, con su estado en SUNAT.', 'fa-landmark'],
        'ventas-cliente' => ['Ventas por Cliente', 'Ventas', 'Tus mejores clientes y su frecuencia.', 'fa-users'],
        'ventas-detallado' => ['Ventas Detallado', 'Ventas', 'Cada comprobante con los productos que llevó: código, unidad, cantidad, precio y total.', 'fa-list-ul'],
        'ventas-producto' => ['Ventas por Producto', 'Ventas', 'Cantidades e importes por producto.', 'fa-box'],
        'ventas-producto-detalle' => ['Ventas por Producto Detallado', 'Ventas', 'Cada venta de cada producto con su fecha, comprobante y cliente (busca un producto o una categoría).', 'fa-boxes-packing'],
        'ventas-ingreso' => ['Ventas por Ingreso de Mercadería', 'Ventas', 'De lo que te ingresó en esas fechas: cuánto se vendió desde que llegó y cuánto queda.', 'fa-truck-ramp-box'],
        'productos-ranking' => ['Productos (+/-) Vendidos', 'Ventas', 'Los más y los menos vendidos (incluye los que no se vendieron).', 'fa-ranking-star'],
        'rentabilidad' => ['Rentabilidad', 'Ventas', 'Ventas, costo, utilidad y margen.', 'fa-chart-line'],
        // Formatos oficiales: tienen su propia pantalla (ReporteController::registroSunat), no pasan por generar()
        'registro-ventas' => ['Registro de Ventas SUNAT (14.1)', 'Ventas', 'Formato 14.1 del mes, con las columnas oficiales. En PDF y Excel.', 'fa-book'],
        'compras' => ['Reporte de Compras', 'Compras', 'Todas las compras registradas.', 'fa-cart-shopping'],
        'compras-proveedor' => ['Compras por Proveedor', 'Compras', 'Cuánto le compraste a cada proveedor.', 'fa-truck'],
        'compras-producto' => ['Compras por Producto', 'Compras', 'Cantidades y costos por producto comprado.', 'fa-boxes-stacked'],
        'registro-compras' => ['Registro de Compras SUNAT (8.1)', 'Compras', 'Formato 8.1 del mes, con las columnas oficiales. En PDF y Excel.', 'fa-book-open'],
        'registro-no-domiciliados' => ['Compras No Domiciliados SUNAT (8.2)', 'Compras', 'Formato 8.2 del mes: compras a proveedores del extranjero. Sin compras sale "Sin operaciones".', 'fa-globe'],
        'consumo-insumos' => ['Consumo de Insumos', 'Restaurante', 'Cuánto se gastó de cada insumo según lo vendido (recetas) y las mermas, y para cuántos días te alcanza.', 'fa-bowl-food'],
    ];

    /** Los reportes que arma generar() (sin los formatos oficiales de SUNAT, que tienen su propia pantalla) */
    public static function generables(): array
    {
        return array_diff_key(self::CATALOGO, RegistrosSunat::CLAVES);
    }

    private const TIPOS = ['01' => 'FACTURA', '03' => 'BOLETA', '07' => 'N. CRÉDITO', '08' => 'N. DÉBITO', '13' => 'N. VENTA', '12' => 'TICKET', '00' => 'OTRO'];

    private const SIGNO = "CASE WHEN c.tdocod = '07' THEN -1 ELSE 1 END";

    private const SIGNO_CANT = "CASE WHEN c.tdocod = '07' AND c.tipnot IN ('01','02','06','07') THEN -1 WHEN c.tdocod IN ('07','08') THEN 0 ELSE 1 END";

    /** @param array $f desde, hasta, sucursal, y los filtros propios de cada reporte */
    public static function generar(string $clave, array $f): array
    {
        // Una sucursal o varias (el administrador puede ver todas juntas)
        $f['sucursales'] ??= [(int) $f['sucursal']];
        $r = match ($clave) {
            'ventas' => self::ventas($f),
            'ventas-vendedor' => self::porVendedor($f),
            'ventas-delivery' => self::delivery($f),
            'sunat' => self::sunat($f),
            'ventas-cliente' => self::porCliente($f),
            'ventas-detallado' => self::detallado($f),
            'ventas-producto' => self::porProducto($f),
            'ventas-producto-detalle' => self::productoDetallado($f),
            'ventas-ingreso' => self::porIngreso($f),
            'productos-ranking' => self::ranking($f),
            'rentabilidad' => self::rentabilidad($f),
            'compras' => self::compras($f),
            'compras-proveedor' => self::comprasProveedor($f),
            'compras-producto' => self::comprasProducto($f),
            'consumo-insumos' => self::consumoInsumos($f),
        };
        [$r['titulo'], $r['grupo'], $r['descripcion'], $r['icono']] = self::CATALOGO[$clave];
        $r['totales'] ??= self::sumar($r['columnas'], $r['filas']);
        // Filtros comunes de todos los reportes de ventas
        if ($r['grupo'] === 'Ventas' && $clave !== 'ventas-ingreso') {
            $r['usa'] = array_values(array_unique(array_merge(['vendedor', 'tipo', 'medio', 'cliente', 'jornada'], $r['usa'] ?? [])));
        }

        return $r;
    }

    /** Columnas que son promedios o posiciones: no tiene sentido sumarlas */
    private const SIN_TOTAL = ['ticket', 'precio', 'promedio', 'minimo', 'maximo', 'puesto'];

    /** Suma las columnas de dinero y cantidades */
    private static function sumar(array $columnas, array $filas): array
    {
        $t = [];
        foreach ($columnas as $k => [$titulo, $tipo]) {
            if (in_array($tipo, ['money', 'num'], true) && ! in_array($k, self::SIN_TOTAL, true)) {
                $t[$k] = round(array_sum(array_column($filas, $k)), 2);
            }
        }

        return $t;
    }

    /**
     * Filtros que tienen todos los reportes de ventas: vendedor, tipo de comprobante ("sunat" = solo tributarios),
     * medio de pago y cliente (DNI/RUC o nombre).
     */
    private static function filtrosComunes($q, array $f)
    {
        $tipo = $f['tipo'] ?? '';

        return $q
            ->when(! empty($f['vendedor']), fn ($w) => $w->whereRaw('COALESCE(c.IdUsuario_ven, c.IdUsuario) = ?', [(int) $f['vendedor']]))
            ->when($tipo === 'sunat', fn ($w) => $w->whereIn('c.tdocod', ['01', '03', '07', '08']))
            ->when($tipo !== '' && $tipo !== 'sunat', fn ($w) => $w->where('c.tdocod', $tipo))
            ->when(! empty($f['medio']), fn ($w) => $w->whereExists(fn ($e) => $e->from('venta_medio_pago as vm')
                ->whereColumn('vm.IdCpe_cabecera', 'c.IdCpe_cabecera')->where('vm.id_med_pag', (int) $f['medio'])))
            ->when(trim((string) ($f['cliente'] ?? '')) !== '', function ($w) use ($f) {
                $c = trim($f['cliente']);
                $w->where(fn ($x) => $x->where('c.ccandi', 'like', $c.'%')->orWhere('c.ccanom', 'like', '%'.$c.'%'));
            });
    }

    /**
     * La jornada de noche (discotecas, bares) va de esta hora a la misma hora del día siguiente. Al mediodía y no a las 6:
     * hay noches que siguen vendiendo pasadas las 6 de la mañana y esas ventas son de la noche anterior.
     */
    public const CORTE_JORNADA = 12;

    /**
     * Fechas del reporte. Por día calendario (la fecha del comprobante) o por jornada: la noche del 23 son las ventas del
     * 23 a las 12:00 hasta el 24 a las 11:59 (así lo vendido de madrugada cuenta en la noche en que se atendió).
     */
    private static function enFechas($q, array $f)
    {
        if (! empty($f['jornada'])) {
            return $q->whereBetween('c.fecha_hora', [
                Carbon::parse($f['desde'])->setTime(self::CORTE_JORNADA, 0),
                Carbon::parse($f['hasta'])->addDay()->setTime(self::CORTE_JORNADA, 0)->subSecond(),
            ]);
        }

        return $q->whereBetween('c.ccafem', [$f['desde'], $f['hasta']]);
    }

    /** El día al que pertenece cada venta: su fecha, o su jornada (lo de la madrugada cuenta en la noche anterior) */
    private static function diaSql(array $f): string
    {
        return ! empty($f['jornada']) ? 'DATE(DATE_SUB(c.fecha_hora, INTERVAL '.self::CORTE_JORNADA.' HOUR))' : 'c.ccafem';
    }

    private static function cpe(array $f)
    {
        return self::filtrosComunes(self::enFechas(DB::table('cpe_cabecera as c')->whereIn('c.id_empresa_negocio', $f['sucursales'])
            ->whereNull('c.ccabaj'), $f), $f);
    }

    private static function detalle(array $f)
    {
        return self::filtrosComunes(self::enFechas(DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereNull('c.ccabaj'), $f), $f);
    }

    // ================================================================== VENTAS

    private static function ventas(array $f): array
    {
        $estado = $f['estado'] ?? 'vigentes';
        $q = DB::table('cpe_cabecera as c')->leftJoin('users as u', 'u.IdUsuario', '=', DB::raw('COALESCE(c.IdUsuario_ven, c.IdUsuario)'))
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereBetween('c.ccafem', [$f['desde'], $f['hasta']])
            ->when($estado === 'vigentes', fn ($w) => $w->whereNull('c.ccabaj'))->when($estado === 'anuladas', fn ($w) => $w->whereNotNull('c.ccabaj'))
            ->tap(fn ($w) => self::filtrosComunes($w, $f))
            ->orderBy('c.fecha_hora')->select('c.*', DB::raw("COALESCE(NULLIF(u.apeusu, ''), u.name) as vendedor"))->get();

        $filas = $q->map(function ($c) {
            $s = $c->tdocod === '07' ? -1 : 1;

            return [
                'fecha' => $c->fecha_hora, 'tipo' => self::TIPOS[$c->tdocod] ?? $c->tdocod, 'numero' => $c->serdoc.'-'.str_pad($c->numdoc, 8, '0', STR_PAD_LEFT),
                'doc' => $c->ccandi, 'cliente' => $c->ccanom, 'gravada' => $s * (float) $c->ccatvg, 'exonerada' => $s * round((float) $c->ccatexo + (float) $c->ccatinaf, 2),
                'igv' => $s * (float) $c->ccaigv, 'total' => $s * (float) $c->ccaitv, 'condicion' => $c->estadopago,
                'sunat' => $c->ccabaj ? 'ANULADO' : (in_array($c->tdocod, ['01', '03', '07', '08'], true) ? ($c->est_sunat ?? 'PENDIENTE') : 'INTERNO'),
                'vendedor' => $c->vendedor,
            ];
        })->all();

        return ['columnas' => [
            'fecha' => ['Fecha', 'datetime'], 'tipo' => ['Tipo', 'text'], 'numero' => ['Número', 'text'], 'doc' => ['DNI/RUC', 'text'],
            'cliente' => ['Cliente', 'text'], 'gravada' => ['Gravada', 'money'], 'exonerada' => ['Exon./Inaf.', 'money'], 'igv' => ['IGV', 'money'],
            'total' => ['Total', 'money'], 'condicion' => ['Condición', 'text'], 'sunat' => ['SUNAT', 'text'], 'vendedor' => ['Vendedor', 'text'],
        ], 'filas' => $filas, 'resumen' => [
            ['Comprobantes', count($filas)], ['Total vendido', array_sum(array_column($filas, 'total')), 'money'],
            ['Ticket promedio', count($filas) ? array_sum(array_column($filas, 'total')) / max(1, collect($filas)->where('tipo', '!=', 'N. CRÉDITO')->count()) : 0, 'money'],
        ], 'usa' => ['tipo', 'estado']];
    }

    private static function porVendedor(array $f): array
    {
        $agrupar = $f['agrupar'] ?? 'vendedor';
        $porMozo = $agrupar === 'mozo';
        $porPromotor = $agrupar === 'promotor';
        $campo = $porMozo ? 'c.mozo' : ($porPromotor ? 'c.promotor_id' : 'COALESCE(c.IdUsuario_ven, c.IdUsuario)');
        // Separar por día (o por jornada): cuánto vendió cada uno cada noche, para su pago o su comisión
        $porDia = ! empty($f['por_dia']);
        $dia = self::diaSql($f);
        $rows = self::cpe($f)->leftJoin('users as u', 'u.IdUsuario', '=', DB::raw($campo))
            ->when($porMozo, fn ($w) => $w->whereNotNull('c.mozo'))
            ->when($porPromotor, fn ($w) => $w->whereNotNull('c.promotor_id'))
            ->groupBy(array_merge($porDia ? [DB::raw($dia)] : [], [DB::raw($campo), 'u.name', 'u.apeusu']))
            ->select(array_merge($porDia ? [DB::raw($dia.' as dia')] : [], ['u.name', 'u.apeusu', DB::raw("SUM(c.tdocod NOT IN ('07','08')) as docs"),
                DB::raw('SUM('.self::SIGNO.' * c.ccaitv) as total'), DB::raw('MIN(c.ccafem) as primera'), DB::raw('MAX(c.ccafem) as ultima')]))
            ->when($porDia, fn ($w) => $w->orderBy('dia'))->orderByDesc('total')->get();
        $total = max(0.01, (float) $rows->sum('total'));
        $filas = $rows->map(fn ($r) => ($porDia ? ['dia' => $r->dia] : []) + ['vendedor' => ($r->apeusu ?: $r->name) ?: 'SIN ASIGNAR', 'docs' => (int) $r->docs,
            'total' => (float) $r->total, 'ticket' => $r->docs ? (float) $r->total / $r->docs : 0, 'participacion' => (float) $r->total / $total * 100])->all();

        return ['columnas' => ($porDia ? ['dia' => [! empty($f['jornada']) ? 'Jornada (noche del)' : 'Día', 'date']] : [])
            + ['vendedor' => [$porMozo ? 'Mozo' : ($porPromotor ? 'Promotor' : 'Vendedor / cajero'), 'text'], 'docs' => ['Ventas', 'num'], 'total' => ['Total vendido', 'money'],
                'ticket' => ['Ticket promedio', 'money'], 'participacion' => ['% del total', 'pct']], 'filas' => $filas, 'usa' => ['agrupar', 'por_dia'],
            'grafico' => $porDia ? null : ['etiqueta' => 'vendedor', 'valor' => 'total']];
    }

    private static function delivery(array $f): array
    {
        $rows = self::cpe($f)->where('c.ped_tip', 'Delivery')->leftJoin('pedidos as p', 'p.ped_id', '=', 'c.ped_id')
            ->leftJoin('users as u', 'u.IdUsuario', '=', 'c.IdUsuario')->leftJoin('motorizados as mo', 'mo.mot_id', '=', 'p.mot_id')
            ->when(! empty($f['motorizado']), fn ($w) => $f['motorizado'] === 'sin' ? $w->whereNull('p.mot_id') : $w->where('p.mot_id', (int) $f['motorizado']))
            ->orderBy('c.fecha_hora')->select('c.*', 'p.ped_dir', 'p.ped_tel', 'p.ped_cli_nom', 'mo.nombre as motorizado', DB::raw("COALESCE(NULLIF(u.apeusu, ''), u.name) as usuario"))->get();
        $medios = DB::table('venta_medio_pago as v')->join('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
            ->whereIn('v.IdCpe_cabecera', $rows->pluck('IdCpe_cabecera'))->get()->groupBy('IdCpe_cabecera');
        $filas = $rows->map(fn ($c) => [
            'fecha' => $c->fecha_hora, 'numero' => $c->serdoc.'-'.$c->numdoc, 'cliente' => $c->ped_cli_nom ?: $c->ccanom,
            'direccion' => $c->ped_dir ?: $c->direccion, 'telefono' => $c->ped_tel ?: $c->telefono_cliente,
            'pago' => ($medios[$c->IdCpe_cabecera] ?? collect())->pluck('nom_med_pag')->unique()->implode(', ') ?: $c->estadopago,
            'total' => (float) $c->ccaitv, 'motorizado' => $c->motorizado ?: '—', 'usuario' => $c->usuario,
        ])->all();

        return ['columnas' => ['fecha' => ['Fecha', 'datetime'], 'numero' => ['Comprobante', 'text'], 'cliente' => ['Cliente', 'text'],
            'direccion' => ['Dirección', 'text'], 'telefono' => ['Teléfono', 'text'], 'pago' => ['Pago', 'text'], 'total' => ['Total', 'money'],
            'motorizado' => ['Motorizado', 'text'], 'usuario' => ['Registró', 'text']],
            'filas' => $filas, 'usa' => ['motorizado'], 'resumen' => [['Pedidos delivery', count($filas)], ['Total', array_sum(array_column($filas, 'total')), 'money'],
                ['Promedio por pedido', count($filas) ? array_sum(array_column($filas, 'total')) / count($filas) : 0, 'money']]];
    }

    /**
     * Solo comprobantes tributarios (sin notas de venta), con su estado en SUNAT; las notas de crédito restan. Van TODOS,
     * también los anulados (con montos en 0, para que no falte ningún correlativo), ordenados por código, serie y número.
     */
    private static function sunat(array $f): array
    {
        $estado = $f['estado_sunat'] ?? '';
        $rows = self::filtrosComunes(self::enFechas(DB::table('cpe_cabecera as c')->whereIn('c.id_empresa_negocio', $f['sucursales']), $f), $f)
            ->whereIn('c.tdocod', ['01', '03', '07', '08'])
            ->when($estado === 'ANULADO', fn ($w) => $w->whereNotNull('c.ccabaj'))
            ->when($estado !== '' && $estado !== 'ANULADO', fn ($w) => $w->whereNull('c.ccabaj'))
            ->when($estado === 'pendientes', fn ($w) => $w->whereIn('c.est_sunat', ['PENDIENTE', 'ERROR', 'RECHAZADO', 'EN RESUMEN']))
            ->when($estado !== '' && ! in_array($estado, ['pendientes', 'ANULADO'], true), fn ($w) => $w->where('c.est_sunat', $estado))
            ->orderBy('c.tdocod')->orderBy('c.serdoc')->orderByRaw('CAST(c.numdoc AS UNSIGNED)')->get();
        $filas = $rows->map(function ($c) {
            // Anulado: sale con montos en 0 (no suma), pero sale
            $s = $c->ccabaj ? 0 : ($c->tdocod === '07' ? -1 : 1);

            return ['fecha' => $c->ccafem, 'tipo' => self::TIPOS[$c->tdocod] ?? $c->tdocod, 'codigo' => $c->tdocod, 'serie' => $c->serdoc,
                'numero' => str_pad($c->numdoc, 8, '0', STR_PAD_LEFT),
                'doc' => $c->ccandi, 'cliente' => $c->ccanom, 'gravada' => $s * (float) $c->ccatvg, 'exonerada' => $s * round((float) $c->ccatexo + (float) $c->ccatinaf, 2),
                'igv' => $s * (float) $c->ccaigv, 'total' => $s * (float) $c->ccaitv,
                'referencia' => $c->serie_ref ? $c->serie_ref.'-'.$c->num_ref : '', 'sunat' => $c->ccabaj ? 'ANULADO' : ($c->est_sunat ?? 'PENDIENTE')];
        })->all();
        $porEstado = collect($filas)->countBy('sunat');

        return ['columnas' => ['fecha' => ['Fecha', 'date'], 'tipo' => ['Tipo', 'text'], 'codigo' => ['Código', 'text'], 'serie' => ['Serie', 'text'],
            'numero' => ['Número', 'text'], 'doc' => ['DNI/RUC', 'text'],
            'cliente' => ['Cliente', 'text'], 'gravada' => ['Gravada', 'money'], 'exonerada' => ['Exon./Inaf.', 'money'], 'igv' => ['IGV', 'money'],
            'total' => ['Total', 'money'], 'referencia' => ['Doc. ref.', 'text'], 'sunat' => ['SUNAT', 'text']],
            'filas' => $filas, 'usa' => ['estado_sunat'], 'resumen' => [
                ['Comprobantes', count($filas)], ['Total tributario', array_sum(array_column($filas, 'total')), 'money'],
                ['IGV', array_sum(array_column($filas, 'igv')), 'money'],
                ['Aceptados', (int) ($porEstado['ACEPTADO'] ?? 0) + (int) ($porEstado['OBSERVADO'] ?? 0)],
                ['Pendientes / con error', (int) ($porEstado['PENDIENTE'] ?? 0) + (int) ($porEstado['ERROR'] ?? 0) + (int) ($porEstado['RECHAZADO'] ?? 0) + (int) ($porEstado['EN RESUMEN'] ?? 0)],
                ['Anulados', (int) ($porEstado['ANULADO'] ?? 0)],
            ]];
    }

    /** Nombre completo del comprobante (reporte por cliente) */
    private const TIPOS_LARGOS = ['01' => 'FACTURA ELECTRONICA', '03' => 'BOLETA ELECTRONICA', '07' => 'NOTA DE CREDITO ELECTRONICA',
        '08' => 'NOTA DE DEBITO ELECTRONICA', '13' => 'NOTA DE VENTA', '12' => 'TICKET'];

    /**
     * Ventas por cliente. Por comprobante (lo predeterminado): cada comprobante con su cliente y cuánto fue al contado y al
     * crédito, del último al primero; para ver un cliente se filtra por su RUC/DNI o nombre. "resumen": un total por cliente.
     */
    private static function porCliente(array $f): array
    {
        if (($f['vista'] ?? 'comprobantes') !== 'resumen') {
            $rows = self::cpe($f)->orderByDesc('c.ccafem')->orderBy('c.tdocod')->orderBy('c.serdoc')->orderByRaw('CAST(c.numdoc AS UNSIGNED) DESC')
                ->get(['c.ccafem', 'c.tdocod', 'c.serdoc', 'c.numdoc', 'c.ccandi', 'c.ccanom', 'c.totalcontado', 'c.totalcredito', 'c.ccaitv']);
            $filas = $rows->map(function ($c) {
                $s = $c->tdocod === '07' ? -1 : 1;

                return ['fecha' => $c->ccafem, 'comprobante' => self::TIPOS_LARGOS[$c->tdocod] ?? (self::TIPOS[$c->tdocod] ?? $c->tdocod),
                    'serie' => $c->serdoc, 'numero' => (string) (int) $c->numdoc, 'doc' => $c->ccandi,
                    'cliente' => $c->ccandi === '00000000' ? 'CLIENTES VARIOS' : $c->ccanom,
                    'contado' => $s * (float) $c->totalcontado, 'credito' => $s * (float) $c->totalcredito, 'total' => $s * (float) $c->ccaitv];
            })->all();

            return ['columnas' => ['fecha' => ['Fecha', 'date'], 'comprobante' => ['Comprobante', 'text'], 'serie' => ['Serie', 'text'],
                'numero' => ['Número', 'text'], 'doc' => ['RUC/DNI', 'text'], 'cliente' => ['Cliente', 'text'],
                'contado' => ['Contado', 'money'], 'credito' => ['Crédito', 'money'], 'total' => ['Total', 'money']],
                'filas' => $filas, 'usa' => ['vista', 'tipo'], 'resumen' => [
                    ['Comprobantes', count($filas)], ['Contado', array_sum(array_column($filas, 'contado')), 'money'],
                    ['Crédito', array_sum(array_column($filas, 'credito')), 'money'], ['Total', array_sum(array_column($filas, 'total')), 'money'],
                ]];
        }

        $rows = self::cpe($f)->groupBy('c.ccandi', 'c.ccanom')
            ->select('c.ccandi', 'c.ccanom', DB::raw("SUM(c.tdocod NOT IN ('07','08')) as compras"), DB::raw('SUM('.self::SIGNO.' * c.ccaitv) as total'),
                DB::raw('MAX(c.ccafem) as ultima'), DB::raw("SUM(c.estadopago = 'CREDITO') as credito"))
            ->orderByDesc('total')->get();
        $filas = $rows->map(fn ($r) => ['doc' => $r->ccandi, 'cliente' => $r->ccandi === '00000000' ? 'CLIENTES VARIOS (SIN DOCUMENTO)' : $r->ccanom,
            'compras' => (int) $r->compras, 'total' => (float) $r->total, 'ticket' => $r->compras ? (float) $r->total / $r->compras : 0,
            'credito' => (int) $r->credito, 'ultima' => $r->ultima])->all();

        return ['columnas' => ['doc' => ['DNI/RUC', 'text'], 'cliente' => ['Cliente', 'text'], 'compras' => ['Compras', 'num'], 'total' => ['Total', 'money'],
            'ticket' => ['Ticket promedio', 'money'], 'credito' => ['Al crédito', 'num'], 'ultima' => ['Última compra', 'date']], 'filas' => $filas,
            'usa' => ['vista'], 'grafico' => ['etiqueta' => 'cliente', 'valor' => 'total']];
    }

    /** Líneas vendidas con su comprobante (las notas de crédito restan), para los reportes detallados */
    private static function lineas(array $f)
    {
        $producto = trim((string) ($f['producto'] ?? ''));

        return self::detalle($f)->leftJoin('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->when(! empty($f['categoria']), fn ($w) => $w->where('p.cat_id', $f['categoria']))
            ->when($producto !== '', fn ($w) => $w->where(fn ($x) => $x->where('d.procod', $producto)->orWhere('d.cdedes', 'like', '%'.$producto.'%')))
            ->select('c.IdCpe_cabecera', 'c.ccafem', 'c.tdocod', 'c.serdoc', 'c.numdoc', 'c.ccandi', 'c.ccanom', 'c.ccaitv', 'c.moncod',
                'd.procod', 'd.cdedes', 'd.umecod', 'd.cdepuni', 'd.cdevve', 'cat.cat_nom',
                DB::raw('d.cdecan * '.self::SIGNO_CANT.' as cantidad'), DB::raw(self::SIGNO.' as signo'));
    }

    /**
     * Cada comprobante (una fila de cabecera: fecha, comprobante, cliente y total) y debajo los productos que llevó.
     * Las filas de cabecera llevan «_grupo»: no suman en los totales.
     */
    private static function detallado(array $f): array
    {
        $rows = self::lineas($f)->orderBy('c.ccafem')->orderBy('c.tdocod')->orderBy('c.serdoc')->orderByRaw('CAST(c.numdoc AS UNSIGNED)')
            ->orderBy('d.IdCpe_detalle')->get();
        $filas = [];
        $comprobantes = 0;
        foreach ($rows->groupBy('IdCpe_cabecera') as $lineas) {
            $c = $lineas->first();
            $comprobantes++;
            $filas[] = ['_grupo' => Carbon::parse($c->ccafem)->format('d/m/Y').' · '.(self::TIPOS[$c->tdocod] ?? $c->tdocod).' '.$c->serdoc.'-'.$c->numdoc
                .' · '.trim(($c->ccandi && $c->ccandi !== '00000000' ? $c->ccandi.' ' : '').$c->ccanom), '_grupo_total' => $c->signo * (float) $c->ccaitv];
            foreach ($lineas as $l) {
                $filas[] = ['codigo' => $l->procod, 'producto' => $l->cdedes, 'unidad' => $l->umecod, 'cantidad' => (float) $l->cantidad,
                    'precio' => (float) $l->cdepuni, 'total' => $l->signo * (float) $l->cdevve];
            }
        }
        $total = array_sum(array_column($filas, 'total'));

        return ['columnas' => ['codigo' => ['Código', 'text'], 'producto' => ['Producto', 'text'], 'unidad' => ['Unidad', 'text'],
            'cantidad' => ['Cantidad', 'num'], 'precio' => ['Precio', 'money'], 'total' => ['Total', 'money']],
            'filas' => $filas, 'usa' => ['categoria', 'producto'], 'resumen' => [['Comprobantes', $comprobantes], ['Total vendido', $total, 'money'],
                ['Ticket promedio', $comprobantes ? $total / $comprobantes : 0, 'money']]];
    }

    /** Cada línea vendida de cada producto, con su fecha, comprobante y cliente; ordenado por producto y fecha */
    private static function productoDetallado(array $f): array
    {
        $rows = self::lineas($f)->orderBy('d.cdedes')->orderBy('c.ccafem')->orderBy('c.serdoc')->orderByRaw('CAST(c.numdoc AS UNSIGNED)')->get();
        $filas = $rows->map(fn ($l) => ['fecha' => $l->ccafem, 'tipo' => self::TIPOS[$l->tdocod] ?? $l->tdocod, 'serie' => $l->serdoc, 'numero' => $l->numdoc,
            'doc' => $l->ccandi, 'cliente' => $l->ccanom, 'moneda' => $l->moncod ?: 'PEN', 'codigo' => $l->procod, 'producto' => $l->cdedes,
            'categoria' => $l->cat_nom ?? '—', 'cantidad' => (float) $l->cantidad, 'precio' => (float) $l->cdepuni, 'total' => $l->signo * (float) $l->cdevve])->all();

        return ['columnas' => ['fecha' => ['Fecha', 'date'], 'tipo' => ['Tipo', 'text'], 'serie' => ['Serie', 'text'], 'numero' => ['Número', 'text'],
            'doc' => ['RUC/DNI', 'text'], 'cliente' => ['Razón social', 'text'], 'moneda' => ['Moneda', 'text'], 'codigo' => ['Código', 'text'],
            'producto' => ['Producto', 'text'], 'categoria' => ['Categoría', 'text'], 'cantidad' => ['Cantidad', 'num'], 'precio' => ['P. unitario', 'money'],
            'total' => ['Total', 'money']],
            'filas' => $filas, 'usa' => ['categoria', 'producto']];
    }

    private static function porProducto(array $f): array
    {
        $rows = self::detalle($f)->leftJoin('productos as p', 'p.IdProducto', '=', 'd.IdProducto')->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->when(! empty($f['categoria']), fn ($w) => $w->where('p.cat_id', $f['categoria']))
            ->groupBy('d.IdProducto', 'd.cdedes', 'd.procod', 'cat.cat_nom')
            ->select('d.procod', 'd.cdedes', 'cat.cat_nom', DB::raw('SUM('.self::SIGNO_CANT.' * d.cdecan) as cantidad'),
                DB::raw('SUM('.self::SIGNO.' * d.cdevve) as total'), DB::raw('COUNT(DISTINCT c.IdCpe_cabecera) as tickets'))
            ->orderByDesc('total')->get();
        $total = max(0.01, (float) $rows->sum('total'));
        $filas = $rows->map(fn ($r) => ['codigo' => $r->procod, 'producto' => $r->cdedes, 'categoria' => $r->cat_nom ?? '—', 'cantidad' => (float) $r->cantidad,
            'precio' => $r->cantidad != 0 ? (float) $r->total / (float) $r->cantidad : 0, 'total' => (float) $r->total, 'tickets' => (int) $r->tickets,
            'participacion' => (float) $r->total / $total * 100])->all();

        return ['columnas' => ['codigo' => ['Código', 'text'], 'producto' => ['Producto', 'text'], 'categoria' => ['Categoría', 'text'], 'cantidad' => ['Cantidad', 'num'],
            'precio' => ['Precio prom.', 'money'], 'total' => ['Total', 'money'], 'tickets' => ['En ventas', 'num'], 'participacion' => ['% del total', 'pct']],
            'filas' => $filas, 'usa' => ['categoria'], 'grafico' => ['etiqueta' => 'producto', 'valor' => 'total']];
    }

    /**
     * Las fechas son de INGRESO de la mercadería (la de la compra, no la de emisión de su factura): lo que llegó en esos
     * días y lo que se vendió de cada producto desde que llegó hasta hoy. Cantidades en la unidad del producto.
     */
    private static function porIngreso(array $f): array
    {
        $texto = trim((string) ($f['producto'] ?? ''));
        $compras = DB::table('compras_detalle as d')->join('compras_cabecera as c', 'c.com_cab_id', '=', 'd.com_cab_id')
            ->join('productos as p', 'p.IdProducto', '=', 'd.pro_id')->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->leftJoin('proveedor as pr', 'pr.prov_id', '=', 'c.prov_id')
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereBetween(DB::raw(self::INGRESO), [$f['desde'], $f['hasta']])
            ->where('c.est_compra', 'Registrado')->where(fn ($w) => $w->whereNull('c.en_transito')->orWhere('c.en_transito', 0))
            ->when(! empty($f['categoria']), fn ($w) => $w->where('p.cat_id', $f['categoria']))
            ->when($texto !== '', fn ($w) => $w->where(fn ($x) => $x->where('p.procod', $texto)->orWhere('p.pronom', 'like', '%'.$texto.'%')
                ->orWhere('pr.prov_raz', 'like', '%'.$texto.'%')))
            ->groupBy('p.IdProducto', 'p.procod', 'p.pronom', 'cat.cat_nom')
            ->select('p.IdProducto', 'p.procod', 'p.pronom', 'cat.cat_nom', DB::raw('MIN('.self::INGRESO.') as ingreso'),
                DB::raw('SUM(d.cantidad * COALESCE(NULLIF(d.factor, 0), 1)) as entro'), DB::raw("GROUP_CONCAT(DISTINCT pr.prov_raz SEPARATOR ', ') as proveedor"))
            ->orderBy('ingreso')->orderBy('p.pronom')->get();

        // Lo vendido de cada producto por día, para contar solo desde que llegó el suyo
        $ventas = collect();
        $stock = collect();
        foreach ($compras->pluck('IdProducto')->chunk(1000) as $ids) {
            $ventas = $ventas->concat(DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
                ->whereIn('d.IdProducto', $ids)->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereNull('c.ccabaj')->where('c.ccafem', '>=', $f['desde'])
                ->groupBy('d.IdProducto', 'c.ccafem')
                ->selectRaw('d.IdProducto, c.ccafem, SUM('.self::SIGNO_CANT.' * d.cdecan * COALESCE(NULLIF(d.cpe_det_factor, 0), 1)) as cantidad, SUM('.self::SIGNO.' * d.cdevve) as total')
                ->get());
            $stock = $stock->union(DB::table('producto_stock')->whereIn('IdProducto', $ids)->groupBy('IdProducto')->selectRaw('IdProducto, SUM(stock) as stock')->pluck('stock', 'IdProducto'));
        }
        $ventas = $ventas->groupBy('IdProducto');
        $filas = $compras->map(function ($p) use ($ventas, $stock) {
            $suyas = ($ventas[$p->IdProducto] ?? collect())->where('ccafem', '>=', $p->ingreso);
            $vendido = (float) $suyas->sum('cantidad');
            $queda = (float) ($stock[$p->IdProducto] ?? 0);
            $habia = $vendido + max(0, $queda);

            return ['ingreso' => $p->ingreso, 'codigo' => $p->procod, 'producto' => $p->pronom, 'categoria' => $p->cat_nom ?? '—', 'proveedor' => $p->proveedor ?? '—',
                'entro' => (float) $p->entro, 'vendido' => $vendido, 'total' => (float) $suyas->sum('total'), 'queda' => $queda,
                'avance' => $habia > 0 ? max(0, $vendido) / $habia * 100 : 0];
        })->all();

        return ['columnas' => ['ingreso' => ['Ingresó', 'date'], 'codigo' => ['Código', 'text'], 'producto' => ['Producto', 'text'], 'categoria' => ['Categoría', 'text'],
            'proveedor' => ['Proveedor', 'text'], 'entro' => ['Entró', 'num'], 'vendido' => ['Vendido desde que llegó', 'num'], 'total' => ['Vendido S/', 'money'],
            'queda' => ['Stock hoy', 'num'], 'avance' => ['% vendido', 'pct']],
            'filas' => $filas, 'usa' => ['categoria', 'producto'], 'grafico' => ['etiqueta' => 'producto', 'valor' => 'total'],
            'nota' => 'Las fechas son de ingreso de la mercadería (Compras), no de la venta ni de la emisión de la factura.'];
    }

    private static function ranking(array $f): array
    {
        $orden = ($f['orden'] ?? 'mas') === 'menos' ? 'asc' : 'desc';
        $limite = (int) ($f['limite'] ?? 20);
        $limite = in_array($limite, [10, 20, 50, 100], true) ? $limite : 20;
        $vendidos = self::detalle($f)->whereNotNull('d.IdProducto')->groupBy('d.IdProducto')
            ->select('d.IdProducto', DB::raw('SUM('.self::SIGNO_CANT.' * d.cdecan) as cantidad'), DB::raw('SUM('.self::SIGNO.' * d.cdevve) as total'));
        // Todos los productos que se venden (activos), con o sin ventas en el periodo
        $rows = DB::table('productos as p')->leftJoinSub($vendidos, 'v', 'v.IdProducto', '=', 'p.IdProducto')
            ->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->whereIn('p.id_empresa_negocio', $f['sucursales'])->where('p.proest', 'Activo')->whereNotIn('p.promocion', Producto::NO_VENDIBLES)
            ->when(! empty($f['categoria']), fn ($w) => $w->where('p.cat_id', $f['categoria']))
            ->orderBy(DB::raw('COALESCE(v.cantidad, 0)'), $orden)->orderBy('p.pronom')->limit($limite)
            ->get(['p.procod', 'p.pronom', 'cat.cat_nom', 'p.propun', DB::raw('COALESCE(v.cantidad, 0) as cantidad'), DB::raw('COALESCE(v.total, 0) as total')]);
        $filas = $rows->values()->map(fn ($r, $i) => ['puesto' => $i + 1, 'codigo' => $r->procod, 'producto' => $r->pronom, 'categoria' => $r->cat_nom ?? '—',
            'precio' => (float) $r->propun, 'cantidad' => (float) $r->cantidad, 'total' => (float) $r->total])->all();

        return ['columnas' => ['puesto' => ['#', 'text'], 'codigo' => ['Código', 'text'], 'producto' => ['Producto', 'text'], 'categoria' => ['Categoría', 'text'],
            'precio' => ['Precio', 'money'], 'cantidad' => ['Cantidad vendida', 'num'], 'total' => ['Total', 'money']], 'filas' => $filas,
            'usa' => ['orden', 'limite', 'categoria'], 'grafico' => ['etiqueta' => 'producto', 'valor' => 'cantidad']];
    }

    private static function rentabilidad(array $f): array
    {
        $agrupar = in_array($f['agrupar'] ?? '', ['producto', 'categoria', 'dia', 'mes'], true) ? $f['agrupar'] : 'producto';
        [$campo, $etiqueta, $titulo] = match ($agrupar) {
            'categoria' => ['cat.cat_nom', DB::raw("COALESCE(cat.cat_nom, 'SIN CATEGORÍA') as nombre"), 'Categoría'],
            'dia' => ['c.ccafem', DB::raw('c.ccafem as nombre'), 'Día'],
            'mes' => [DB::raw("DATE_FORMAT(c.ccafem, '%Y-%m')"), DB::raw("DATE_FORMAT(c.ccafem, '%Y-%m') as nombre"), 'Mes'],
            default => ['d.cdedes', DB::raw('d.cdedes as nombre'), 'Producto'],
        };
        $rows = self::detalle($f)->leftJoin('productos as p', 'p.IdProducto', '=', 'd.IdProducto')->leftJoin('categorias as cat', 'cat.cat_id', '=', 'p.cat_id')
            ->groupBy($campo)->select($etiqueta, DB::raw('SUM('.self::SIGNO_CANT.' * d.cdecan) as cantidad'), DB::raw('SUM('.self::SIGNO.' * d.cdevve) as ventas'),
                DB::raw('SUM('.self::SIGNO_CANT.' * d.costo * d.cdecan) as costo'))
            ->orderBy(in_array($agrupar, ['dia', 'mes'], true) ? 'nombre' : 'ventas', in_array($agrupar, ['dia', 'mes'], true) ? 'asc' : 'desc')->get();
        $filas = $rows->map(function ($r) {
            $ut = (float) $r->ventas - (float) $r->costo;

            return ['nombre' => $r->nombre, 'cantidad' => (float) $r->cantidad, 'ventas' => (float) $r->ventas, 'costo' => (float) $r->costo,
                'utilidad' => $ut, 'margen' => (float) $r->ventas != 0 ? $ut / (float) $r->ventas * 100 : 0];
        })->all();
        $t = self::sumar(['cantidad' => [0, 'num'], 'ventas' => [0, 'money'], 'costo' => [0, 'money'], 'utilidad' => [0, 'money']], $filas);
        $t['margen'] = $t['ventas'] ? round($t['utilidad'] / $t['ventas'] * 100, 2) : 0;
        $sinCosto = $rows->filter(fn ($r) => (float) $r->costo == 0 && (float) $r->ventas > 0)->count();

        return ['columnas' => ['nombre' => [$titulo, $agrupar === 'dia' ? 'date' : 'text'], 'cantidad' => ['Cantidad', 'num'], 'ventas' => ['Ventas', 'money'],
            'costo' => ['Costo', 'money'], 'utilidad' => ['Utilidad', 'money'], 'margen' => ['Margen', 'pct']], 'filas' => $filas, 'totales' => $t,
            'usa' => ['agrupar_rent'], 'grafico' => ['etiqueta' => 'nombre', 'valor' => 'utilidad'],
            'nota' => $sinCosto ? "{$sinCosto} fila(s) no tienen costo registrado: su utilidad sale igual a la venta. Registra el costo en Productos o en Compras." : null];
    }

    // ================================================================== COMPRAS

    /** Fecha en que entró la mercadería; las compras que no la tienen usan la de emisión */
    private const INGRESO = 'COALESCE(c.com_fec_ing, c.com_fec)';

    /** Las compras se buscan por la fecha de emisión del comprobante o por la de ingreso de la mercadería */
    private static function fechaCompra(array $f): string
    {
        return ($f['fecha_por'] ?? '') === 'ingreso' ? self::INGRESO : 'c.com_fec';
    }

    private static function compras(array $f): array
    {
        $rows = DB::table('compras_cabecera as c')->leftJoin('proveedor as p', 'p.prov_id', '=', 'c.prov_id')
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereBetween(DB::raw(self::fechaCompra($f)), [$f['desde'], $f['hasta']])
            ->when(($f['estado'] ?? 'vigentes') === 'vigentes', fn ($w) => $w->where('c.est_compra', 'Registrado'))
            ->when(($f['estado'] ?? '') === 'anuladas', fn ($w) => $w->where('c.est_compra', 'Anulado'))
            ->orderByRaw(self::fechaCompra($f))->select('c.*', 'p.prov_ruc', 'p.prov_raz')->get();
        $filas = $rows->map(function ($c) {
            $tc = $c->mon_id === 'USD' ? (float) $c->tip_cam : 1;

            return ['fecha' => $c->com_fec, 'ingreso' => $c->com_fec_ing, 'tipo' => self::TIPOS[$c->tdocod] ?? $c->tdocod, 'numero' => $c->com_doc_ser.'-'.$c->com_doc_num,
                'ruc' => $c->prov_ruc, 'proveedor' => $c->prov_raz, 'moneda' => $c->mon_id, 'subtotal' => round((float) $c->subtot_com * $tc, 2),
                'igv' => round((float) $c->igv_com * $tc, 2), 'total' => round((float) $c->total_com * $tc, 2), 'condicion' => (float) $c->tot_cre > 0 ? 'CRÉDITO' : 'CONTADO',
                'saldo' => round((float) $c->saldofactura * $tc, 2), 'estado' => $c->est_compra];
        })->all();

        return ['columnas' => ['fecha' => ['Emisión', 'date'], 'ingreso' => ['Ingreso', 'date'], 'tipo' => ['Tipo', 'text'], 'numero' => ['Número', 'text'], 'ruc' => ['RUC', 'text'],
            'proveedor' => ['Proveedor', 'text'], 'moneda' => ['Mon.', 'text'], 'subtotal' => ['Subtotal S/', 'money'], 'igv' => ['IGV S/', 'money'],
            'total' => ['Total S/', 'money'], 'condicion' => ['Condición', 'text'], 'saldo' => ['Por pagar S/', 'money'], 'estado' => ['Estado', 'text']],
            'filas' => $filas, 'usa' => ['fecha_por', 'estado'], 'resumen' => [['Compras', count($filas)], ['Total comprado', array_sum(array_column($filas, 'total')), 'money'],
                ['Por pagar', array_sum(array_column($filas, 'saldo')), 'money']]];
    }

    private static function comprasProveedor(array $f): array
    {
        $tc = "CASE WHEN c.mon_id = 'USD' THEN c.tip_cam ELSE 1 END";
        $rows = DB::table('compras_cabecera as c')->leftJoin('proveedor as p', 'p.prov_id', '=', 'c.prov_id')
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereBetween(DB::raw(self::fechaCompra($f)), [$f['desde'], $f['hasta']])->where('c.est_compra', 'Registrado')
            ->groupBy('c.prov_id', 'p.prov_ruc', 'p.prov_raz')
            ->select('p.prov_ruc', 'p.prov_raz', DB::raw('COUNT(*) as docs'), DB::raw("SUM(c.total_com * $tc) as total"), DB::raw("SUM(c.igv_com * $tc) as igv"),
                DB::raw("SUM(c.saldofactura * $tc) as saldo"), DB::raw('MAX(c.com_fec) as ultima'))
            ->orderByDesc('total')->get();
        $total = max(0.01, (float) $rows->sum('total'));
        $filas = $rows->map(fn ($r) => ['ruc' => $r->prov_ruc, 'proveedor' => $r->prov_raz, 'docs' => (int) $r->docs, 'igv' => (float) $r->igv, 'total' => (float) $r->total,
            'saldo' => (float) $r->saldo, 'participacion' => (float) $r->total / $total * 100, 'ultima' => $r->ultima])->all();

        return ['columnas' => ['ruc' => ['RUC', 'text'], 'proveedor' => ['Proveedor', 'text'], 'docs' => ['Compras', 'num'], 'igv' => ['IGV S/', 'money'],
            'total' => ['Total S/', 'money'], 'saldo' => ['Por pagar S/', 'money'], 'participacion' => ['% del total', 'pct'], 'ultima' => ['Última compra', 'date']],
            'filas' => $filas, 'usa' => ['fecha_por'], 'grafico' => ['etiqueta' => 'proveedor', 'valor' => 'total']];
    }

    private static function comprasProducto(array $f): array
    {
        $tc = "CASE WHEN c.mon_id = 'USD' THEN c.tip_cam ELSE 1 END";
        $rows = DB::table('compras_detalle as d')->join('compras_cabecera as c', 'c.com_cab_id', '=', 'd.com_cab_id')
            ->leftJoin('productos as p', 'p.IdProducto', '=', 'd.pro_id')
            ->whereIn('c.id_empresa_negocio', $f['sucursales'])->whereBetween(DB::raw(self::fechaCompra($f)), [$f['desde'], $f['hasta']])->where('c.est_compra', 'Registrado')
            ->groupBy('d.pro_id', 'p.procod', 'p.pronom', 'd.ume_cod')
            ->select('p.procod', 'p.pronom', 'd.ume_cod', DB::raw('SUM(d.cantidad) as cantidad'), DB::raw("SUM(d.total * $tc) as total"),
                DB::raw('COUNT(DISTINCT c.com_cab_id) as compras'), DB::raw('MIN(d.precio_costo) as minimo'), DB::raw('MAX(d.precio_costo) as maximo'),
                DB::raw('MAX(c.com_fec) as ultima'))
            ->orderByDesc('total')->get();
        $filas = $rows->map(fn ($r) => ['codigo' => $r->procod, 'producto' => $r->pronom ?? '—', 'unidad' => $r->ume_cod, 'cantidad' => (float) $r->cantidad,
            'promedio' => $r->cantidad > 0 ? (float) $r->total / (float) $r->cantidad : 0, 'minimo' => (float) $r->minimo, 'maximo' => (float) $r->maximo,
            'total' => (float) $r->total, 'compras' => (int) $r->compras, 'ultima' => $r->ultima])->all();

        return ['columnas' => ['codigo' => ['Código', 'text'], 'producto' => ['Producto', 'text'], 'unidad' => ['Und.', 'text'], 'cantidad' => ['Cantidad', 'num'],
            'promedio' => ['Costo prom.', 'money'], 'minimo' => ['Costo mín.', 'money'], 'maximo' => ['Costo máx.', 'money'], 'total' => ['Total S/', 'money'],
            'compras' => ['Compras', 'num'], 'ultima' => ['Última compra', 'date']], 'filas' => $filas, 'usa' => ['fecha_por'], 'grafico' => ['etiqueta' => 'producto', 'valor' => 'total']];
    }

    /**
     * Consumo de insumos: lo que salió del almacén por las recetas de lo vendido y por las mermas
     * (las anulaciones lo devuelven). Se compara con el stock de hoy para saber para cuántos días alcanza.
     */
    private static function consumoInsumos(array $f): array
    {
        $agrupar = in_array($f['agrupar'] ?? '', ['insumo', 'plato', 'dia'], true) ? $f['agrupar'] : 'insumo';
        $signo = "CASE WHEN m.mov_tip = 'E' THEN m.cantidad ELSE -m.cantidad END";
        $base = DB::table('movimientos_productos as m')->join('productos as i', 'i.IdProducto', '=', 'm.IdProducto')
            ->whereIn('m.id_empresa_negocio', $f['sucursales'])->whereBetween('m.fecha_mov', [$f['desde'], $f['hasta']])
            ->where(fn ($w) => $w->whereNotNull('m.merma_id')
                ->orWhere(fn ($v) => $v->whereNotNull('m.IdProducto_rel')->whereColumn('m.IdProducto_rel', '!=', 'm.IdProducto')
                    ->whereIn('m.cod_tip_ope', ['01', '05'])->whereNotNull('m.IdCpe_cabecera')));
        $unidad = fn ($u) => Recetas::nombreUnidad($u ?: 'NIU');

        if ($agrupar === 'plato') {
            $rows = (clone $base)->whereNull('m.merma_id')->join('productos as pl', 'pl.IdProducto', '=', 'm.IdProducto_rel')
                ->groupBy('pl.IdProducto', 'pl.pronom', 'i.IdProducto', 'i.pronom', 'i.umecod', 'i.costo')
                ->select('pl.pronom as plato', 'i.pronom as insumo', 'i.umecod', 'i.costo', DB::raw("SUM($signo) as cantidad"))
                ->orderBy('pl.pronom')->orderBy('i.pronom')->get();
            $filas = $rows->filter(fn ($r) => abs((float) $r->cantidad) > 0.00001)->map(fn ($r) => ['plato' => $r->plato, 'insumo' => $r->insumo,
                'unidad' => $unidad($r->umecod), 'cantidad' => round((float) $r->cantidad, 3), 'costo' => round((float) $r->cantidad * (float) $r->costo, 2)])->values()->all();

            return ['columnas' => ['plato' => ['Plato vendido', 'text'], 'insumo' => ['Insumo', 'text'], 'unidad' => ['Und.', 'text'],
                'cantidad' => ['Consumido', 'num'], 'costo' => ['Costo S/', 'money']], 'filas' => $filas, 'usa' => ['agrupar_consumo'],
                'grafico' => ['etiqueta' => 'insumo', 'valor' => 'costo'],
                'totales' => ['costo' => round(array_sum(array_column($filas, 'costo')), 2)]];
        }

        if ($agrupar === 'dia') {
            $rows = (clone $base)->groupBy('m.fecha_mov')
                ->select('m.fecha_mov', DB::raw("SUM(CASE WHEN m.merma_id IS NULL THEN ($signo) * i.costo ELSE 0 END) as ventas"),
                    DB::raw("SUM(CASE WHEN m.merma_id IS NOT NULL THEN ($signo) * i.costo ELSE 0 END) as mermas"))
                ->orderBy('m.fecha_mov')->get();
            $filas = $rows->map(fn ($r) => ['fecha' => $r->fecha_mov, 'ventas' => round((float) $r->ventas, 2), 'mermas' => round((float) $r->mermas, 2),
                'total' => round((float) $r->ventas + (float) $r->mermas, 2)])->all();

            return ['columnas' => ['fecha' => ['Día', 'date'], 'ventas' => ['Por ventas S/', 'money'], 'mermas' => ['Por mermas S/', 'money'], 'total' => ['Total S/', 'money']],
                'filas' => $filas, 'usa' => ['agrupar_consumo'], 'grafico' => ['etiqueta' => 'fecha', 'valor' => 'total']];
        }

        $almacen = Kardex::almacenPredeterminado((int) $f['sucursal']);
        $rows = (clone $base)->leftJoin('producto_stock as ps', fn ($j) => $j->on('ps.IdProducto', '=', 'i.IdProducto')->where('ps.id_almacen', $almacen?->id_almacen ?? 0))
            ->groupBy('i.IdProducto', 'i.pronom', 'i.umecod', 'i.costo', 'ps.stock')
            ->select('i.pronom', 'i.umecod', 'i.costo', 'ps.stock',
                DB::raw("SUM(CASE WHEN m.merma_id IS NULL THEN $signo ELSE 0 END) as ventas"),
                DB::raw("SUM(CASE WHEN m.merma_id IS NOT NULL THEN $signo ELSE 0 END) as mermas"))
            ->get();
        $dias = max(1, (int) Carbon::parse($f['desde'])->diffInDays(Carbon::parse($f['hasta'])) + 1);
        $filas = $rows->map(function ($r) use ($unidad, $dias) {
            $total = (float) $r->ventas + (float) $r->mermas;
            $porDia = $total / $dias;
            $stock = (float) ($r->stock ?? 0);

            return ['insumo' => $r->pronom, 'unidad' => $unidad($r->umecod), 'ventas' => round((float) $r->ventas, 3), 'mermas' => round((float) $r->mermas, 3),
                'total' => round($total, 3), 'costo' => round($total * (float) $r->costo, 2), 'stock' => round($stock, 3),
                'alcanza' => $porDia > 0 ? self::alcanza($stock, $porDia) : '—'];
        })->filter(fn ($r) => abs($r['total']) > 0.00001)->sortByDesc('costo')->values()->all();

        return ['columnas' => ['insumo' => ['Insumo', 'text'], 'unidad' => ['Und.', 'text'], 'ventas' => ['Por ventas', 'num'], 'mermas' => ['Por mermas', 'num'],
            'total' => ['Total consumido', 'num'], 'costo' => ['Costo S/', 'money'], 'stock' => ['Stock hoy', 'num'], 'alcanza' => ['Te alcanza para', 'text']],
            'filas' => $filas, 'usa' => ['agrupar_consumo'], 'grafico' => ['etiqueta' => 'insumo', 'valor' => 'costo'],
            // Las cantidades son de insumos distintos (kg, L, unid.): solo se suma el costo
            'totales' => ['costo' => round(array_sum(array_column($filas, 'costo')), 2)]];
    }

    /** Para cuántos días alcanza el stock al ritmo de consumo */
    private static function alcanza(float $stock, float $porDia): string
    {
        $dias = (int) floor($stock / $porDia);

        return match (true) {
            $stock <= 0 => 'Se acabó',
            $dias < 1 => 'Menos de 1 día',
            $dias === 1 => '1 día',
            default => $dias.' días',
        };
    }
}

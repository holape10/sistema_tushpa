<?php

namespace App\Support;

use App\Http\Controllers\TurnoController;
use App\Models\Turno;
use App\Models\User;
use App\Support\Sunat\BuzonSol;
use App\View\Composers\MenuComposer;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El Inicio como tablero: cómo va el día (contra el mismo día de la semana pasada), lo que hay que atender hoy, lo que
 * el sistema descubrió en las ventas y los accesos que cada usuario más usa.
 */
class TableroInicio
{
    /** Pantallas que no cuentan como acceso rápido */
    private const SIN_CONTAR = ['', 'inicio', 'login', 'logout', 'dashboard'];

    /** Anota que el usuario abrió una pantalla (sin los números de la dirección: /ventas/123 cuenta como /ventas) */
    public static function anotarUso(int $usuario, string $ruta): void
    {
        $partes = [];
        foreach (explode('/', trim($ruta, '/')) as $parte) {
            if ($parte === '' || ctype_digit($parte)) {
                break;
            }
            $partes[] = $parte;
        }
        $ruta = implode('/', array_slice($partes, 0, 3));
        if (in_array($ruta, self::SIN_CONTAR, true)) {
            return;
        }
        try {
            DB::statement('INSERT INTO menu_uso (IdUsuario, ruta, veces, ultimo) VALUES (?, ?, 1, ?) ON DUPLICATE KEY UPDATE veces = veces + 1, ultimo = VALUES(ultimo)',
                [$usuario, mb_substr('/'.$ruta, 0, 120), now()]);
        } catch (\Throwable) {
            // Sin la tabla (aún sin migrar) o sin conexión: no se anota
        }
    }

    /**
     * Los accesos que el usuario más usa (lo de las últimas semanas pesa más); si todavía no hay uso, los principales.
     *
     * @param  Collection<int, array{nombre: string, url: string, icono: string, color: string, grupo: string}>  $accesos
     * @return Collection<int, array{nombre: string, url: string, icono: string, color: string, grupo: string, veces: int}>
     */
    public static function rapidos(User $user, Collection $accesos, int $cuantos = 6): Collection
    {
        $rutaDe = fn (array $a) => '/'.trim((string) parse_url($a['url'], PHP_URL_PATH), '/');
        $usos = Schema::hasTable('menu_uso') ? DB::table('menu_uso')->where('IdUsuario', $user->IdUsuario)->get(['ruta', 'veces', 'ultimo']) : collect();
        $puntos = [];
        foreach ($usos as $u) {
            // Cada pantalla va al acceso del menú más parecido (/kardex/stock al de Stock, no al de Kardex)
            $mejor = $accesos->filter(fn ($a) => $u->ruta === $rutaDe($a) || str_starts_with($u->ruta, rtrim($rutaDe($a), '/').'/'))
                ->sortByDesc(fn ($a) => strlen($rutaDe($a)))->keys()->first();
            if ($mejor === null) {
                continue;
            }
            $reciente = $u->ultimo && Carbon::parse($u->ultimo)->gte(now()->subDays(21)) ? 1 : 0.3;
            $puntos[$mejor] = ($puntos[$mejor] ?? 0) + $u->veces * $reciente;
        }
        arsort($puntos);
        $lista = collect(array_keys($puntos))->take($cuantos)->map(fn ($k) => $accesos[$k] + ['veces' => (int) round($puntos[$k])]);
        // Completa con los principales del menú
        foreach ($accesos as $k => $a) {
            if ($lista->count() >= $cuantos) {
                break;
            }
            if (! isset($puntos[$k]) && $a['grupo'] === 'Principal') {
                $lista->push($a + ['veces' => 0]);
            }
        }
        foreach ($accesos as $k => $a) {
            if ($lista->count() >= $cuantos) {
                break;
            }
            if (! $lista->contains('url', $a['url'])) {
                $lista->push($a + ['veces' => 0]);
            }
        }

        return $lista->values();
    }

    /**
     * Cómo va el día: lo vendido hasta ahora contra el mismo día de la semana pasada a la misma hora, la meta y la curva
     * de hoy (acumulada por hora) sobre el promedio de los últimos 4 días iguales.
     *
     * @return array{total: float, tickets: int, promedio: float, antes: float, variacion: ?float, meta: ?float, avance: ?float, metaTexto: string, curva: array{horas: array<int, int>, hoy: array<int, float|null>, normal: array<int, float>}, dia: string}
     */
    public static function dia(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $corte = PanelDueno::corte($suc);
        $negocio = $ahora->copy()->subHours($corte);
        $inicio = $negocio->copy()->startOfDay()->addHours($corte);
        $hoy = PanelDueno::totales($suc, $inicio, $ahora);
        $antes = PanelDueno::totales($suc, $inicio->copy()->subWeek(), $ahora->copy()->subWeek());

        // Meta: la de este día de la semana (Panel del dueño); si no hay, lo que toca por día de la meta del mes
        $meta = PanelDueno::metaNoche($suc, $negocio);
        $metaTexto = $corte ? 'Meta de la noche' : 'Meta del día';
        if (! $meta) {
            $mensual = (float) DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->value('meta_mensual');
            $meta = $mensual > 0 ? round($mensual / $negocio->daysInMonth, 2) : null;
            $metaTexto = 'Meta del día (de la del mes)';
        }

        return ['total' => $hoy->total, 'tickets' => $hoy->tickets, 'promedio' => $hoy->promedio, 'antes' => $antes->total,
            'variacion' => PanelDueno::variacion($hoy->total, $antes->total), 'meta' => $meta,
            'avance' => $meta ? round($hoy->total / $meta * 100, 1) : null, 'metaTexto' => $metaTexto,
            'curva' => self::curva($suc, $inicio, $ahora, $corte), 'dia' => $negocio->locale('es')->isoFormat('dddd')];
    }

    /** Lo vendido acumulado hora por hora: hoy (hasta ahora) y un día normal igual (promedio de las 4 semanas anteriores) */
    private static function curva(int $suc, Carbon $inicio, Carbon $ahora, int $corte): array
    {
        $porHora = fn (Carbon $desde) => DB::table('cpe_cabecera as c')->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')
            ->whereBetween('c.fecha_hora', [$desde, $desde->copy()->addDay()->subSecond()])
            ->groupBy('hora')->selectRaw('HOUR(c.fecha_hora) as hora, SUM('.Notas::SIGNO_SQL.' * c.ccaitv) as total')
            ->pluck('total', 'hora')->map(fn ($v) => (float) $v);
        $horas = array_map(fn ($i) => ($i + $corte) % 24, range(0, 23));
        $hoy = $porHora($inicio);
        $pasados = collect(range(1, 4))->map(fn ($s) => $porHora($inicio->copy()->subWeeks($s)));

        $acumHoy = $acumNormal = 0.0;
        $lineaHoy = $lineaNormal = [];
        $horaActual = (int) $ahora->format('G');
        $yaPaso = true;
        foreach ($horas as $h) {
            $acumNormal += $pasados->sum(fn ($p) => $p[$h] ?? 0) / 4;
            $lineaNormal[] = round($acumNormal, 2);
            if ($yaPaso) {
                $acumHoy += $hoy[$h] ?? 0;
                $lineaHoy[] = round($acumHoy, 2);
            } else {
                $lineaHoy[] = null;
            }
            if ($h === $horaActual) {
                $yaPaso = false;
            }
        }

        return ['horas' => $horas, 'hoy' => $lineaHoy, 'normal' => $lineaNormal];
    }

    /**
     * Lo que hay que atender hoy, con su botón para resolverlo. Vacío = todo en orden.
     *
     * @param  array{total: int, items: Collection}|null  $porAcabarse
     * @return array<int, array{icono: string, nivel: string, titulo: string, detalle: string, url: string, boton: string}>
     */
    public static function pendientes(User $user, ?array $porAcabarse, int $preciosCosto, ?array $separados): array
    {
        $suc = (int) $user->id_empresa_negocio;
        $hoy = now()->toDateString();
        $lista = [];

        $sunat = MenuComposer::pendientesSunat($user);
        if ($sunat['total']) {
            $lista[] = ['icono' => '🔴', 'nivel' => 'alto', 'titulo' => $sunat['total'].' comprobante(s) sin aceptar en SUNAT',
                'detalle' => $sunat['vencidas'] ? $sunat['vencidas'].' boleta(s) cerca del límite de 7 días' : 'Envíalos para que sean válidos',
                'url' => url('/sunat/envios'), 'boton' => 'Enviar'];
        }

        if ($user->esAdmin() || $user->tieneModulo('/cuentas/cobrar')) {
            $vencidas = DB::table('cuentas_cobrar')->where('id_empresa_negocio', $suc)->whereIn('estado_cob', ['PENDIENTE', 'PARCIAL'])
                ->where('saldo', '>', 0)->where('fec_ven', '<', $hoy)->selectRaw('COUNT(*) as n, COALESCE(SUM(saldo), 0) as saldo')->first();
            if ($vencidas->n) {
                $lista[] = ['icono' => '💸', 'nivel' => 'medio', 'titulo' => 'S/ '.number_format((float) $vencidas->saldo, 2).' por cobrar vencido',
                    'detalle' => $vencidas->n.' cuenta(s) pasaron su fecha de pago', 'url' => url('/cuentas/cobrar'), 'boton' => 'Cobrar'];
            }
        }

        if ($user->esAdmin() || $user->tieneModulo('/cuentas/pagar')) {
            $porPagar = DB::table('cuentas_pagar')->where('id_empresa_negocio', $suc)->whereIn('estado_cob', ['PENDIENTE', 'PARCIAL'])
                ->where('saldo', '>', 0)->where('fec_ven', '<=', now()->addDays(7)->toDateString())->selectRaw('COUNT(*) as n, COALESCE(SUM(saldo), 0) as saldo')->first();
            if ($porPagar->n) {
                $lista[] = ['icono' => '🧾', 'nivel' => 'medio', 'titulo' => 'S/ '.number_format((float) $porPagar->saldo, 2).' por pagar a proveedores',
                    'detalle' => $porPagar->n.' factura(s) vencen esta semana o ya vencieron', 'url' => url('/cuentas/pagar'), 'boton' => 'Ver'];
            }
        }

        if ($porAcabarse && $porAcabarse['total']) {
            // Cada uno con lo que conviene comprar (según lo que se vende por día)
            $nombres = $porAcabarse['items']->take(3)->map(fn ($p) => $p->nombre.($p->stock <= 0 ? ' (se acabó)' : '')
                .($p->sugerido > 0 ? ' · comprar '.rtrim(rtrim(number_format($p->sugerido, 2), '0'), '.') : ''))->implode(', ');
            $lista[] = ['icono' => '📦', 'nivel' => 'medio', 'titulo' => $porAcabarse['total'].' producto(s) por acabarse',
                'detalle' => $nombres.($porAcabarse['total'] > 3 ? '…' : ''),
                'url' => $user->esAdminOCaja() ? route('compras.pedidos') : url('/kardex/stock'), 'boton' => 'Hacer pedido'];
        }

        if ($preciosCosto) {
            $lista[] = ['icono' => '📈', 'nivel' => 'bajo', 'titulo' => $preciosCosto.' producto(s) ganan menos',
                'detalle' => 'Les subió el costo y siguen al mismo precio', 'url' => route('productos.precios_costo'), 'boton' => 'Revisar precios'];
        }

        if ($user->esAdmin() || $user->tieneModulo('/kardex/inventario')) {
            $raros = Cache::remember(self::claveCostosRaros($suc), now()->addHours(6), fn () => CostosRaros::productos($suc)->count());
            if ($raros) {
                $lista[] = ['icono' => '⚠️', 'nivel' => 'bajo', 'titulo' => $raros.' producto(s) con costos absurdos en el kardex',
                    'detalle' => 'Inflan el valor del inventario', 'url' => route('kardex.inventario'), 'boton' => 'Corregir'];
            }
        }

        // Mercadería parada: solo a quien tiene el reporte en su menú (comercio y farmacia), no al restaurante con sus insumos
        if ($user->modulos()->where('mod_url', '/reportes/mercaderia-parada')->exists()) {
            $parada = Cache::remember(self::claveMercaderiaParada($suc), now()->addHours(6), function () use ($suc) {
                $d = MercaderiaParada::datos($suc, self::DIAS_PARADA);

                return ['cantidad' => $d['total_productos'], 'capital' => $d['capital']];
            });
            if ($parada['cantidad'] && $parada['capital'] >= 1) {
                $lista[] = ['icono' => '🧊', 'nivel' => 'bajo', 'titulo' => 'S/ '.number_format($parada['capital'], 2).' en mercadería parada',
                    'detalle' => $parada['cantidad'].' producto(s) sin venderse hace '.self::DIAS_PARADA.' días o más',
                    'url' => route('mercaderia_parada.index', ['dias' => self::DIAS_PARADA]), 'boton' => 'Ver'];
            }
        }

        if (($user->esAdmin() || $user->tieneModulo('/sunat/buzon')) && BuzonSol::disponible()) {
            $rucs = Estudio::activo() ? Estudio::empresas($user)->pluck('IdEmpresa')->all() : [(string) $user->IdEmpresa];
            $buzon = DB::table('buzon_sunat')->whereIn('IdEmpresa', $rucs)->whereNull('visto_at')
                ->when(Schema::hasColumn('buzon_sunat', 'buzon'), fn ($q) => $q->where('buzon', 'NOTIFICACIONES'))
                ->selectRaw('COUNT(*) as n, COALESCE(SUM(urgente), 0) as urgentes')->first();
            if ($buzon->n) {
                $lista[] = ['icono' => $buzon->urgentes ? '🔴' : '📩', 'nivel' => $buzon->urgentes ? 'alto' : 'medio',
                    'titulo' => $buzon->n.' notificación(es) de SUNAT sin ver', 'detalle' => $buzon->urgentes ? $buzon->urgentes.' urgente(s)' : 'En tu Buzón SOL',
                    'url' => route('sunat.buzon', ['ver' => 'nuevas']), 'boton' => 'Ver'];
            }
        }

        if ($separados && $separados['cantidad']) {
            $lista[] = ['icono' => '🛍️', 'nivel' => 'bajo', 'titulo' => $separados['cantidad'].' separado(s) · faltan cobrar S/ '.number_format($separados['por_cobrar'], 2),
                'detalle' => trim(($separados['listos'] ? $separados['listos'].' listo(s) para entregar. ' : '').($separados['vencidos'] ? $separados['vencidos'].' vencido(s).' : '')) ?: 'Apartados pendientes',
                'url' => route('separados.index'), 'boton' => 'Ver'];
        }

        return $lista;
    }

    /** Desde cuántos días sin vender se avisa en Inicio */
    public const DIAS_PARADA = 90;

    /** Se calcula cada 6 horas: recorre el stock y el kardex de toda la sucursal */
    public static function claveMercaderiaParada(int $suc): string
    {
        return "inicio:mercaderia_parada:{$suc}";
    }

    public static function claveCostosRaros(int $suc): string
    {
        return "inicio:costos_raros:{$suc}";
    }

    /**
     * Lo que el sistema descubrió en las ventas (se calcula una vez al día): el día y la hora fuerte, la plata parada
     * en un producto que no se vende, el mejor cliente del mes y el producto que más creció.
     *
     * @return array<int, array{icono: string, texto: string, url: ?string}>
     */
    public static function descubrimientos(int $suc): array
    {
        return Cache::remember("inicio:descubrimientos:{$suc}:".now()->toDateString(), now()->endOfDay(), function () use ($suc) {
            $lista = array_values(array_filter([
                self::diaFuerte($suc), self::productoParado($suc), self::mejorCliente($suc), self::productoEstrella($suc),
            ]));
            // Cada día empieza por otro, para que no se vea siempre lo mismo
            $giro = $lista ? now()->dayOfYear % count($lista) : 0;

            return array_merge(array_slice($lista, $giro), array_slice($lista, 0, $giro));
        });
    }

    private static function diaFuerte(int $suc): ?array
    {
        $mapa = PanelDueno::mapaCalor($suc, now()->subWeeks(8)->toDateString(), now()->subDay()->toDateString());
        $porDia = collect($mapa['porDia'])->filter(fn ($v) => $v > 0);
        if ($porDia->count() < 4 || ! $mapa['pico']) {
            return null;
        }
        $mejor = $porDia->sortDesc()->keys()->first();
        $mas = PanelDueno::variacion((float) $porDia[$mejor], (float) $porDia->avg());
        if ($mas === null || $mas < 15) {
            return null;
        }
        $nombre = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábados', 'domingos'][$mejor];
        $hora = collect($mapa['celdas'][$mejor] ?? [])->sortByDesc('total')->keys()->first();

        return ['icono' => '📅', 'texto' => "Los {$nombre} vendes ".round($mas).'% más que un día normal'.($hora !== null ? ', sobre todo a las '.PanelDueno::hora((int) $hora) : '')
            .'. ¿Tienes el personal y el stock listos para ese día?', 'url' => null];
    }

    private static function productoParado(int $suc): ?array
    {
        $vendidos = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $suc)->where('c.ccafem', '>=', now()->subDays(45)->toDateString())->whereNotNull('d.IdProducto')
            ->distinct()->pluck('d.IdProducto');
        $p = DB::table('productos as p')
            ->join(DB::raw('(SELECT IdProducto, SUM(stock) as stock FROM producto_stock WHERE id_empresa_negocio = '.$suc.' GROUP BY IdProducto) s'), 's.IdProducto', '=', 'p.IdProducto')
            ->where('p.id_empresa_negocio', $suc)->where('p.proest', 'Activo')->where('p.promocion', 0)->where('p.costo', '>', 0)->where('s.stock', '>', 0)
            ->where(fn ($q) => $q->whereNull('p.created_at')->orWhere('p.created_at', '<', now()->subDays(45)))
            ->whereNotIn('p.IdProducto', $vendidos)
            ->orderByRaw('s.stock * p.costo DESC')->first(['p.pronom', 's.stock', 'p.costo']);
        $parado = $p ? round((float) $p->stock * (float) $p->costo, 2) : 0;
        if ($parado < 100) {
            return null;
        }

        return ['icono' => '🧊', 'texto' => "{$p->pronom} no se vende hace más de 45 días y tienes S/ ".number_format($parado, 2).' parados ahí. ¿Una oferta para moverlo?',
            'url' => url('/kardex/stock')];
    }

    private static function mejorCliente(int $suc): ?array
    {
        $c = DB::table('cpe_cabecera')->where('id_empresa_negocio', $suc)->whereNull('ccabaj')->whereIn('tdocod', ['01', '03'])
            ->where('ccafem', '>=', now()->startOfMonth()->toDateString())
            ->whereRaw('LENGTH(ccandi) >= 8')->whereNotIn('ccandi', ['00000000', '99999999', '11111111'])
            ->groupBy('ccandi')->selectRaw('ccandi, MAX(ccanom) as nombre, SUM(ccaitv) as total, COUNT(*) as compras')
            ->havingRaw('COUNT(*) >= 2')->orderByDesc('total')->first();
        if (! $c) {
            return null;
        }

        return ['icono' => '🏆', 'texto' => "Tu mejor cliente del mes: {$c->nombre}, S/ ".number_format((float) $c->total, 2)." en {$c->compras} compras. Un saludo o un descuento lo mantiene contigo.",
            'url' => null];
    }

    private static function productoEstrella(int $suc): ?array
    {
        $vendido = fn (Carbon $desde, Carbon $hasta) => DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')->whereNotIn('c.tdocod', ['07', '08'])
            ->whereBetween('c.ccafem', [$desde->toDateString(), $hasta->toDateString()])
            ->groupBy('d.cdedes')->selectRaw('d.cdedes as nombre, SUM(d.cdecan) as cantidad')->pluck('cantidad', 'nombre')->map(fn ($v) => (float) $v);
        $semana = $vendido(now()->subDays(7), now()->subDay());
        $anterior = $vendido(now()->subDays(14), now()->subDays(8));
        $mejor = $semana->filter(fn ($v, $n) => $v >= 10 && ($anterior[$n] ?? 0) >= 3)
            ->map(fn ($v, $n) => $v / $anterior[$n])->filter(fn ($x) => $x >= 1.5)->sortDesc();
        if ($mejor->isEmpty()) {
            return null;
        }
        $nombre = $mejor->keys()->first();

        return ['icono' => '🚀', 'texto' => "{$nombre} se vendió ".number_format($mejor->first(), 1).' veces más que la semana anterior. Revisa que no te falte stock.',
            'url' => url('/kardex/stock')];
    }

    /**
     * La caja del cajero: si está abierta, desde cuándo, lo vendido en el turno y el efectivo que debería haber.
     *
     * @return array{abierta: bool, desde?: string, ventas?: float, efectivo?: ?float}
     */
    public static function caja(User $user): array
    {
        $turno = Turno::abiertoDe($user);
        if (! $turno) {
            return ['abierta' => false];
        }
        $r = TurnoController::resumen($turno);

        return ['abierta' => true, 'desde' => Carbon::parse($turno->apertura)->format('H:i'), 'ventas' => (float) $r['ventasTotal'],
            'efectivo' => $turno->esCiegoPara($user) ? null : (float) $r['efectivoEsperado']];
    }

    /**
     * Lo del vendedor hoy: los pedidos que armó, su total y cuántos ya cobró la caja.
     *
     * @return array{pedidos: int, total: float, cobrados: int}
     */
    public static function vendedor(User $user): array
    {
        $r = DB::table('proformas')->where('id_empresa_negocio', $user->id_empresa_negocio)->where('IdUsuario', $user->IdUsuario)
            ->where('fecha', now()->toDateString())->where('estado', '!=', 'ANULADO')
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(total), 0) as total, SUM(estado = 'FACTURADA') as cobrados")->first();

        return ['pedidos' => (int) $r->n, 'total' => round((float) $r->total, 2), 'cobrados' => (int) $r->cobrados];
    }
}

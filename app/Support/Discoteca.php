<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Modo discoteca (Mantenimiento › Modo discoteca), todo apagado hasta que el dueño lo active:
 *  - Bolsa de tragos: el precio de algunos tragos sube y baja en vivo según lo que se pide (entre el precio más bajo
 *    y el más alto que puso el dueño). Cada media hora uno cae al mínimo por 5 minutos ("¡CRASH!"). El precio que
 *    se cobra es el de la bolsa en ese momento (Precios::vigentes), en comandas, Punto Venta y caja.
 *  - Pantalla para los televisores: la bolsa, el ranking de las mesas de la noche y la celebración cuando una mesa
 *    pide algo grande ("🍾 ¡Salud BOX 5!").
 *  - Vigilancia de la noche (cada 15 minutos, por Telegram al dueño): lo que se va a acabar en cada barra y lo que
 *    se sale de lo normal (cortesías, anulaciones seguidas, mesas cerradas en cero).
 */
class Discoteca
{
    public const DEFECTO = ['bolsa' => false, 'ranking' => false, 'montos' => false, 'celebrar_desde' => 300, 'vigilancia' => false,
        // Dedicatorias: el producto que se vende como dedicatoria (0 = sin dedicatorias)
        'dedicatoria' => 0,
        // Rey de la noche: el box que más consumió gana un cupón de este monto para su próxima visita (0 = sin cupón)
        'rey' => false, 'rey_premio' => 0];

    /** Minutos de pedidos que mueven el precio de la bolsa */
    private const VENTANA_BOLSA = 15;

    /** Cuánto sube (o baja) el precio por cada unidad pedida sobre (o bajo) el promedio */
    private const SENSIBILIDAD = 0.06;

    public static function disponible(): bool
    {
        static $hay = [];
        $base = DB::connection()->getDatabaseName();

        return $hay[$base] ??= Schema::hasColumn('empresa_negocios', 'discoteca') && Schema::hasTable('bolsa_tragos');
    }

    /** @return array{bolsa: bool, ranking: bool, montos: bool, celebrar_desde: float, vigilancia: bool} */
    public static function config(int $suc): array
    {
        if (! self::disponible()) {
            return self::DEFECTO;
        }
        $guardado = json_decode((string) DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->value('discoteca'), true) ?: [];

        $c = array_merge(self::DEFECTO, array_intersect_key($guardado, self::DEFECTO));
        $c['celebrar_desde'] = (float) $c['celebrar_desde'];
        $c['dedicatoria'] = (int) $c['dedicatoria'];
        $c['rey_premio'] = (float) $c['rey_premio'];

        return $c;
    }

    public static function guardarConfig(int $suc, array $d): void
    {
        $c = [
            'bolsa' => (bool) ($d['bolsa'] ?? false), 'ranking' => (bool) ($d['ranking'] ?? false), 'montos' => (bool) ($d['montos'] ?? false),
            'celebrar_desde' => max(0, round((float) ($d['celebrar_desde'] ?? 300), 2)), 'vigilancia' => (bool) ($d['vigilancia'] ?? false),
            'dedicatoria' => (int) ($d['dedicatoria'] ?? 0), 'rey' => (bool) ($d['rey'] ?? false), 'rey_premio' => max(0, round((float) ($d['rey_premio'] ?? 0), 2)),
        ];
        DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->update(['discoteca' => json_encode($c)]);
    }

    /** La clave del enlace de la pantalla (se crea la primera vez; se puede cambiar si se filtró) */
    public static function token(int $suc, bool $nuevo = false): string
    {
        $actual = DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->value('pantalla_token');
        if ($actual && ! $nuevo) {
            return $actual;
        }
        $token = Str::random(32);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $suc)->update(['pantalla_token' => $token]);

        return $token;
    }

    public static function sucursalDeToken(string $token): ?int
    {
        if (! self::disponible() || ! preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            return null;
        }
        $id = DB::table('empresa_negocios')->where('pantalla_token', $token)->value('id_empresa_negocio');

        return $id ? (int) $id : null;
    }

    /** Inicio de la noche (o del día) que va: con "atiende de noche", desde el mediodía */
    public static function inicioNoche(int $suc, ?Carbon $ahora = null): Carbon
    {
        $ahora ??= now();
        $corte = PanelDueno::corte($suc);

        return $ahora->copy()->subHours($corte)->startOfDay()->addHours($corte);
    }

    // ------------------------------------------------------------------ bolsa de tragos

    /** @return Collection<int, object> los tragos de la bolsa con su nombre y su precio normal */
    public static function tragos(int $suc)
    {
        if (! self::disponible()) {
            return collect();
        }

        return DB::table('bolsa_tragos as b')->join('productos as p', 'p.IdProducto', '=', 'b.IdProducto')
            ->where('b.id_empresa_negocio', $suc)->orderBy('p.pronom')
            ->get(['b.IdProducto', 'b.precio_min', 'b.precio_max', 'b.activo', 'p.pronom', 'p.propun']);
    }

    /** Unidades pedidas de cada trago en la ventana (comandas y ventas directas) */
    private static function demanda(int $suc, array $ids, Carbon $ahora): array
    {
        $desde = $ahora->copy()->subMinutes(self::VENTANA_BOLSA);
        $comandas = DB::table('pedidos_detalle as d')->join('pedidos as p', 'p.ped_id', '=', 'd.ped_id')
            ->where('p.id_empresa_negocio', $suc)->whereIn('d.IdProducto', $ids)->where('d.estadoitem', '!=', 'Eliminado')
            ->whereBetween('d.fecha_hora', [$desde, $ahora])->groupBy('d.IdProducto')->selectRaw('d.IdProducto, SUM(d.ped_det_can) as n')->pluck('n', 'IdProducto');
        $directas = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')->whereNull('c.ped_id')->whereIn('d.IdProducto', $ids)
            ->whereBetween('c.fecha_hora', [$desde, $ahora])->groupBy('d.IdProducto')->selectRaw('d.IdProducto, SUM(d.cdecan) as n')->pluck('n', 'IdProducto');

        return collect($ids)->mapWithKeys(fn ($id) => [$id => (float) ($comandas[$id] ?? 0) + (float) ($directas[$id] ?? 0)])->all();
    }

    /**
     * Precio de cada trago de la bolsa en ese momento (solo con la bolsa prendida).
     *
     * @return array<int, array{precio: float, base: float, min: float, max: float, crash: bool}>
     */
    public static function preciosBolsa(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        if (! self::config($suc)['bolsa']) {
            return [];
        }
        $tragos = self::tragos($suc)->where('activo', 1)->values();
        if ($tragos->isEmpty()) {
            return [];
        }
        $ids = $tragos->pluck('IdProducto')->map(fn ($id) => (int) $id)->all();
        $demanda = self::demanda($suc, $ids, $ahora);
        $promedio = array_sum($demanda) / max(1, count($demanda));
        // Cada media hora, uno de los tragos cae a su mínimo durante 5 minutos
        $bloque = intdiv($ahora->timestamp, 1800);
        $enCrash = $ahora->timestamp % 1800 < 300 ? $ids[crc32($suc.'-'.$bloque) % count($ids)] : null;

        $precios = [];
        foreach ($tragos as $t) {
            $id = (int) $t->IdProducto;
            [$min, $max, $base] = [(float) $t->precio_min, (float) $t->precio_max, (float) $t->propun];
            $precio = $base * (1 + self::SENSIBILIDAD * ($demanda[$id] - $promedio));
            // En pasos de 50 céntimos, dentro del piso y el techo
            $precio = min($max, max($min, round($precio * 2) / 2));
            if ($id === $enCrash) {
                $precio = $min;
            }
            $precios[$id] = ['precio' => round($precio, 2), 'base' => $base, 'min' => $min, 'max' => $max, 'crash' => $id === $enCrash];
        }

        return $precios;
    }

    /**
     * Precios::vigentes: los tragos de la bolsa se cobran a su precio de ese momento (lo demás no cambia).
     *
     * @param  array<int, float>  $precios
     * @return array<int, float>
     */
    public static function aplicarBolsa(array $precios, Carbon $ahora): array
    {
        if (! $precios || ! self::disponible()) {
            return $precios;
        }
        static $memo = [];
        $sucursales = DB::table('bolsa_tragos')->whereIn('IdProducto', array_keys($precios))->where('activo', 1)->distinct()->pluck('id_empresa_negocio');
        foreach ($sucursales as $suc) {
            $clave = DB::connection()->getDatabaseName().'|'.$suc.'|'.$ahora->format('YmdHi');
            $memo[$clave] ??= self::preciosBolsa((int) $suc, $ahora);
            foreach ($memo[$clave] as $id => $b) {
                if (isset($precios[$id])) {
                    $precios[$id] = $b['precio'];
                }
            }
        }

        return $precios;
    }

    /**
     * Para la pantalla: cada trago con su precio, si subió o bajó en los últimos 5 minutos y si está en "crash".
     *
     * @return list<array{id: int, nombre: string, precio: float, base: float, cambio: float, crash: bool}>
     */
    public static function bolsaPantalla(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $ahoraP = self::preciosBolsa($suc, $ahora);
        if (! $ahoraP) {
            return [];
        }
        $antes = self::preciosBolsa($suc, $ahora->copy()->subMinutes(5));
        $nombres = self::tragos($suc)->pluck('pronom', 'IdProducto');

        return collect($ahoraP)->map(fn ($b, $id) => ['id' => (int) $id, 'nombre' => (string) $nombres[$id], 'precio' => $b['precio'], 'base' => $b['base'],
            'cambio' => round($b['precio'] - ($antes[$id]['precio'] ?? $b['precio']), 2), 'crash' => $b['crash']])
            ->sortByDesc('crash')->values()->all();
    }

    // ------------------------------------------------------------------ ranking y celebraciones

    /**
     * Las mesas que más consumen esta noche: lo cobrado más lo que tienen abierto.
     *
     * @return list<array{mesa: string, zona: string, total: float}>
     */
    public static function ranking(int $suc, int $cuantas = 5, ?Carbon $ahora = null): array
    {
        $ahora ??= now();

        return self::rankingEntre($suc, self::inicioNoche($suc, $ahora), $ahora, true, $cuantas);
    }

    /**
     * Ranking de mesas entre dos momentos (con lo que aún tienen abierto, o solo lo cobrado si la noche ya terminó).
     *
     * @return list<array{mes_id: int, mesa: string, zona: string, total: float}>
     */
    private static function rankingEntre(int $suc, Carbon $inicio, Carbon $ahora, bool $abiertos, int $cuantas): array
    {
        $cobrado = DB::table('cpe_cabecera')->where('id_empresa_negocio', $suc)->whereNull('ccabaj')->whereNotNull('mes_id')->where('mes_id', '>', 0)
            ->whereNotIn('tdocod', ['07', '08'])->whereBetween('fecha_hora', [$inicio, $ahora])
            ->groupBy('mes_id')->selectRaw('mes_id, SUM(ccaitv) as total')->pluck('total', 'mes_id');
        $abierto = $abiertos ? DB::table('pedidos')->where('id_empresa_negocio', $suc)->where('ped_est', 'Aperturado')->whereNotNull('mes_id')
            ->where('fecha_hora', '>=', $inicio)->groupBy('mes_id')->selectRaw('mes_id, SUM(ped_tot) as total')->pluck('total', 'mes_id') : collect();
        $totales = [];
        foreach ([$cobrado, $abierto] as $fuente) {
            foreach ($fuente as $mesa => $t) {
                $totales[$mesa] = ($totales[$mesa] ?? 0) + (float) $t;
            }
        }
        arsort($totales);
        $top = array_slice($totales, 0, $cuantas, true);
        $mesas = DB::table('mesas as m')->leftJoin('pisos as p', 'p.pis_id', '=', 'm.pis_id')->whereIn('m.mes_id', array_keys($top) ?: [0])
            ->get(['m.mes_id', 'm.mes_nom', 'p.pis_nom'])->keyBy('mes_id');

        return collect($top)->map(fn ($t, $mesa) => ['mes_id' => (int) $mesa, 'mesa' => (string) ($mesas[$mesa]->mes_nom ?? 'Mesa'),
            'zona' => (string) ($mesas[$mesa]->pis_nom ?? ''), 'total' => round($t, 2)])->values()->all();
    }

    /**
     * Lo grande que pidió una mesa hace poco (una línea desde el monto de "celebrar"): para la pantalla.
     *
     * @return list<array{id: int, mesa: string, zona: string, producto: string, cantidad: float}>
     */
    public static function celebraciones(int $suc, int $despuesDe = 0, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $desde = (float) self::config($suc)['celebrar_desde'];
        if ($desde <= 0) {
            return [];
        }

        return DB::table('pedidos_detalle as d')->join('pedidos as p', 'p.ped_id', '=', 'd.ped_id')
            ->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')->leftJoin('pisos as pi', 'pi.pis_id', '=', 'm.pis_id')
            ->where('p.id_empresa_negocio', $suc)->where('d.estadoitem', '!=', 'Eliminado')->where('d.ped_det_id', '>', $despuesDe)
            ->whereBetween('d.fecha_hora', [$ahora->copy()->subMinutes(3), $ahora])
            ->whereRaw('d.ped_det_can * d.ped_det_pre >= ?', [$desde])
            // La dedicatoria sale con su propio mensaje, no como "¡Salud!"
            ->when(self::config($suc)['dedicatoria'], fn ($q, $id) => $q->where('d.IdProducto', '!=', $id))
            ->orderBy('d.ped_det_id')->limit(5)
            ->get(['d.ped_det_id', 'd.descripcion', 'd.ped_det_can', 'm.mes_nom', 'pi.pis_nom'])
            ->map(fn ($l) => ['id' => (int) $l->ped_det_id, 'mesa' => (string) ($l->mes_nom ?? 'Barra'), 'zona' => (string) ($l->pis_nom ?? ''),
                'producto' => (string) $l->descripcion, 'cantidad' => (float) $l->ped_det_can])->all();
    }

    // ------------------------------------------------------------------ dedicatorias

    /**
     * El producto de la dedicatoria tal como se cobra (con su precio del momento). No necesita estar en la carta:
     * en el QR de la mesa sale su propio botón, aunque el producto no tenga categoría visible.
     *
     * @return array{id: int, nombre: string, precio: float, tipo: int}|null
     */
    public static function productoDedicatoria(int $suc): ?array
    {
        $id = self::config($suc)['dedicatoria'];
        if (! $id) {
            return null;
        }
        $p = DB::table('productos')->where('IdProducto', $id)->where('id_empresa_negocio', $suc)->where('proest', 'Activo')
            ->first(['IdProducto', 'pronom', 'propun', 'promocion']);
        if (! $p) {
            return null;
        }
        $precio = (float) (Precios::vigentes([$p])[$p->IdProducto] ?? $p->propun);

        return $precio > 0 ? ['id' => (int) $p->IdProducto, 'nombre' => (string) $p->pronom, 'precio' => $precio, 'tipo' => (int) $p->promocion] : null;
    }

    /** El mensaje sin lo que agrega la carta QR al pedido ("· PIDIÓ JUAN") */
    private static function mensajeLimpio(string $texto): string
    {
        return trim((string) preg_replace('/\s*·\s*PIDIÓ .*$/u', '', $texto));
    }

    /**
     * Las dedicatorias de la noche: cada línea del producto "Dedicatoria" pedida en una mesa (su mensaje es la nota),
     * con lo que decidió la caja (null = por revisar).
     *
     * @return list<array{id: int, mesa: string, mensaje: string, hora: string, estado: ?string}>
     */
    public static function dedicatorias(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $producto = self::config($suc)['dedicatoria'];
        if (! $producto || ! Schema::hasTable('dedicatorias')) {
            return [];
        }

        return DB::table('pedidos_detalle as d')->join('pedidos as p', 'p.ped_id', '=', 'd.ped_id')
            ->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')->leftJoin('dedicatorias as x', 'x.ped_det_id', '=', 'd.ped_det_id')
            ->where('p.id_empresa_negocio', $suc)->where('d.IdProducto', $producto)->where('d.estadoitem', '!=', 'Eliminado')
            ->where('d.fecha_hora', '>=', self::inicioNoche($suc, $ahora))->orderByDesc('d.ped_det_id')
            ->get(['d.ped_det_id', 'd.item_obs', 'd.fecha_hora', 'm.mes_nom', 'x.estado', 'x.mensaje'])
            ->map(fn ($l) => ['id' => (int) $l->ped_det_id, 'mesa' => (string) ($l->mes_nom ?? 'Barra'),
                'mensaje' => (string) ($l->mensaje ?? self::mensajeLimpio((string) $l->item_obs)), 'hora' => Carbon::parse($l->fecha_hora)->format('H:i'), 'estado' => $l->estado])->all();
    }

    /** La caja aprueba (sale en la pantalla ahora) o rechaza una dedicatoria; al aprobar puede corregir el mensaje */
    public static function decidirDedicatoria(int $suc, int $pedDetId, bool $aprobar, ?string $mensaje, ?int $usuario): void
    {
        $linea = collect(self::dedicatorias($suc))->firstWhere('id', $pedDetId);
        if (! $linea) {
            throw new \RuntimeException('Esa dedicatoria ya no está.');
        }
        $texto = mb_strtoupper(mb_substr(trim((string) ($mensaje ?? $linea['mensaje'])), 0, 120)) ?: null;
        DB::table('dedicatorias')->upsert([['id_empresa_negocio' => $suc, 'ped_det_id' => $pedDetId, 'estado' => $aprobar ? 'APROBADA' : 'RECHAZADA',
            'mensaje' => $texto, 'IdUsuario' => $usuario, 'aprobada_at' => $aprobar ? now() : null, 'created_at' => now(), 'updated_at' => now()]],
            ['ped_det_id'], ['estado', 'mensaje', 'IdUsuario', 'aprobada_at', 'updated_at']);
    }

    /**
     * Las aprobadas en los últimos 2 minutos (cada televisor muestra cada una una vez).
     *
     * @return list<array{id: string, mesa: string, mensaje: string}>
     */
    public static function dedicatoriasPantalla(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        if (! self::config($suc)['dedicatoria'] || ! Schema::hasTable('dedicatorias')) {
            return [];
        }

        return DB::table('dedicatorias as x')->join('pedidos_detalle as d', 'd.ped_det_id', '=', 'x.ped_det_id')
            ->join('pedidos as p', 'p.ped_id', '=', 'd.ped_id')->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')
            ->where('x.id_empresa_negocio', $suc)->where('x.estado', 'APROBADA')->whereBetween('x.aprobada_at', [$ahora->copy()->subMinutes(2), $ahora])
            ->orderBy('x.aprobada_at')->get(['x.id', 'x.mensaje', 'x.aprobada_at', 'm.mes_nom'])
            // La clave lleva la hora de aprobación: "Mostrar otra vez" vuelve a salir en los televisores que ya la mostraron
            ->map(fn ($x) => ['id' => $x->id.'-'.Carbon::parse($x->aprobada_at)->timestamp, 'mesa' => (string) ($x->mes_nom ?? ''), 'mensaje' => (string) $x->mensaje])->all();
    }

    // ------------------------------------------------------------------ Rey de la noche

    /**
     * El Rey de la noche que terminó (la mesa que más consumió, sin contar lo que quedó abierto). Se decide la primera
     * vez que se consulta después de esa noche y, si hay premio, se le crea un cupón de un solo uso por 30 días.
     */
    public static function reyAnterior(int $suc, ?Carbon $ahora = null): ?object
    {
        $ahora ??= now();
        $c = self::config($suc);
        if (! $c['rey'] || ! Schema::hasTable('reyes_noche')) {
            return null;
        }
        $fin = self::inicioNoche($suc, $ahora);
        $inicio = $fin->copy()->subDay();
        $noche = $inicio->toDateString();
        $rey = DB::table('reyes_noche')->where('id_empresa_negocio', $suc)->where('noche', $noche)->first();
        if ($rey) {
            return $rey;
        }
        $primero = self::rankingEntre($suc, $inicio, $fin->copy()->subSecond(), false, 1)[0] ?? null;
        if (! $primero) {
            return null;
        }
        // Varios televisores consultan a la vez: uno solo corona al rey (si no, se crearían cupones de más)
        $candado = Cache::lock('rey:'.DB::connection()->getDatabaseName().':'.$suc.':'.$noche, 15);
        if (! $candado->get()) {
            return null;
        }
        try {
            return self::coronar($suc, $c, $noche, $inicio, $primero, $ahora);
        } finally {
            $candado->release();
        }
    }

    /** Crea el rey de esa noche (y su cupón), si otro no lo creó justo antes */
    private static function coronar(int $suc, array $c, string $noche, Carbon $inicio, array $primero, Carbon $ahora): object
    {
        if ($rey = DB::table('reyes_noche')->where('id_empresa_negocio', $suc)->where('noche', $noche)->first()) {
            return $rey;
        }
        $cupon = null;
        $codigo = null;
        if ($c['rey_premio'] > 0 && Schema::hasTable('cupones')) {
            $codigo = 'REY'.strtoupper(Str::random(5));
            $cupon = DB::table('cupones')->insertGetId(['id_empresa_negocio' => $suc, 'codigo' => $codigo,
                'descripcion' => mb_substr('Rey de la noche '.$inicio->format('d/m').' · '.$primero['mesa'], 0, 120), 'tipo' => 'S', 'valor' => $c['rey_premio'],
                'minimo' => 0, 'desde' => $ahora->toDateString(), 'hasta' => $ahora->copy()->addDays(30)->toDateString(), 'usos_max' => 1, 'usos' => 0,
                'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('reyes_noche')->insertOrIgnore(['id_empresa_negocio' => $suc, 'noche' => $noche, 'mes_id' => $primero['mes_id'], 'mesa' => $primero['mesa'],
            'zona' => $primero['zona'] ?: null, 'total' => $primero['total'], 'cupon_id' => $cupon, 'cupon_codigo' => $codigo, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('reyes_noche')->where('id_empresa_negocio', $suc)->where('noche', $noche)->first();
    }

    /** @return Collection<int, object> los últimos reyes, con su cupón */
    public static function reyes(int $suc, int $cuantos = 10)
    {
        if (! Schema::hasTable('reyes_noche')) {
            return collect();
        }

        return DB::table('reyes_noche as r')->leftJoin('cupones as c', 'c.id', '=', 'r.cupon_id')->where('r.id_empresa_negocio', $suc)
            ->orderByDesc('r.noche')->limit($cuantos)->get(['r.*', 'c.valor as premio', 'c.hasta as vence', 'c.usos as usado']);
    }

    /** Mensaje de WhatsApp para avisarle al Rey su premio */
    public static function mensajeRey(object $rey, string $negocio): string
    {
        return "👑 ¡Felicitaciones! Tu mesa {$rey->mesa} fue el REY DE LA NOCHE en {$negocio} el ".Carbon::parse($rey->noche)->format('d/m').'.'
            .($rey->cupon_codigo ? "\n\n🎁 Tu premio: S/ ".number_format((float) ($rey->premio ?? 0), 2)." de consumo en tu próxima visita.\nTu código: *{$rey->cupon_codigo}* (vale hasta el "
                .Carbon::parse($rey->vence)->format('d/m').').' : '')
            ."\n\n¡Te esperamos!";
    }

    // ------------------------------------------------------------------ vigilancia de la noche

    /**
     * Lo que avisa la vigilancia ahora mismo (cada aviso una sola vez por noche).
     *
     * @return list<array{titulo: string, texto: string}>
     */
    public static function vigilar(int $suc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $inicio = self::inicioNoche($suc, $ahora);
        $noche = $inicio->format('Ymd');
        $avisos = [];
        $una = function (string $clave, string $titulo, string $texto) use (&$avisos, $suc, $noche) {
            // La base va en la clave: la sucursal 1 de una empresa no tapa los avisos de la sucursal 1 de otra
            if (Cache::add('discoteca:'.DB::connection()->getDatabaseName().":{$suc}:{$noche}:{$clave}", 1, now()->addHours(30))) {
                $avisos[] = ['titulo' => $titulo, 'texto' => $texto];
            }
        };

        // 1. Lo que se va a acabar: el ritmo de la última hora contra lo que queda en cada almacén (barra)
        $hace1h = $ahora->copy()->subHour();
        $ritmo = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')->whereNotNull('d.IdProducto')->whereBetween('c.fecha_hora', [$hace1h, $ahora])
            ->groupBy('d.IdProducto', 'c.id_almacen')->selectRaw('d.IdProducto, c.id_almacen, SUM(d.cdecan * COALESCE(NULLIF(d.cpe_det_factor, 0), 1)) as n')->get();
        foreach ($ritmo as $r) {
            if ((float) $r->n < 2 || ! $r->id_almacen) {
                continue;
            }
            $stock = (float) DB::table('producto_stock')->where('IdProducto', $r->IdProducto)->where('id_almacen', $r->id_almacen)->value('stock');
            if ($stock <= 0) {
                continue;
            }
            $horas = $stock / (float) $r->n;
            if ($horas > 1.5) {
                continue;
            }
            $nombre = (string) DB::table('productos')->where('IdProducto', $r->IdProducto)->value('pronom');
            $almacen = (string) DB::table('almacenes')->where('id_almacen', $r->id_almacen)->value('descripcion');
            $otro = DB::table('producto_stock as s')->join('almacenes as a', 'a.id_almacen', '=', 's.id_almacen')
                ->where('s.IdProducto', $r->IdProducto)->where('s.id_almacen', '!=', $r->id_almacen)->where('a.id_empresa_negocio', $suc)
                ->where('s.stock', '>', 0)->orderByDesc('s.stock')->first(['a.descripcion', 's.stock']);
            $una('stock-'.$r->IdProducto.'-'.$r->id_almacen, "⚠ Se acaba {$nombre}",
                "A este ritmo se acaba en {$almacen} a las ".$ahora->copy()->addMinutes((int) round($horas * 60))->format('H:i')
                .' (quedan '.self::num($stock).', se venden '.self::num((float) $r->n).' por hora).'
                .($otro ? " En {$otro->descripcion} hay ".self::num((float) $otro->stock).': pásale.' : ''));
        }

        // 2. Muchas cortesías: más del doble de lo normal para esta noche (el mismo día de las 4 semanas pasadas, hasta esta hora)
        $cortesias = fn (Carbon $a, Carbon $b) => (int) DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
            ->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')->where('d.cortesia', 1)->whereBetween('c.fecha_hora', [$a, $b])->count();
        $hoy = $cortesias($inicio, $ahora);
        $normal = collect(range(1, 4))->avg(fn ($s) => $cortesias($inicio->copy()->subWeeks($s), $ahora->copy()->subWeeks($s)));
        if ($hoy >= 5 && $hoy > 2 * max(1, $normal)) {
            $quien = DB::table('cpe_detalle as d')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'd.IdCpe_cabecera')
                ->leftJoin('users as u', 'u.IdUsuario', '=', 'c.IdUsuario')->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')
                ->where('d.cortesia', 1)->whereBetween('c.fecha_hora', [$inicio, $ahora])->groupBy('u.apeusu')
                ->selectRaw('u.apeusu as nombre, COUNT(*) as n')->orderByDesc('n')->first();
            $una('cortesias', '🎁 Muchas cortesías esta noche', "Van {$hoy} cortesías (lo normal a esta hora es ".self::num((float) $normal).')'
                .($quien ? ". Quien más dio: {$quien->nombre} ({$quien->n})." : '.'));
        }

        // 3. Anulaciones seguidas: 3 o más del mismo usuario en la última hora
        $anuladas = DB::table('cpe_cabecera as c')->leftJoin('users as u', 'u.IdUsuario', '=', 'c.IdUsuario_baja')->where('c.id_empresa_negocio', $suc)
            ->whereNotNull('c.ccabaj')->whereBetween('c.ccabaj', [$hace1h, $ahora])->groupBy('c.IdUsuario_baja', 'u.apeusu')
            ->selectRaw('c.IdUsuario_baja as id, u.apeusu as nombre, COUNT(*) as n, SUM(c.ccaitv) as total')->havingRaw('COUNT(*) >= 3')->get();
        foreach ($anuladas as $a) {
            $una('anula-'.$a->id.'-'.$ahora->format('H'), '🚫 Anulaciones seguidas', ($a->nombre ?: 'Un usuario')." anuló {$a->n} ventas en la última hora (S/ "
                .number_format((float) $a->total, 2).').');
        }

        // 4. Mesas cerradas en cero
        $cero = DB::table('cpe_cabecera as c')->leftJoin('mesas as m', 'm.mes_id', '=', 'c.mes_id')->where('c.id_empresa_negocio', $suc)->whereNull('c.ccabaj')
            ->where('c.mes_id', '>', 0)->where('c.ccaitv', '<=', 0)->whereBetween('c.fecha_hora', [$inicio, $ahora])->get(['c.IdCpe_cabecera', 'm.mes_nom', 'c.fecha_hora']);
        foreach ($cero as $c) {
            $una('cero-'.$c->IdCpe_cabecera, '🔎 Mesa cerrada en S/ 0', ($c->mes_nom ?: 'Una mesa').' se cerró en cero a las '.Carbon::parse($c->fecha_hora)->format('H:i').'.');
        }

        return $avisos;
    }

    private static function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1), '0'), '.');
    }
}

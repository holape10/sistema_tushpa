<?php

namespace App\Support\Sedes;

use App\Support\AvisosTelegram;
use App\Support\Notas;
use App\Support\PanelDueno;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Torre de control: todas las sedes de la empresa en una pantalla, en vivo. Cuánto va vendiendo cada una hoy (contra el
 * mismo momento de la semana pasada), sus cajas abiertas, mesas ocupadas, platos atrasados en cocina y la meta del día.
 * Cada sede sale en verde, ámbar o rojo con el motivo. Solo lee.
 */
class TorreControl
{
    /** Sin ventas tantos minutos, con caja abierta y a una hora en que la semana pasada sí se vendía: algo pasa */
    public const MINUTOS_SIN_VENTA = 60;

    /** Platos atrasados en cocina para que la sede se ponga en rojo */
    public const PLATOS_ATRASADOS = 3;

    /** Cuánto debe caer la venta contra la semana pasada (al mismo momento) para avisar */
    public const CAIDA = 30;

    /**
     * @return list<array<string, mixed>>
     */
    public static function sedes(string $ruc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();
        $sedes = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->whereNull('estado')->orWhere('estado', 'Activo'))
            ->orderBy('id_empresa_negocio')->get(['id_empresa_negocio', 'nombre_comercial', 'kds_rojo']);

        return $sedes->map(fn ($s) => self::sede($s, $ahora))->all();
    }

    /** @return array<string, mixed> */
    private static function sede(object $s, Carbon $ahora): array
    {
        $suc = (int) $s->id_empresa_negocio;
        $corte = PanelDueno::corte($suc);
        $inicioHoy = $ahora->copy()->subHours($corte)->startOfDay()->addHours($corte);
        $hoy = PanelDueno::totales($suc, $inicioHoy->toDateTimeString(), $ahora->toDateTimeString());
        $antes = PanelDueno::totales($suc, $inicioHoy->copy()->subWeek()->toDateTimeString(), $ahora->copy()->subWeek()->toDateTimeString());
        // La semana pasada, en la hora que viene detrás de este momento: ¿a esta hora se suele vender?
        $horaPasada = PanelDueno::totales($suc, $ahora->copy()->subWeek()->subMinutes(self::MINUTOS_SIN_VENTA)->toDateTimeString(), $ahora->copy()->subWeek()->toDateTimeString());

        $ultima = DB::table('cpe_cabecera')->where('id_empresa_negocio', $suc)->whereNull('ccabaj')
            ->where('fecha_hora', '>=', $inicioHoy)->max('fecha_hora');
        $minutosSinVenta = $ultima ? (int) Carbon::parse($ultima)->diffInMinutes($ahora) : null;
        $cajas = DB::table('turnos')->where('id_empresa_negocio', $suc)->where('estado', 'ABIERTO')->count();
        $mesas = Schema::hasTable('mesas') ? DB::table('mesas')->where('id_empresa_negocio', $suc)
            ->selectRaw("COUNT(*) as total, SUM(mes_est = 'Ocupada') as ocupadas")->first() : null;
        $rojo = (int) ($s->kds_rojo ?: 20);
        $atrasados = Schema::hasTable('cocina_items') ? (int) DB::table('cocina_items as i')->join('cocina_tickets as t', 't.id', '=', 'i.ticket_id')
            ->where('t.id_empresa_negocio', $suc)->whereNull('i.listo')->where('i.anulado', 0)
            ->whereBetween('t.creado', [$ahora->copy()->subDay(), $ahora->copy()->subMinutes($rojo)])->count() : 0;
        $meta = PanelDueno::metaNoche($suc, $ahora->copy()->subHours($corte));
        $variacion = PanelDueno::variacion($hoy->total, $antes->total);

        // El semáforo: lo más grave primero
        $motivos = [];
        if ($atrasados >= self::PLATOS_ATRASADOS) {
            $motivos[] = ['rojo', "{$atrasados} platos atrasados en cocina", 'cocina'];
        }
        if ($cajas > 0 && $horaPasada->total > 0 && ($minutosSinVenta === null || $minutosSinVenta >= self::MINUTOS_SIN_VENTA)) {
            $motivos[] = ['rojo', $minutosSinVenta === null ? 'Caja abierta y sin ventas hoy' : "Sin ventas hace {$minutosSinVenta} min", 'sin_venta'];
        }
        if (! $cajas && $hoy->total <= 0 && $horaPasada->total > 0) {
            $motivos[] = ['ambar', 'No abrió caja (la semana pasada a esta hora ya vendía)', 'sin_caja'];
        }
        if ($variacion !== null && $variacion <= -self::CAIDA && $hoy->total > 0) {
            $motivos[] = ['ambar', 'Vende '.abs($variacion).' % menos que el mismo día de la semana pasada', 'caida'];
        }
        if ($atrasados > 0 && $atrasados < self::PLATOS_ATRASADOS) {
            $motivos[] = ['ambar', "{$atrasados} plato(s) atrasado(s) en cocina", 'cocina_poco'];
        }
        $color = collect($motivos)->contains(fn ($m) => $m[0] === 'rojo') ? 'rojo' : ($motivos ? 'ambar' : 'verde');

        return [
            'id' => $suc, 'nombre' => (string) $s->nombre_comercial, 'color' => $color, 'motivos' => array_column($motivos, 1), 'codigos' => array_column(array_filter($motivos, fn ($m) => $m[0] === 'rojo'), 2),
            'hoy' => $hoy->total, 'tickets' => $hoy->tickets, 'promedio' => $hoy->promedio, 'antes' => $antes->total, 'variacion' => $variacion,
            'meta' => $meta, 'avance' => $meta ? round($hoy->total / $meta * 100, 1) : null,
            'cajas' => $cajas, 'mesas_total' => (int) ($mesas->total ?? 0), 'mesas_ocupadas' => (int) ($mesas->ocupadas ?? 0),
            'atrasados' => $atrasados, 'ultima_venta' => $ultima ? Carbon::parse($ultima)->format('H:i') : null, 'minutos_sin_venta' => $minutosSinVenta,
        ];
    }

    /** Las ventas de hoy por hora de todas las sedes juntas (para la gráfica) */
    public static function porHora(string $ruc, ?Carbon $ahora = null): array
    {
        $ahora ??= now();

        return DB::table('cpe_cabecera as c')->where('c.IdEmpresa', $ruc)->whereNull('c.ccabaj')
            ->whereBetween('c.fecha_hora', [$ahora->copy()->startOfDay(), $ahora])
            ->groupBy(DB::raw('HOUR(c.fecha_hora)'))->orderBy('hora')
            ->selectRaw('HOUR(c.fecha_hora) as hora, SUM('.Notas::SIGNO_SQL.' * c.ccaitv) as total')
            ->pluck('total', 'hora')->map(fn ($t) => round((float) $t, 2))->all();
    }

    /**
     * Avisa por Telegram (a los administradores con "alertas" prendidas) cuando una sede se pone en rojo. Una vez por
     * sede y motivo al día. Solo para empresas con más de una sede. Devuelve cuántos avisos encoló.
     */
    public static function vigilar(?Carbon $ahora = null): int
    {
        $ahora ??= now();
        if (! AvisosTelegram::disponible()) {
            return 0;
        }
        $avisos = 0;
        $empresas = DB::table('empresa_negocios')->groupBy('IdEmpresa')->havingRaw('COUNT(*) > 1')->pluck('IdEmpresa');
        foreach ($empresas as $ruc) {
            foreach (self::sedes((string) $ruc, $ahora) as $sede) {
                if ($sede['color'] !== 'rojo') {
                    continue;
                }
                $clave = 'torre:'.DB::connection()->getDatabaseName().':'.$sede['id'].':'.$ahora->toDateString().':'.implode(',', $sede['codigos']);
                if (! Cache::add($clave, 1, $ahora->copy()->endOfDay())) {
                    continue;
                }
                AvisosTelegram::alerta($sede['id'], '🔴 Sede en rojo', implode("\n", array_map(fn ($m) => '• '.$m, $sede['motivos'])));
                $avisos++;
            }
        }
        AvisosTelegram::enviar();

        return $avisos;
    }
}

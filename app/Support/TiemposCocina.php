<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tiempos de cocina: cuánto demora cada plato desde que llega a la pantalla de cocina hasta que se marca listo, qué platos
 * se atrasan y a qué hora y qué día la cocina va más lenta. Solo lee lo que la pantalla de cocina ya guarda.
 *
 * Un plato que alguien olvidó marcar como listo (más de MAXIMO minutos) no cuenta: inflaría los promedios.
 */
class TiemposCocina
{
    /** Más que esto es un plato que se olvidó marcar, no un plato lento */
    public const MAXIMO = 180;

    public const DIAS = [1 => 'Domingo', 2 => 'Lunes', 3 => 'Martes', 4 => 'Miércoles', 5 => 'Jueves', 6 => 'Viernes', 7 => 'Sábado'];

    /**
     * @return array{promedio: ?float, despachados: float, tarde: float, porcentaje_tarde: ?float, rojo: int, platos: Collection, horas: Collection, dias: Collection}
     */
    public static function datos(int $sucursal, string $desde, string $hasta, ?int $estacion = null): array
    {
        $rojo = (int) (DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('kds_rojo') ?: 20);
        $minutos = 'TIMESTAMPDIFF(SECOND, t.creado, i.listo) / 60';
        $base = fn () => DB::table('cocina_items as i')->join('cocina_tickets as t', 't.id', '=', 'i.ticket_id')
            ->where('t.id_empresa_negocio', $sucursal)->where('i.anulado', 0)->whereNotNull('i.listo')
            ->whereBetween('t.creado', [$desde.' 00:00:00', $hasta.' 23:59:59'])
            ->whereRaw("{$minutos} BETWEEN 0 AND ?", [self::MAXIMO])
            ->when($estacion, fn ($q) => $q->where('i.estacion', $estacion));
        $columnas = fn (string $grupo) => [DB::raw("{$grupo} as grupo"), DB::raw('SUM(i.cantidad) as cantidad'), DB::raw("AVG({$minutos}) as promedio"),
            DB::raw("MAX({$minutos}) as maximo"), DB::raw("SUM(CASE WHEN {$minutos} > {$rojo} THEN i.cantidad ELSE 0 END) as tarde")];

        $platos = $base()->groupBy('i.descripcion')->orderByDesc('promedio')->get($columnas('i.descripcion'))
            ->map(fn ($p) => self::fila($p));
        $horas = $base()->groupBy(DB::raw('HOUR(t.creado)'))->orderBy('grupo')->get($columnas('HOUR(t.creado)'))
            ->map(fn ($h) => self::fila($h));
        $dias = $base()->groupBy(DB::raw('DAYOFWEEK(t.creado)'))->get($columnas('DAYOFWEEK(t.creado)'))
            ->map(fn ($d) => self::fila($d))->sortBy(fn ($d) => ($d->grupo + 5) % 7)->values();   // de lunes a domingo

        $total = $base()->first([DB::raw('SUM(i.cantidad) as cantidad'), DB::raw("AVG({$minutos}) as promedio"),
            DB::raw("SUM(CASE WHEN {$minutos} > {$rojo} THEN i.cantidad ELSE 0 END) as tarde")]);
        $despachados = (float) ($total->cantidad ?? 0);

        return [
            'promedio' => $total->promedio !== null ? round((float) $total->promedio, 1) : null,
            'despachados' => $despachados,
            'tarde' => (float) ($total->tarde ?? 0),
            'porcentaje_tarde' => $despachados > 0 ? round((float) $total->tarde / $despachados * 100, 1) : null,
            'rojo' => $rojo,
            'platos' => $platos,
            'horas' => $horas,
            'dias' => $dias,
        ];
    }

    private static function fila(object $f): object
    {
        $cantidad = (float) $f->cantidad;

        return (object) [
            'grupo' => $f->grupo, 'cantidad' => $cantidad, 'promedio' => round((float) $f->promedio, 1), 'maximo' => round((float) $f->maximo, 1),
            'tarde' => (float) $f->tarde, 'porcentaje_tarde' => $cantidad > 0 ? round((float) $f->tarde / $cantidad * 100, 1) : 0.0,
        ];
    }
}

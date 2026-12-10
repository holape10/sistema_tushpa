<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Costo laboral contra ventas de una sucursal: cuánto de lo vendido se va en pagar al personal y a qué horas sobra o falta
 * gente. Solo lee: planilla, trabajadores, asistencia y ventas.
 *
 * El costo del mes sale de la planilla de ese mes (ingresos + EsSalud de los trabajadores de la sucursal). Si aún no se
 * generó, se estima con el sueldo de cada trabajador activo (+ asignación familiar + EsSalud).
 * Lo sano en restaurantes es que el personal cueste entre el 25 % y el 30 % de las ventas.
 */
class CostoLaboral
{
    public const SANO = 30;

    public const ALTO = 35;

    /**
     * Costo del personal de la sucursal en un mes.
     *
     * @return array{costo: float, fuente: string, trabajadores: int} fuente: planilla | estimado | sin_datos
     */
    public static function costoMes(int $sucursal, string $ruc, string $periodo): array
    {
        if (! Schema::hasTable('planilla_trabajadores')) {
            return ['costo' => 0.0, 'fuente' => 'sin_datos', 'trabajadores' => 0];
        }
        $planilla = DB::table('planillas')->where('IdEmpresa', $ruc)->where('periodo', $periodo)->value('id');
        if ($planilla) {
            $fila = DB::table('planilla_detalle as d')->join('empleado as e', 'e.emp_id', '=', 'd.emp_id')
                ->where('d.planilla_id', $planilla)->where('e.id_empresa_negocio', $sucursal)
                ->selectRaw('COUNT(*) as n, COALESCE(SUM(d.total_ingresos + d.essalud), 0) as costo')->first();
            if ((int) $fila->n > 0) {
                return ['costo' => round((float) $fila->costo, 2), 'fuente' => 'planilla', 'trabajadores' => (int) $fila->n];
            }
        }

        // Sin planilla del mes: sueldo de los trabajadores activos en ese mes
        $inicio = Carbon::createFromFormat('!Ym', $periodo);
        $fin = $inicio->copy()->endOfMonth()->toDateString();
        $p = DB::table('planilla_parametros')->where('IdEmpresa', $ruc)->where('anio', '<=', $inicio->year)->orderByDesc('anio')->first();
        $rmv = (float) ($p->rmv ?? 1130);
        $essalud = (float) ($p->essalud ?? 9) / 100;
        $trabajadores = DB::table('planilla_trabajadores as t')->join('empleado as e', 'e.emp_id', '=', 't.emp_id')
            ->where('t.IdEmpresa', $ruc)->where('t.activo', 1)->where('e.id_empresa_negocio', $sucursal)->where('t.sueldo', '>', 0)
            ->where(fn ($w) => $w->whereNull('t.fecha_ingreso')->orWhere('t.fecha_ingreso', '<=', $fin))
            ->where(fn ($w) => $w->whereNull('t.fecha_cese')->orWhere('t.fecha_cese', '>=', $inicio->toDateString()))
            ->get(['t.sueldo', 't.asignacion_familiar']);
        $costo = $trabajadores->sum(function ($t) use ($rmv, $essalud) {
            $ingresos = (float) $t->sueldo + ($t->asignacion_familiar ? $rmv * 0.10 : 0);

            return $ingresos + max($ingresos, $rmv) * $essalud;
        });

        return ['costo' => round($costo, 2), 'fuente' => $trabajadores->isEmpty() ? 'sin_datos' : 'estimado', 'trabajadores' => $trabajadores->count()];
    }

    /** Ventas de la sucursal entre dos fechas (las notas de crédito restan) */
    public static function ventas(int $sucursal, string $desde, string $hasta): float
    {
        return round((float) DB::table('cpe_cabecera as c')->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')
            ->whereBetween('c.ccafem', [$desde, $hasta])->sum(DB::raw(Notas::SIGNO_SQL.' * c.ccaitv')), 2);
    }

    public static function porcentaje(float $costo, float $ventas): ?float
    {
        return $ventas > 0 ? round($costo / $ventas * 100, 1) : null;
    }

    /** Verde, ámbar o rojo según cuánto de la venta se va en personal */
    public static function color(?float $porcentaje): string
    {
        return match (true) {
            $porcentaje === null => 'text-gray-400',
            $porcentaje <= self::SANO => 'text-emerald-600',
            $porcentaje <= self::ALTO => 'text-amber-600',
            default => 'text-red-600',
        };
    }

    /**
     * Los últimos meses: ventas, costo del personal y qué porcentaje es.
     *
     * @return list<array{periodo: string, ventas: float, costo: float, fuente: string, porcentaje: ?float}>
     */
    public static function meses(int $sucursal, string $ruc, string $hasta, int $cuantos = 6): array
    {
        $fin = Carbon::createFromFormat('!Ym', $hasta);
        $filas = [];
        for ($i = $cuantos - 1; $i >= 0; $i--) {
            $mes = $fin->copy()->subMonthsNoOverflow($i);
            $c = self::costoMes($sucursal, $ruc, $mes->format('Ym'));
            $v = self::ventas($sucursal, $mes->toDateString(), $mes->copy()->endOfMonth()->toDateString());
            $filas[] = ['periodo' => $mes->format('Ym'), 'ventas' => $v, 'costo' => $c['costo'], 'fuente' => $c['fuente'], 'porcentaje' => self::porcentaje($c['costo'], $v)];
        }

        return $filas;
    }

    /**
     * Por hora del día (según la asistencia del mes): cuánta gente trabaja en promedio, cuánto se vende y cuánto vende
     * cada persona. Donde cada persona vende poco sobra gente; donde vende mucho, falta.
     *
     * @return array{horas: list<array{hora: int, personas: float, ventas: float, por_persona: ?float}>, dias: int, horas_hombre: float}
     */
    public static function porHora(int $sucursal, string $periodo): array
    {
        $inicio = Carbon::createFromFormat('!Ym', $periodo);
        $fin = $inicio->copy()->endOfMonth();
        $minutos = array_fill(0, 24, 0);
        $diasConGente = [];
        if (Schema::hasTable('asistencias')) {
            DB::table('asistencias')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
                ->get(['fecha', 'check_in_1', 'check_out_1', 'check_in_2', 'check_out_2'])
                ->each(function ($a) use (&$minutos, &$diasConGente) {
                    foreach ([['check_in_1', 'check_out_1'], ['check_in_2', 'check_out_2']] as [$entra, $sale]) {
                        if (! $a->$entra || ! $a->$sale) {
                            continue;
                        }
                        $diasConGente[$a->fecha] = true;
                        self::repartir(Carbon::parse($a->$entra), Carbon::parse($a->$sale), $minutos);
                    }
                });
        }
        $dias = max(count($diasConGente), 1);

        $ventas = DB::table('cpe_cabecera as c')->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')
            ->whereBetween('c.fecha_hora', [$inicio->toDateTimeString(), $fin->toDateTimeString()])
            ->when($diasConGente, fn ($q) => $q->whereIn('c.ccafem', array_keys($diasConGente)))
            ->groupBy(DB::raw('HOUR(c.fecha_hora)'))
            ->selectRaw('HOUR(c.fecha_hora) as hora, SUM('.Notas::SIGNO_SQL.' * c.ccaitv) as total')->pluck('total', 'hora');

        $horas = [];
        foreach (range(0, 23) as $h) {
            $personas = round($minutos[$h] / 60 / $dias, 1);
            $venta = round((float) ($ventas[$h] ?? 0) / $dias, 2);
            if ($personas <= 0 && $venta <= 0) {
                continue;
            }
            $horas[] = ['hora' => $h, 'personas' => $personas, 'ventas' => $venta, 'por_persona' => $personas > 0 ? round($venta / $personas, 2) : null];
        }

        return ['horas' => $horas, 'dias' => count($diasConGente), 'horas_hombre' => round(array_sum($minutos) / 60, 1)];
    }

    /** Suma los minutos de un tramo de trabajo a cada hora del día que toca */
    private static function repartir(Carbon $desde, Carbon $hasta, array &$minutos): void
    {
        if ($hasta->lte($desde) || $desde->diffInHours($hasta) > 24) {
            return;
        }
        $cursor = $desde->copy();
        while ($cursor->lt($hasta)) {
            $finHora = $cursor->copy()->startOfHour()->addHour();
            $corte = $finHora->lt($hasta) ? $finHora : $hasta;
            $minutos[$cursor->hour] += $cursor->diffInMinutes($corte);
            $cursor = $corte;
        }
    }
}

<?php

namespace App\Support\Sedes;

use App\Support\CostoLaboral;
use App\Support\PanelDueno;
use App\Support\Rentabilidad;
use App\Support\TiemposCocina;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Liga de sucursales: las sedes comparadas en un mes, rubro por rubro. Marca a la mejor y a la peor en cada uno y
 * avisa lo que se sale de lo normal ("el doble de anulaciones que el promedio"). Solo lee lo que ya registran
 * ventas, costos, planilla, cocina, mermas y encuestas.
 */
class LigaSucursales
{
    /**
     * Los rubros: nombre, si gana el más alto (true) o el más bajo (false), y cómo se muestra.
     *
     * @var array<string, array{0: string, 1: bool, 2: string}>
     */
    public const RUBROS = [
        'ventas' => ['Ventas', true, 'soles'],
        'ticket' => ['Ticket promedio', true, 'soles'],
        'food_cost' => ['Costo de lo vendido', false, 'pct'],
        'merma' => ['Merma', false, 'pct'],
        'laboral' => ['Costo laboral', false, 'pct'],
        'cocina' => ['Tiempo de cocina', false, 'min'],
        'encuesta' => ['Encuestas', true, 'nota'],
        'anulaciones' => ['Anulaciones', false, 'pct'],
    ];

    /** Desde cuántas veces el promedio se avisa ("el doble") */
    public const VECES = 1.8;

    /**
     * @return array{sedes: list<array<string, mixed>>, mejor: array<string, ?int>, peor: array<string, ?int>, promedio: array<string, ?float>, avisos: list<string>}
     */
    public static function mes(string $ruc, string $periodo): array
    {
        $inicio = Carbon::createFromFormat('!Ym', $periodo);
        $desde = $inicio->toDateString();
        $hasta = min($inicio->copy()->endOfMonth()->toDateString(), now()->toDateString());
        $sedes = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->whereNull('estado')->orWhere('estado', 'Activo'))
            ->orderBy('id_empresa_negocio')->get(['id_empresa_negocio', 'nombre_comercial']);

        $filas = $sedes->map(fn ($s) => ['id' => (int) $s->id_empresa_negocio, 'nombre' => (string) $s->nombre_comercial]
            + self::valores((int) $s->id_empresa_negocio, $ruc, $periodo, $desde, $hasta))->all();

        $mejor = $peor = $promedio = [];
        $avisos = [];
        foreach (self::RUBROS as $clave => [$nombre, $altoGana]) {
            $conDato = collect($filas)->filter(fn ($f) => $f[$clave] !== null);
            $promedio[$clave] = $conDato->isEmpty() ? null : round($conDato->avg($clave), 2);
            // Con una sola sede (o todas iguales) no hay mejor ni peor
            if ($conDato->count() < 2 || $conDato->min($clave) == $conDato->max($clave)) {
                $mejor[$clave] = $peor[$clave] = null;

                continue;
            }
            $orden = $conDato->sortBy($clave);
            [$bajo, $alto] = [$orden->first()['id'], $orden->last()['id']];
            $mejor[$clave] = $altoGana ? $alto : $bajo;
            $peor[$clave] = $altoGana ? $bajo : $alto;

            // Lo que se sale: el peor está muy lejos del promedio
            $p = $promedio[$clave];
            $malo = $conDato->firstWhere('id', $peor[$clave]);
            if ($p > 0 && ! $altoGana && $malo[$clave] >= $p * self::VECES) {
                $avisos[] = $malo['nombre'].': '.mb_strtolower($nombre).' '.self::veces($malo[$clave] / $p).' que el promedio';
            } elseif ($p > 0 && $altoGana && $malo[$clave] > 0 && $p >= $malo[$clave] * self::VECES) {
                $avisos[] = $malo['nombre'].': '.mb_strtolower($nombre).' '.self::veces($p / $malo[$clave], false).' que el promedio';
            }
        }

        // Puntos: 2 por cada rubro ganado, -1 por cada uno perdido (para ordenar la tabla)
        $filas = collect($filas)->map(function ($f) use ($mejor, $peor) {
            $f['ganados'] = collect($mejor)->filter(fn ($id) => $id === $f['id'])->count();
            $f['perdidos'] = collect($peor)->filter(fn ($id) => $id === $f['id'])->count();
            $f['puntos'] = $f['ganados'] * 2 - $f['perdidos'];

            return $f;
        })->sortByDesc(fn ($f) => [$f['puntos'], $f['ventas'] ?? 0])->values()->all();

        return ['sedes' => $filas, 'mejor' => $mejor, 'peor' => $peor, 'promedio' => $promedio, 'avisos' => $avisos];
    }

    /** "el doble", "el triple" o "2.4 veces más" */
    private static function veces(float $v, bool $mas = true): string
    {
        $v = round($v, 1);

        return match (true) {
            $mas && $v >= 1.8 && $v < 2.5 => 'el doble',
            $mas && $v >= 2.5 && $v < 3.5 => 'el triple',
            $mas => $v.' veces más',
            default => $v.' veces menos',
        };
    }

    /** @return array<string, ?float> */
    private static function valores(int $suc, string $ruc, string $periodo, string $desde, string $hasta): array
    {
        [$ini, $fin] = PanelDueno::limites($suc, $desde, $hasta);
        $t = PanelDueno::totales($suc, $ini, $fin);
        $ventas = $t->total;
        $fc = Rentabilidad::foodCost($suc, $desde, $hasta, 1)['total'];
        $merma = Schema::hasTable('mermas') ? (float) DB::table('mermas')->where('id_empresa_negocio', $suc)->where('estado', 'ACTIVA')
            ->whereBetween('fecha', [$desde, $hasta])->sum('costo') : 0.0;
        $laboral = CostoLaboral::costoMes($suc, $ruc, $periodo);
        $cocina = Schema::hasTable('cocina_items') ? TiemposCocina::datos($suc, $desde, $hasta)['promedio'] : null;
        $encuesta = Schema::hasTable('encuestas') ? DB::table('encuestas')->where('id_empresa_negocio', $suc)
            ->whereBetween('created_at', [$desde.' 00:00:00', $hasta.' 23:59:59'])
            ->selectRaw('COUNT(*) as n, AVG((comida + atencion + rapidez) / 3) as nota')->first() : null;
        // Anulaciones: comprobantes dados de baja más notas de crédito, sobre todos los emitidos del mes
        $emitidos = DB::table('cpe_cabecera')->where('id_empresa_negocio', $suc)->whereBetween('fecha_hora', [$ini, $fin])
            ->selectRaw("COUNT(*) as n, SUM(ccabaj IS NOT NULL OR tdocod = '07') as anulados")->first();

        return [
            'ventas' => $ventas > 0 ? $ventas : null,
            'tickets' => $t->tickets,
            'ticket' => $t->tickets > 0 ? $t->promedio : null,
            'food_cost' => $fc->costo > 0 ? $fc->food_cost : null,
            // Sin mermas anotadas no se compara: quien no las registra no es "el mejor"
            'merma' => $ventas > 0 && $merma > 0 ? round($merma / $ventas * 100, 2) : null,
            'merma_soles' => round($merma, 2),
            'laboral' => $laboral['costo'] > 0 ? CostoLaboral::porcentaje($laboral['costo'], $ventas) : null,
            'cocina' => $cocina,
            'encuesta' => $encuesta && (int) $encuesta->n > 0 ? round((float) $encuesta->nota, 2) : null,
            'encuestas' => (int) ($encuesta->n ?? 0),
            'anulaciones' => (int) ($emitidos->n ?? 0) > 0 ? round((int) $emitidos->anulados / (int) $emitidos->n * 100, 2) : null,
            'anulados' => (int) ($emitidos->anulados ?? 0),
        ];
    }
}

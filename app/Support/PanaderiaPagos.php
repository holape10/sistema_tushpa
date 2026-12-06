<?php

namespace App\Support;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pago a panaderos. Cada panadero cobra a su manera: por bolsa, por ciento de panes, por turno, por día trabajado
 * o un sueldo fijo semanal o mensual. Lo que trabajó sale de las producciones donde se le marcó; se suman los bonos
 * y se restan adelantos y descuentos. El pago (y el adelanto) se registra como gasto: si es en efectivo sale de la caja.
 */
class PanaderiaPagos
{
    /** forma => [nombre, cómo se lee la tarifa] */
    public const FORMAS = [
        'BOLSA' => ['Por bolsa', 'por bolsa'],
        'CIENTO' => ['Por ciento de panes', 'por cada 100 panes'],
        'TURNO' => ['Por turno', 'por turno'],
        'DIA' => ['Por día', 'por día trabajado'],
        'SEMANA' => ['Sueldo semanal', 'a la semana'],
        'MES' => ['Sueldo mensual', 'al mes'],
    ];

    public const CARGOS = ['MAESTRO' => 'Maestro panadero', 'AYUDANTE' => 'Ayudante', 'HORNERO' => 'Hornero', 'PASTELERO' => 'Pastelero', 'REPARTIDOR' => 'Repartidor', 'OTRO' => 'Otro'];

    public const MOVIMIENTOS = ['ADELANTO' => 'Adelanto', 'BONO' => 'Bono', 'DESCUENTO' => 'Descuento'];

    /**
     * Lo que se le debe a un panadero entre dos fechas (solo lo que aún no se le pagó).
     *
     * @return array{bolsas: float, panes: float, turnos: int, dias: int, ganado: float, bonos: float, adelantos: float, descuentos: float, total: float, producciones: array<int, int>, movimientos: array<int, int>, detalle: string}
     */
    public static function calcular(object $panadero, string $desde, string $hasta): array
    {
        $trabajo = DB::table('pan_produccion_panaderos as pp')->join('pan_producciones as p', 'p.id', '=', 'pp.produccion_id')
            ->where('pp.panadero_id', $panadero->id)->whereNull('pp.pago_id')->where('p.estado', 'ACTIVA')
            ->whereBetween('p.fecha', [$desde, $hasta])->get(['pp.id', 'p.fecha', 'p.turno', 'p.tandas', 'p.producido']);
        $movimientos = DB::table('pan_panadero_movimientos')->where('panadero_id', $panadero->id)->whereNull('pago_id')
            ->where('estado', 'ACTIVO')->where('fecha', '<=', $hasta)->get(['id', 'tipo', 'monto']);

        $tarifa = (float) $panadero->tarifa;
        $bolsas = (float) $trabajo->sum('tandas');
        $panes = (float) $trabajo->sum('producido');
        $turnos = $trabajo->map(fn ($t) => $t->fecha.$t->turno)->unique()->count();
        $dias = $trabajo->pluck('fecha')->unique()->count();
        $periodo = Carbon::parse($desde)->diffInDays(Carbon::parse($hasta)) + 1;
        [$ganado, $detalle] = match ($panadero->forma_pago) {
            'BOLSA' => [$bolsas * $tarifa, self::numero($bolsas).' bolsas × S/ '.number_format($tarifa, 2)],
            'CIENTO' => [$panes / 100 * $tarifa, self::numero($panes).' panes ÷ 100 × S/ '.number_format($tarifa, 2)],
            'TURNO' => [$turnos * $tarifa, $turnos.' turnos × S/ '.number_format($tarifa, 2)],
            'DIA' => [$dias * $tarifa, $dias.' días × S/ '.number_format($tarifa, 2)],
            'SEMANA' => [$tarifa * $periodo / 7, $periodo.' días de S/ '.number_format($tarifa, 2).' a la semana'],
            'MES' => [$tarifa * $periodo / 30, $periodo.' días de S/ '.number_format($tarifa, 2).' al mes'],
            default => [0, ''],
        };
        $ganado = round($ganado, 2);
        $bonos = round((float) $movimientos->where('tipo', 'BONO')->sum('monto'), 2);
        $adelantos = round((float) $movimientos->where('tipo', 'ADELANTO')->sum('monto'), 2);
        $descuentos = round((float) $movimientos->where('tipo', 'DESCUENTO')->sum('monto'), 2);

        return [
            'bolsas' => $bolsas, 'panes' => $panes, 'turnos' => $turnos, 'dias' => $dias,
            'ganado' => $ganado, 'bonos' => $bonos, 'adelantos' => $adelantos, 'descuentos' => $descuentos,
            'total' => round($ganado + $bonos - $adelantos - $descuentos, 2),
            'producciones' => $trabajo->pluck('id')->all(), 'movimientos' => $movimientos->pluck('id')->all(), 'detalle' => $detalle,
        ];
    }

    /** Desde cuándo se le debe: el día siguiente a su último pago, o su primera producción sin pagar */
    public static function desdeSugerido(object $panadero): string
    {
        $ultimo = DB::table('pan_pagos')->where('panadero_id', $panadero->id)->where('estado', 'ACTIVO')->max('hasta');
        if ($ultimo) {
            return Carbon::parse($ultimo)->addDay()->toDateString();
        }
        $primera = DB::table('pan_produccion_panaderos as pp')->join('pan_producciones as p', 'p.id', '=', 'pp.produccion_id')
            ->where('pp.panadero_id', $panadero->id)->whereNull('pp.pago_id')->where('p.estado', 'ACTIVA')->min('p.fecha');

        return $primera ?: Carbon::parse($panadero->created_at ?? now())->toDateString();
    }

    /** Paga lo calculado: guarda el pago, lo marca en las producciones y movimientos, y lo registra como gasto */
    public static function pagar(User $user, object $panadero, string $desde, string $hasta, int $medio): array
    {
        return DB::transaction(function () use ($user, $panadero, $desde, $hasta, $medio) {
            DB::table('pan_panaderos')->where('id', $panadero->id)->lockForUpdate()->first();
            if (in_array($panadero->forma_pago, ['SEMANA', 'MES'], true) && DB::table('pan_pagos')->where('panadero_id', $panadero->id)
                ->where('estado', 'ACTIVO')->where('desde', '<=', $hasta)->where('hasta', '>=', $desde)->exists()) {
                throw new \RuntimeException('Ya hay un pago de esas fechas.');
            }
            $c = self::calcular($panadero, $desde, $hasta);
            if ($c['ganado'] <= 0 && $c['bonos'] <= 0) {
                throw new \RuntimeException('No hay nada que pagar en esas fechas.');
            }
            if ($c['total'] < 0) {
                throw new \RuntimeException('Los adelantos y descuentos pasan lo ganado.');
            }
            $gasto = $c['total'] > 0 ? self::gasto($user, 'PAGO '.$panadero->nombre.' DEL '.Carbon::parse($desde)->format('d/m').' AL '.Carbon::parse($hasta)->format('d/m'), $c['total'], $medio) : null;
            $id = DB::table('pan_pagos')->insertGetId([
                'panadero_id' => $panadero->id, 'desde' => $desde, 'hasta' => $hasta, 'ganado' => $c['ganado'], 'bonos' => $c['bonos'],
                'adelantos' => $c['adelantos'], 'descuentos' => $c['descuentos'], 'total' => $c['total'], 'detalle' => $c['detalle'],
                'id_med_pag' => $medio, 'gasto_id' => $gasto['id'] ?? null, 'fecha' => now()->toDateString(), 'estado' => 'ACTIVO',
                'IdUsuario' => $user->IdUsuario, 'id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pan_produccion_panaderos')->whereIn('id', $c['producciones'])->update(['pago_id' => $id]);
            DB::table('pan_panadero_movimientos')->whereIn('id', $c['movimientos'])->update(['pago_id' => $id]);

            return ['id' => $id, 'aviso' => $gasto['aviso'] ?? null];
        });
    }

    /** Anula el pago: lo trabajado y los movimientos vuelven a quedar pendientes y el gasto se anula (y su salida de caja) */
    public static function anularPago(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $pago = DB::table('pan_pagos')->where('id', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
            if (! $pago || $pago->estado !== 'ACTIVO') {
                throw new \RuntimeException('Ese pago ya fue anulado.');
            }
            DB::table('pan_produccion_panaderos')->where('pago_id', $id)->update(['pago_id' => null]);
            DB::table('pan_panadero_movimientos')->where('pago_id', $id)->update(['pago_id' => null]);
            DB::table('pan_pagos')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
            self::anularGasto($user, $pago->gasto_id);
        });
    }

    /** Adelanto, bono o descuento. El adelanto es plata que sale: se registra como gasto */
    public static function movimiento(User $user, object $panadero, array $d): int
    {
        return DB::transaction(function () use ($user, $panadero, $d) {
            $gasto = $d['tipo'] === 'ADELANTO' ? self::gasto($user, 'ADELANTO '.$panadero->nombre, (float) $d['monto'], (int) $d['id_med_pag']) : null;

            return DB::table('pan_panadero_movimientos')->insertGetId([
                'panadero_id' => $panadero->id, 'fecha' => $d['fecha'], 'tipo' => $d['tipo'], 'monto' => round((float) $d['monto'], 2),
                'nota' => $d['nota'] ?? null, 'gasto_id' => $gasto['id'] ?? null, 'estado' => 'ACTIVO', 'IdUsuario' => $user->IdUsuario,
                'id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public static function anularMovimiento(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $m = DB::table('pan_panadero_movimientos')->where('id', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
            if (! $m || $m->estado !== 'ACTIVO') {
                throw new \RuntimeException('Ya fue anulado.');
            }
            if ($m->pago_id) {
                throw new \RuntimeException('Ya entró en un pago: anula primero el pago.');
            }
            DB::table('pan_panadero_movimientos')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
            self::anularGasto($user, $m->gasto_id);
        });
    }

    /** @return array{id: int, aviso: ?string} */
    private static function gasto(User $user, string $descripcion, float $monto, int $medio): array
    {
        $ruc = (string) $user->IdEmpresa;
        Gastos::categorias($ruc);
        $categoria = DB::table('gasto_categorias')->where('IdEmpresa', $ruc)->where('nombre', 'PAGO A PANADEROS')->value('id')
            ?? DB::table('gasto_categorias')->insertGetId(['IdEmpresa' => $ruc, 'nombre' => 'PAGO A PANADEROS', 'cuenta_contable' => '621', 'color' => '#b45309',
                'created_at' => now(), 'updated_at' => now()]);
        $id = Gastos::guardar($user, ['fecha' => now()->toDateString(), 'tdocod' => '00', 'categoria_id' => $categoria, 'descripcion' => mb_substr($descripcion, 0, 255),
            'no_gravado' => round($monto, 2), 'credito_fiscal' => false, 'forma_pago' => 'CONTADO', 'id_med_pag' => $medio], null, 'PANADERIA');

        return ['id' => $id, 'aviso' => Gastos::sincronizarCaja($user, $id)];
    }

    private static function anularGasto(User $user, ?int $gastoId): void
    {
        if ($gastoId) {
            DB::table('gastos')->where('id', $gastoId)->where('IdEmpresa', $user->IdEmpresa)->update(['estado' => 'Anulado', 'updated_at' => now()]);
            Gastos::sincronizarCaja($user, $gastoId);
        }
    }

    public static function numero(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.');
    }
}

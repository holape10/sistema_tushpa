<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que los trabajadores consumen al crédito en el negocio y se les descuenta de su pago.
 *
 * El trabajador es un cliente más, con su DNI: se le vende al CRÉDITO en cualquier caja (mesas, punto de venta…) y su
 * límite es el del cliente, así que lo controla Creditos. Al pagarle, lo pendiente se descuenta a mano o con la planilla:
 * sus cuentas por cobrar quedan pagadas, de la más antigua a la más nueva, sin mover caja ni bancos (no entra dinero).
 */
class ConsumoTrabajadores
{
    public static function disponible(): bool
    {
        return Schema::hasTable('descuentos_trabajador') && Schema::hasColumn('cuentas_cobrar_detalle', 'descuento_trab_id') && Creditos::disponible();
    }

    /** ¿La planilla ya tiene su columna de consumos? */
    public static function enPlanilla(): bool
    {
        return self::disponible() && Schema::hasColumn('planilla_detalle', 'consumos');
    }

    /** ¿Ese documento es de un trabajador activo de la empresa? */
    public static function esTrabajador(string $ruc, string $documento): bool
    {
        return $documento !== '' && DB::table('empleado as e')->join('empresa_negocios as n', 'n.id_empresa_negocio', '=', 'e.id_empresa_negocio')
            ->where('n.IdEmpresa', $ruc)->where('e.emp_num_doc', $documento)->where(fn ($w) => $w->whereNull('e.est_cod')->orWhere('e.est_cod', '!=', '0'))
            ->exists();
    }

    /** Su límite: null = sin límite, 0 = sin crédito */
    public static function limite(string $ruc, ?string $documento): ?float
    {
        if (! $documento || ! Creditos::disponible()) {
            return null;
        }
        $limite = DB::table('cliente')->where('rucemp', $ruc)->where('clinum', $documento)->value('limite_credito');

        return $limite === null ? null : (float) $limite;
    }

    /** Guarda su límite (null = sin límite, 0 = sin crédito). Si todavía no es cliente, se crea: así la caja lo encuentra por su nombre */
    public static function guardarLimite(string $ruc, string $documento, string $tdicod, string $nombre, ?string $celular, ?float $limite): void
    {
        $limite = $limite === null ? null : round(max(0, $limite), 2);
        $cliente = DB::table('cliente')->where('rucemp', $ruc)->where('clinum', $documento);
        if ($cliente->exists()) {
            $cliente->update(['limite_credito' => $limite]);
        } elseif ($limite !== null) {
            DB::table('cliente')->insert(['rucemp' => $ruc, 'clinum' => $documento, 'tdicod' => $tdicod, 'clinom' => $nombre, 'clidir' => '--',
                'telefono' => $celular, 'cliest' => 'Activo', 'limite_credito' => $limite]);
        }
    }

    /** Sus cuentas por cobrar abiertas en todas las sucursales, de la más antigua a la más nueva */
    private static function abiertas(string $ruc, string $documento, ?string $hasta = null): Builder
    {
        return DB::table('cuentas_cobrar as cc')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('c.IdEmpresa', $ruc)->where('c.ccandi', $documento)->whereIn('cc.estado_cob', ['PENDIENTE', 'PARCIAL'])->where('cc.saldo', '>', 0)
            ->when($hasta, fn ($q) => $q->where('c.ccafem', '<=', $hasta))->orderBy('c.ccafem')->orderBy('cc.cue_cob_id');
    }

    /** Lo que tiene por descontar de lo consumido hasta esa fecha */
    public static function pendiente(string $ruc, ?string $documento, ?string $hasta = null): float
    {
        return $documento ? round((float) self::abiertas($ruc, $documento, $hasta)->sum('cc.saldo'), 2) : 0.0;
    }

    /**
     * Los trabajadores con límite o con algo pendiente, primero los que más deben.
     *
     * @return Collection<int, object{emp_id: int, documento: string, nombre: string, limite: ?float, pendiente: float, deuda: float, disponible: ?float, ventas: int}>
     */
    public static function lista(string $ruc, string $hasta): Collection
    {
        $trabajadores = DB::table('empleado as e')->join('empresa_negocios as n', 'n.id_empresa_negocio', '=', 'e.id_empresa_negocio')
            ->where('n.IdEmpresa', $ruc)->whereNotNull('e.emp_num_doc')->whereNotIn('e.emp_num_doc', ['', '00000000'])->orderBy('e.emp_id')
            ->get(['e.emp_id', 'e.emp_num_doc', 'e.emp_nom', 'e.emp_ape_pat', 'e.emp_ape_mat'])->unique('emp_num_doc');
        $documentos = $trabajadores->pluck('emp_num_doc')->all();
        $limites = DB::table('cliente')->where('rucemp', $ruc)->whereIn('clinum', $documentos)->whereNotNull('limite_credito')->pluck('limite_credito', 'clinum');
        // Lo consumido hasta la fecha elegida y todo lo que debe: lo que le queda del límite es siempre lo de hoy
        $deudas = DB::table('cuentas_cobrar as cc')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('c.IdEmpresa', $ruc)->whereIn('c.ccandi', $documentos)->whereIn('cc.estado_cob', ['PENDIENTE', 'PARCIAL'])->where('cc.saldo', '>', 0)
            ->groupBy('c.ccandi')->selectRaw('c.ccandi as documento, SUM(cc.saldo) as total, SUM(CASE WHEN c.ccafem <= ? THEN cc.saldo ELSE 0 END) as hasta,
                SUM(CASE WHEN c.ccafem <= ? THEN 1 ELSE 0 END) as ventas', [$hasta, $hasta])
            ->get()->keyBy('documento');

        return $trabajadores->map(function ($e) use ($limites, $deudas) {
            $limite = isset($limites[$e->emp_num_doc]) ? (float) $limites[$e->emp_num_doc] : null;
            $d = $deudas[$e->emp_num_doc] ?? null;
            $deuda = round((float) ($d->total ?? 0), 2);

            return (object) [
                'emp_id' => (int) $e->emp_id, 'documento' => (string) $e->emp_num_doc, 'nombre' => self::nombre($e),
                'limite' => $limite, 'pendiente' => round((float) ($d->hasta ?? 0), 2), 'ventas' => (int) ($d->ventas ?? 0),
                'deuda' => $deuda, 'disponible' => $limite ? round(max(0, $limite - $deuda), 2) : null,
            ];
        })->filter(fn ($t) => $t->limite || $t->deuda > 0)->sortByDesc('pendiente')->values();
    }

    public static function nombre(object $empleado): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $empleado->emp_nom.' '.$empleado->emp_ape_pat.' '.$empleado->emp_ape_mat));
    }

    /** El trabajador, solo si es de esta empresa */
    public static function trabajador(string $ruc, int $empId): ?object
    {
        return DB::table('empleado as e')->join('empresa_negocios as n', 'n.id_empresa_negocio', '=', 'e.id_empresa_negocio')
            ->where('e.emp_id', $empId)->where('n.IdEmpresa', $ruc)->first(['e.emp_id', 'e.emp_num_doc', 'e.emp_nom', 'e.emp_ape_pat', 'e.emp_ape_mat']);
    }

    /** @return Collection<int, object> lo que consumió y falta descontar: cada venta con sus productos */
    public static function detalle(string $ruc, string $documento, ?string $hasta = null): Collection
    {
        $ventas = self::abiertas($ruc, $documento, $hasta)->leftJoin('empresa_negocios as n', 'n.id_empresa_negocio', '=', 'c.id_empresa_negocio')
            ->get(['c.IdCpe_cabecera as id', 'c.ccafem as fecha', 'c.serdoc', 'c.numdoc', 'cc.total', 'cc.saldo', 'n.nombre_comercial as sucursal']);
        $productos = DB::table('cpe_detalle')->whereIn('IdCpe_cabecera', $ventas->pluck('id'))->get(['IdCpe_cabecera', 'cdedes', 'cdecan'])->groupBy('IdCpe_cabecera');

        return $ventas->each(fn ($v) => $v->productos = ($productos[$v->id] ?? collect())
            ->map(fn ($p) => rtrim(rtrim(number_format((float) $p->cdecan, 2, '.', ''), '0'), '.').' '.$p->cdedes)->implode(', '));
    }

    /** @return Collection<int, object> los últimos descuentos hechos */
    public static function descuentos(string $ruc): Collection
    {
        return DB::table('descuentos_trabajador as d')->leftJoin('empleado as e', 'e.emp_id', '=', 'd.emp_id')->leftJoin('planillas as p', 'p.id', '=', 'd.planilla_id')
            ->where('d.IdEmpresa', $ruc)->orderByDesc('d.id')->limit(50)
            ->get(['d.id', 'd.fecha', 'd.monto', 'd.estado', 'd.planilla_id', 'd.documento', 'e.emp_nom', 'e.emp_ape_pat', 'e.emp_ape_mat', 'p.periodo']);
    }

    /**
     * Descuenta de su pago: cancela sus cuentas, primero las más antiguas (la última puede quedar a medias).
     *
     * @param  ?string  $hasta  solo lo consumido hasta esa fecha
     *
     * @throws \RuntimeException
     */
    public static function descontar(User $user, string $ruc, int $empId, float $monto, string $fecha, ?string $hasta = null, ?int $planillaId = null): int
    {
        return DB::transaction(function () use ($user, $ruc, $empId, $monto, $fecha, $hasta, $planillaId) {
            $e = self::trabajador($ruc, $empId);
            $monto = round($monto, 2);
            if (! $e || ! $e->emp_num_doc || $monto <= 0) {
                throw new \RuntimeException('Revisa el trabajador y el monto a descontar.');
            }
            $cuentas = self::abiertas($ruc, (string) $e->emp_num_doc, $hasta)->lockForUpdate()->get(['cc.cue_cob_id', 'cc.abono', 'cc.saldo']);
            $debe = round((float) $cuentas->sum('saldo'), 2);
            if ($monto > $debe + 0.001) {
                throw new \RuntimeException(self::nombre($e).' tiene S/ '.number_format($debe, 2).' por descontar, no S/ '.number_format($monto, 2).'.');
            }

            $id = DB::table('descuentos_trabajador')->insertGetId(['IdEmpresa' => $ruc, 'emp_id' => $empId, 'documento' => $e->emp_num_doc, 'fecha' => $fecha,
                'monto' => $monto, 'planilla_id' => $planillaId, 'IdUsuario' => $user->IdUsuario, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($cuentas as $c) {
                if ($monto <= 0) {
                    break;
                }
                $toma = min($monto, round((float) $c->saldo, 2));
                $monto = round($monto - $toma, 2);
                $abono = round((float) $c->abono + $toma, 2);
                $saldo = round((float) $c->saldo - $toma, 2);
                $detalle = DB::table('cuentas_cobrar_detalle')->insertGetId([
                    'cue_cob_id' => $c->cue_cob_id, 'fec_dep' => $fecha, 'abono' => $toma, 'saldo_detalle' => $saldo, 'comentario' => 'DESCONTADO DE SU PAGO',
                    'est_cue_cob_det' => 'REGISTRADO', 'IdUsuario' => $user->IdUsuario, 'fec_reg' => now(), 'descuento_trab_id' => $id,
                ]);
                DB::table('cuentas_cobrar_detalle')->where('cue_cob_det_id', $detalle)->update(['numero_recibo' => 'RC-'.str_pad((string) $detalle, 6, '0', STR_PAD_LEFT)]);
                DB::table('cuentas_cobrar')->where('cue_cob_id', $c->cue_cob_id)->update(['abono' => $abono, 'saldo' => $saldo,
                    'estado_cob' => Cuentas::estado($abono, $saldo), 'fec_pago' => $fecha, 'updated_at' => now()]);
            }

            return $id;
        });
    }

    /**
     * Anula un descuento hecho a mano: lo consumido vuelve a quedar pendiente (el de una planilla se deshace al reabrirla).
     *
     * @throws \RuntimeException
     */
    public static function anular(User $user, string $ruc, int $id): object
    {
        return DB::transaction(function () use ($user, $ruc, $id) {
            $d = DB::table('descuentos_trabajador')->where('id', $id)->where('IdEmpresa', $ruc)->lockForUpdate()->first();
            if (! $d || $d->estado !== 'REGISTRADO') {
                throw new \RuntimeException('Ese descuento no existe o ya estaba anulado.');
            }
            if ($d->planilla_id) {
                throw new \RuntimeException('Ese descuento es de una planilla: reábrela para corregirlo.');
            }
            self::devolver($user, $d);

            return $d;
        });
    }

    public static function anularDePlanilla(User $user, int $planillaId): void
    {
        if (! self::disponible()) {
            return;
        }
        foreach (DB::table('descuentos_trabajador')->where('planilla_id', $planillaId)->where('estado', 'REGISTRADO')->lockForUpdate()->get() as $d) {
            self::devolver($user, $d);
        }
    }

    private static function devolver(User $user, object $d): void
    {
        foreach (DB::table('cuentas_cobrar_detalle')->where('descuento_trab_id', $d->id)->where('est_cue_cob_det', 'REGISTRADO')->get() as $pago) {
            $c = DB::table('cuentas_cobrar')->where('cue_cob_id', $pago->cue_cob_id)->lockForUpdate()->first();
            $abono = round((float) $c->abono - (float) $pago->abono, 2);
            $saldo = round((float) $c->saldo + (float) $pago->abono, 2);
            DB::table('cuentas_cobrar')->where('cue_cob_id', $c->cue_cob_id)->update(['abono' => $abono, 'saldo' => $saldo,
                'estado_cob' => Cuentas::estado($abono, $saldo), 'updated_at' => now()]);
            DB::table('cuentas_cobrar_detalle')->where('cue_cob_det_id', $pago->cue_cob_det_id)->update(['est_cue_cob_det' => 'ANULADO',
                'IdUsuario_anula' => $user->IdUsuario, 'motivo_anula' => 'SE ANULÓ EL DESCUENTO DE SU PAGO']);
        }
        DB::table('descuentos_trabajador')->where('id', $d->id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
    }

    /**
     * Lo descontado por planilla de ventas con factura o boleta: son las que la contabilidad tiene en clientes por cobrar
     * (la nota de venta no se contabiliza).
     */
    public static function contabilizado(int $planillaId): float
    {
        return round((float) DB::table('cuentas_cobrar_detalle as d')->join('descuentos_trabajador as t', 't.id', '=', 'd.descuento_trab_id')
            ->join('cuentas_cobrar as cc', 'cc.cue_cob_id', '=', 'd.cue_cob_id')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('t.planilla_id', $planillaId)->where('d.est_cue_cob_det', 'REGISTRADO')->whereIn('c.tdocod', ['01', '03'])->sum('d.abono'), 2);
    }

    /** Para los reportes de dinero cobrado: el descuento a un trabajador cancela la deuda, pero no es plata que entró */
    public static function soloDinero(Builder $cobros, string $alias): Builder
    {
        return $cobros->when(Schema::hasColumn('cuentas_cobrar_detalle', 'descuento_trab_id'), fn ($q) => $q->whereNull($alias.'.descuento_trab_id'));
    }
}

<?php

namespace App\Support\Contabilidad;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Asientos contables del SIRE, como los registra el sistema contable (tablas asiento, voucher y asiento5):
 *  - Compras (cabecera = almaingr): cada compra con el mismo CODMOV del almaingr en sus asientos de
 *      13 provisión: gasto o compra (D, con su centro de costo) + IGV 40111 (D) / proveedor (H)
 *      09 o 11 cancelación (solo al contado): proveedor (D) / caja (09, en efectivo) o banco (11)
 *      99 destino: 9x del centro de costo (D) / 79 (H); o 20 (D) / 61 (H) si es compra de mercadería (60)
 *  - Ventas (cabecera = voucher, detalle = asiento5): un voucher por mes para la provisión (12, CODMOV = MMAAAA) y otro
 *    para la cobranza (08, CODMOV = CO + MMAAAA); en cada uno, las líneas de cada comprobante
 *      12 provisión: cliente (D) / venta (H) + IGV 40111 (H)
 *      08 cobranza (solo al contado): caja o banco (D) / cliente (H)
 * Las notas de crédito van al revés. Los importes en soles; en dólares también el monto en dólares y su tipo de cambio.
 * Las cuentas se revisan con el plan contable de la empresa (el importado del sistema contable).
 */
class SireAsientos
{
    public const CTA_IGV = '40111';

    public const DIARIOS = ['13' => 'Provisión', '09' => 'Caja (pago)', '11' => 'Banco (pago)', '99' => 'Destino',
        '12' => 'Provisión', '08' => 'Cobranza'];

    /** @var array<string, array<string, string>> plan contable por empresa (una vez por petición) */
    private static array $planes = [];

    /** @return array<string, string> cuenta => nombre (las de movimiento) */
    public static function plan(string $ruc): array
    {
        return self::$planes[$ruc] ??= CuentasCompras::plan($ruc);
    }

    /** ¿La empresa tiene su propio plan contable? Sin él las cuentas no se revisan (solo hay el PCGE de referencia) */
    private static function tienePlan(string $ruc): bool
    {
        static $hay = [];

        return $hay[$ruc] ??= Schema::hasTable('conta_plan') && DB::table('conta_plan')->where('IdEmpresa', $ruc)->exists();
    }

    /** La cuenta preferida si está en el plan; si no, la primera de movimiento que empieza igual */
    private static function cuenta(string $ruc, string $preferida): string
    {
        $plan = self::plan($ruc);
        if (isset($plan[$preferida])) {
            return $preferida;
        }
        foreach (array_keys($plan) as $c) {
            if (str_starts_with((string) $c, $preferida)) {
                return (string) $c;
            }
        }

        return $preferida;
    }

    private static function nombre(string $ruc, string $cuenta): string
    {
        $plan = self::plan($ruc);
        if (isset($plan[$cuenta])) {
            return (string) $plan[$cuenta];
        }
        for ($n = strlen($cuenta) - 1; $n >= 2; $n--) {
            if (isset(Pcge::CUENTAS[substr($cuenta, 0, $n)])) {
                return (string) Pcge::CUENTAS[substr($cuenta, 0, $n)];
            }
        }

        return '';
    }

    /** Monto del comprobante en soles (en dólares, por su tipo de cambio) */
    private static function soles(array $c, float $monto): float
    {
        return round($monto * (($c['moneda'] ?? 'PEN') === 'USD' ? (float) $c['tc'] : 1), 2);
    }

    /**
     * Las líneas de una compra (sin CODMOV ni correlativo, que se ponen al descargar) y lo que le falta.
     *
     * @return array{lineas: list<array<string, mixed>>, errores: list<string>}
     */
    public static function compra(string $ruc, array $c): array
    {
        $m = array_map(fn ($v) => abs((float) $v), $c['montos']);
        $nota = in_array($c['tipo'], SireAuditoria::NOTAS_CREDITO, true);
        $total = (float) $m['total'];
        // Crédito fiscal: el IGV de las adquisiciones para operaciones gravadas (el de las no gravadas es costo)
        $igv = round((float) ($m['igv_dg'] ?? 0) + (float) ($m['igv_dgng'] ?? 0), 2);
        $cargo = round($total - $igv, 2);
        $cuentaCargo = trim((string) $c['ctacargo']);
        $cuentaAbono = trim((string) $c['ctaabono']);
        $contado = ($c['fpago'] ?? '01') === '01';
        $medio = ($c['mpago'] ?? null) ?: '08';
        $comun = ['femis' => $c['fecha'], 'mpago' => $c['fpago'] ?? '01'];

        $lineas = [];
        $poner = function (string $tcomp, string $cta, string $signo, float $monto, array $extra = []) use (&$lineas, $c, $nota, $comun) {
            if (round($monto, 2) == 0) {
                return;
            }
            // Nota de crédito: todo al revés
            $signo = $nota ? ($signo === '1' ? '2' : '1') : $signo;
            $lineas[] = $extra + $comun + ['tcomp' => $tcomp, 'cta' => $cta, 'signo' => $signo, 'importe' => self::soles($c, $monto),
                'dolar' => ($c['moneda'] ?? 'PEN') === 'USD' ? round($monto, 2) : 0.0];
        };

        $centro = CuentasCompras::requiereCentro($cuentaCargo) && is_numeric($c['ccosto'] ?? null) ? (int) $c['ccosto'] : null;
        $poner('13', $cuentaCargo, '1', $cargo, $centro ? ['ccosto' => $centro] : []);
        $poner('13', self::cuenta($ruc, self::CTA_IGV), '1', $igv);
        $poner('13', $cuentaAbono, '2', $total);
        self::cuadrar($lineas, '13', self::soles($c, $total));

        if ($contado) {
            $tcomp = in_array($medio, SireDbf::EFECTIVO, true) ? '09' : '11';
            $pago = ['femis' => ($c['fepago'] ?? null) ?: $c['fecha'], 'mpago' => $medio, 'cheque' => (string) ($c['ncheque'] ?? '')];
            $poner($tcomp, $cuentaAbono, '1', $total, $pago);
            $poner($tcomp, trim((string) ($c['ctacance'] ?? '')) ?: self::cuenta($ruc, SireDbf::CTA_EFECTIVO), '2', $total, $pago);
        }

        // Destino (diario 99) en pausa: el asiento de compras ya no lo genera (lo hace el sistema contable del cliente).
        // Para volver a darlo, quitar este comentario: la mercadería a su almacén; el gasto a la 9x de su centro de costo
        // if (str_starts_with($cuentaCargo, '60')) {
        //     $poner('99', self::cuenta($ruc, '201'), '1', $cargo);
        //     $poner('99', self::cuenta($ruc, '611'), '2', $cargo);
        // } elseif ($centro) {
        //     $poner('99', self::cuenta($ruc, $centro.'101'), '1', $cargo);
        //     $poner('99', self::cuenta($ruc, '79101'), '2', $cargo);
        // }

        $errores = [];
        if ($cuentaCargo === '' || $cuentaAbono === '') {
            $errores[] = 'Falta la Cta. cargo o la Cta. abono.';
        }
        if (CuentasCompras::requiereCentro($cuentaCargo) && ! $centro) {
            $errores[] = 'Falta el centro de costo (para su destino).';
        }

        return ['lineas' => $lineas, 'errores' => [...$errores, ...self::revisar($ruc, $lineas)]];
    }

    /**
     * Las líneas de una venta: su provisión (12) y, al contado, su cobranza (08).
     *
     * @return array{lineas: list<array<string, mixed>>, errores: list<string>}
     */
    public static function venta(string $ruc, array $c): array
    {
        if (! empty($c['anulado'])) {
            return ['lineas' => [], 'errores' => []];
        }
        $m = array_map(fn ($v) => abs((float) $v), $c['montos']);
        $nota = in_array($c['tipo'], SireAuditoria::NOTAS_CREDITO, true);
        $total = (float) $m['total'];
        $igv = round((float) ($m['igv'] ?? 0), 2);
        $cliente = trim((string) $c['ctacargo']);
        $venta = trim((string) $c['ctaabono']);
        $contado = ($c['fpago'] ?? '01') === '01';
        $comun = ['femis' => $c['fecha'], 'mpago' => $c['fpago'] ?? '01'];

        $lineas = [];
        $poner = function (string $tcomp, string $cta, string $signo, float $monto, array $extra = []) use (&$lineas, $c, $nota, $comun) {
            if (round($monto, 2) == 0) {
                return;
            }
            $signo = $nota ? ($signo === '1' ? '2' : '1') : $signo;
            $lineas[] = $extra + $comun + ['tcomp' => $tcomp, 'cta' => $cta, 'signo' => $signo, 'importe' => self::soles($c, $monto),
                'dolar' => ($c['moneda'] ?? 'PEN') === 'USD' ? round($monto, 2) : 0.0];
        };
        $poner('12', $cliente, '1', $total);
        $poner('12', $venta, '2', round($total - $igv, 2));
        $poner('12', self::cuenta($ruc, self::CTA_IGV), '2', $igv);
        self::cuadrar($lineas, '12', self::soles($c, $total));
        if ($contado) {
            $cobro = ['femis' => ($c['fepago'] ?? null) ?: $c['fecha'], 'mpago' => ($c['mpago'] ?? null) ?: '08', 'cheque' => (string) ($c['ncheque'] ?? '')];
            $poner('08', trim((string) ($c['ctacance'] ?? '')) ?: self::cuenta($ruc, SireDbf::CTA_EFECTIVO), '1', $total, $cobro);
            $poner('08', $cliente, '2', $total, $cobro);
        }

        $errores = $cliente === '' || $venta === '' ? ['Falta la Cta. cargo o la Cta. abono.'] : [];

        return ['lineas' => $lineas, 'errores' => [...$errores, ...self::revisar($ruc, $lineas)]];
    }

    /** En dólares, al pasar a soles cada parte puede diferir del total por un céntimo: se ajusta la parte más grande */
    private static function cuadrar(array &$lineas, string $tcomp, float $total): void
    {
        $debe = $haber = 0.0;
        $mayor = null;
        foreach ($lineas as $i => $l) {
            if ($l['tcomp'] !== $tcomp) {
                continue;
            }
            $l['signo'] === '1' ? $debe += $l['importe'] : $haber += $l['importe'];
            if ($mayor === null || $l['importe'] > $lineas[$mayor]['importe']) {
                $mayor = $i;
            }
        }
        $dif = round($debe - $haber, 2);
        if ($mayor !== null && $dif != 0 && abs($dif) <= 0.05) {
            $lineas[$mayor]['importe'] = round($lineas[$mayor]['importe'] + ($lineas[$mayor]['signo'] === '1' ? -$dif : $dif), 2);
        }
    }

    /** @return list<string> cuentas que no están en el plan contable y asientos que no cuadran */
    private static function revisar(string $ruc, array $lineas): array
    {
        $errores = [];
        if (self::tienePlan($ruc)) {
            $plan = self::plan($ruc);
            $fuera = collect($lineas)->pluck('cta')->filter()->unique()->reject(fn ($c) => isset($plan[$c]))->values()->all();
            if ($fuera) {
                $errores[] = 'No están en el plan contable (o no son de movimiento): '.implode(', ', $fuera).'.';
            }
        }
        foreach (collect($lineas)->groupBy('tcomp') as $tcomp => $grupo) {
            $dif = round($grupo->where('signo', '1')->sum('importe') - $grupo->where('signo', '2')->sum('importe'), 2);
            if ($dif != 0) {
                $errores[] = "El asiento {$tcomp} no cuadra por S/ ".number_format(abs($dif), 2).'.';
            }
        }

        return $errores;
    }

    /**
     * Para la pantalla: cada línea con el nombre de su cuenta y el Debe o el Haber.
     *
     * @return array{lineas: list<array{tcomp: string, diario: string, cta: string, nombre: string, debe: float, haber: float, ccosto: ?int}>, errores: list<string>}
     */
    public static function paraPantalla(string $ruc, string $libro, array $c): array
    {
        $a = $libro === 'compras' ? self::compra($ruc, $c) : self::venta($ruc, $c);

        return ['errores' => $a['errores'], 'lineas' => array_map(fn ($l) => [
            'tcomp' => $l['tcomp'], 'diario' => self::DIARIOS[$l['tcomp']] ?? $l['tcomp'], 'cta' => $l['cta'], 'nombre' => self::nombre($ruc, $l['cta']),
            'debe' => $l['signo'] === '1' ? $l['importe'] : 0.0, 'haber' => $l['signo'] === '2' ? $l['importe'] : 0.0, 'ccosto' => $l['ccosto'] ?? null,
        ], $a['lineas'])];
    }

    /** Campos de cada línea que vienen del comprobante */
    private static function documento(array $c): array
    {
        return ['TDOC' => $c['tipo'], 'NSER' => $c['serie'], 'NDOC' => str_pad((string) $c['numero'], 12, '0', STR_PAD_LEFT), 'NITEM' => $c['ruc'],
            'DETAL' => $c['nombre'], 'TC' => ($c['moneda'] ?? 'PEN') === 'USD' ? (float) $c['tc'] : null, 'ORIGEN' => 'AU', 'ALMACEN' => '01'];
    }

    private static function fila(string $fcon, string $tcomp, int $ncomp, string $codmov, array $l, array $documento, ?string $nreg = null): array
    {
        return $documento + [
            'FCON' => $fcon, 'TCOMP' => $tcomp, 'NCOMP' => $ncomp, 'CODMOV' => $codmov, 'CTA' => $l['cta'], 'SIGNO' => $l['signo'],
            'IMPORTE' => $l['importe'], 'CCOSTO' => $l['ccosto'] ?? null, 'NREG' => $nreg, 'FEMIS' => $l['femis'],
            'DOLAR' => $l['dolar'] ?: null, 'CHEQUE' => ($l['cheque'] ?? '') ?: null, 'MPAGO' => $l['mpago'],
        ];
    }

    /** ¿Algún comprobante que se lleva tiene el asiento incompleto? (no se descarga hasta corregirlo) */
    public static function conErrores(string $ruc, string $libro, array $comprobantes): int
    {
        return collect($comprobantes)->reject(fn ($c) => $c['excluido'])
            ->filter(fn ($c) => ($libro === 'compras' ? self::compra($ruc, $c) : self::venta($ruc, $c))['errores'] !== [])->count();
    }

    /** Compras → asiento.dbf: las líneas de cada compra con el CODMOV y el NORDEN que tiene en el almaingr */
    public static function asientoCompras(string $ruc, string $periodo, array $comprobantes): string
    {
        $fcon = substr($periodo, 4, 2).substr($periodo, 0, 4);
        $filas = [];
        $n = 0;
        foreach ($comprobantes as $c) {
            if ($c['excluido']) {
                continue;
            }
            $n++;
            $documento = self::documento($c);
            foreach (self::compra($ruc, $c)['lineas'] as $l) {
                $filas[] = self::fila($fcon, $l['tcomp'], $n, SireDbf::codmovCompra($periodo, $n), $l, $documento, SireDbf::nordenCompra($periodo, $n));
            }
        }

        return (new Dbf(resource_path('dbf/asiento.dbf')))->generar($filas);
    }

    /**
     * Ventas → voucher.dbf (con su voucher.fpt) y asiento5.dbf: un voucher para la provisión del mes y otro para la cobranza.
     *
     * @return array{voucher: string, fpt: string, asiento5: string}
     */
    public static function ventas(string $ruc, string $periodo, array $comprobantes): array
    {
        $mesAnio = substr($periodo, 4, 2).substr($periodo, 0, 4);
        $codigos = ['12' => $mesAnio, '08' => 'CO'.$mesAnio];
        $filas = [];
        foreach ($comprobantes as $c) {
            if ($c['excluido']) {
                continue;
            }
            $documento = self::documento($c);
            foreach (self::venta($ruc, $c)['lineas'] as $l) {
                $filas[] = self::fila($mesAnio, $l['tcomp'], 1, $codigos[$l['tcomp']], $l, $documento);
            }
        }

        $fin = date('Y-m-t', strtotime(substr($periodo, 0, 4).'-'.substr($periodo, 4, 2).'-01'));
        $glosas = ['12' => 'VENTAS DEL MES '.substr($periodo, 4, 2).'/'.substr($periodo, 0, 4), '08' => 'COBRANZAS DEL MES '.substr($periodo, 4, 2).'/'.substr($periodo, 0, 4)];
        $vouchers = [];
        foreach ($codigos as $tcomp => $codmov) {
            $suyas = collect($filas)->where('TCOMP', $tcomp);
            if ($suyas->isEmpty()) {
                continue;
            }
            $debe = round($suyas->where('SIGNO', '1')->sum('IMPORTE'), 2);
            $haber = round($suyas->where('SIGNO', '2')->sum('IMPORTE'), 2);
            $vouchers[] = ['TCOMP' => (string) $tcomp, 'NCOMP' => '0001', 'NORDEN' => $mesAnio, 'CODMOV' => $codmov, 'FECHADOC' => $fin,
                'SUMACTAS' => $suyas->sum(fn ($f) => (int) $f['CTA']), 'DEBE' => $debe, 'HABER' => $haber, 'DIFERENCIA' => round($debe - $haber, 2),
                'TC' => 0, 'MONEDA' => 'S/', 'ANULADA' => 0, 'FLAG' => 1, 'USUARIO' => 'SIRE', 'FCONTROL' => now()->format('Y-m-d H:i:s'),
                'WS' => 'SIRE', 'FLAGSTOCK' => 0, 'GLOSA' => $glosas[$tcomp]];
        }
        $voucher = new Dbf(resource_path('dbf/voucher.dbf'));

        return ['voucher' => $voucher->generar($vouchers), 'fpt' => (string) $voucher->fpt(),
            'asiento5' => (new Dbf(resource_path('dbf/asiento5.dbf')))->generar($filas)];
    }
}

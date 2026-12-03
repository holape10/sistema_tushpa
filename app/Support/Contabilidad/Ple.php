<?php

namespace App\Support\Contabilidad;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Libros electrónicos (PLE de SUNAT) desde la contabilidad del sistema: Libro Diario (5.1), el detalle del plan contable
 * que usa (5.3, va junto con el diario) y Libro Mayor (6.1). Un .txt por libro, con el nombre oficial, para subirlo al PLE.
 * Campos del 5.1 y 6.1 (los dos tienen la misma estructura): periodo, CUO, correlativo, cuenta, unidad de operación,
 * centro de costo, moneda, tipo y número de documento del emisor, tipo/serie/número de comprobante, fecha contable,
 * vencimiento, fecha de la operación, glosa, glosa referencial, debe, haber, dato estructurado y estado (1).
 */
class Ple
{
    public const LIBROS = ['050100' => 'Libro Diario', '050300' => 'Plan contable del Diario', '060100' => 'Libro Mayor'];

    /**
     * Los tres archivos del periodo: nombre oficial => contenido.
     *
     * @return array<string, string>
     */
    public static function archivos(string $ruc, string $periodo): array
    {
        $movimientos = self::movimientos($ruc, $periodo);
        $diario = self::lineas($movimientos, $periodo);
        $mayor = self::lineas($movimientos->sortBy([['cuenta', 'asc'], ['fecha', 'asc'], ['subdiario', 'asc'], ['numero', 'asc']])->values(), $periodo);
        $plan = self::plan($ruc, $periodo, $movimientos->pluck('cuenta')->unique());

        return [
            self::nombre($ruc, $periodo, '050100', (bool) $diario) => self::texto($diario),
            self::nombre($ruc, $periodo, '050300', (bool) $plan) => self::texto($plan),
            self::nombre($ruc, $periodo, '060100', (bool) $mayor) => self::texto($mayor),
        ];
    }

    /** LE + RUC + AAAAMM00 + libro + oportunidad 00 + con operaciones + con contenido + moneda (1 soles) + generado por el PLE (1) */
    public static function nombre(string $ruc, string $periodo, string $libro, bool $conDatos): string
    {
        return 'LE'.$ruc.$periodo.'00'.$libro.'00'.($conDatos ? '1' : '0').($conDatos ? '1' : '0').'11.txt';
    }

    /** @return Collection<int, object> cada línea de cada asiento del periodo, en orden */
    private static function movimientos(string $ruc, string $periodo): Collection
    {
        return DB::table('conta_asiento_detalle as d')->join('conta_asientos as a', 'a.id', '=', 'd.asiento_id')
            ->where('a.IdEmpresa', $ruc)->where('a.periodo', $periodo)
            ->orderBy('a.fecha')->orderBy('a.subdiario')->orderBy('a.numero')->orderBy('d.id')
            ->get(['d.id', 'd.cuenta', 'd.debe', 'd.haber', 'd.glosa', 'd.anexo_doc', 'd.documento', 'a.id as asiento', 'a.subdiario', 'a.numero',
                'a.fecha', 'a.glosa as glosa_asiento', 'a.tdocod', 'a.documento as documento_asiento', 'a.origen']);
    }

    /** @return list<list<string>> */
    private static function lineas(Collection $movs, string $periodo): array
    {
        $correlativos = [];
        $lineas = [];
        foreach ($movs->sortBy('id')->groupBy('asiento') as $grupo) {
            foreach ($grupo->values() as $i => $m) {
                // A = apertura, M = movimiento del mes
                $correlativos[$m->id] = ($m->origen === 'APERTURA' || $m->subdiario === '00' ? 'A' : 'M').($i + 1);
            }
        }
        foreach ($movs as $m) {
            $doc = (string) ($m->anexo_doc ?? '');
            [$serie, $numero] = self::serieNumero((string) ($m->documento ?: $m->documento_asiento));
            $tipo = $numero !== '' && $m->tdocod ? (string) $m->tdocod : '00';
            $fecha = Carbon::parse($m->fecha)->format('d/m/Y');
            $lineas[] = [
                $periodo.'00',
                $m->subdiario.str_pad((string) $m->numero, 6, '0', STR_PAD_LEFT),   // CUO: subdiario + número del asiento
                $correlativos[$m->id],
                (string) $m->cuenta, '', '', 'PEN',
                strlen($doc) === 11 ? '6' : (strlen($doc) === 8 ? '1' : ''), in_array(strlen($doc), [8, 11], true) ? $doc : '',
                $tipo, $tipo === '00' ? '' : $serie, $tipo === '00' ? '' : $numero,
                $fecha, '', $fecha,
                self::limpio((string) ($m->glosa ?: $m->glosa_asiento) ?: 'ASIENTO '.$m->numero, 200), '',
                number_format((float) $m->debe, 2, '.', ''), number_format((float) $m->haber, 2, '.', ''),
                '', '1',
            ];
        }

        return $lineas;
    }

    /** 5.3: las cuentas usadas en el periodo con su nombre, del plan contable general empresarial (01) */
    private static function plan(string $ruc, string $periodo, Collection $cuentas): array
    {
        $nombres = DB::table('conta_plan')->where('IdEmpresa', $ruc)->whereIn('cuenta', $cuentas->all())->pluck('descripcion', 'cuenta');

        return $cuentas->sort()->values()->map(fn ($c) => [$periodo.'01', (string) $c, self::limpio((string) ($nombres[$c] ?? $c), 100), '01', '', '', '', '1'])->all();
    }

    /** "F001-00012345" → ['F001', '12345'] */
    private static function serieNumero(string $documento): array
    {
        return preg_match('/^\s*([A-Z0-9]{1,4})\s*-\s*0*(\d{1,20})\s*$/i', $documento, $m) ? [mb_strtoupper($m[1]), $m[2]] : ['', ''];
    }

    private static function limpio(string $texto, int $largo): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', str_replace('|', ' ', $texto))), 0, $largo);
    }

    private static function texto(array $lineas): string
    {
        return implode('', array_map(fn ($l) => implode('|', $l)."|\r\n", $lineas));
    }
}

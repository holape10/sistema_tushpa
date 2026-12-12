<?php

namespace App\Support\Contabilidad;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reportes › Registro de Ventas (formato 14.1) y Registro de Compras (formato 8.1) con las columnas oficiales de SUNAT,
 * por mes. Los montos van en soles (lo que fue en dólares se pasa con su tipo de cambio) y las notas de crédito restan.
 * Las ventas salen de VentasDbf (lo mismo que va al SIRE): las rechazadas no van y las anuladas salen como "A N U L A D O".
 */
class RegistrosSunat
{
    /** clave del reporte => tipo de registro */
    public const CLAVES = ['registro-ventas' => 'ventas', 'registro-compras' => 'compras', 'registro-no-domiciliados' => 'no_domiciliados'];

    public const FORMATOS = ['ventas' => 'FORMATO 14.1: REGISTRO DE VENTAS E INGRESOS', 'compras' => 'FORMATO 8.1: REGISTRO DE COMPRAS',
        'no_domiciliados' => 'FORMATO 8.2: REGISTRO DE COMPRAS - INFORMACIÓN DE OPERACIONES CON SUJETOS NO DOMICILIADOS'];

    /** La línea del total general de cada registro */
    public const TOTALES = ['ventas' => 'Total Venta S/.', 'compras' => 'Total Compra S/.', 'no_domiciliados' => 'Total No Domiciliado S/.'];

    /** Comprobante de un proveedor no domiciliado (del extranjero): va en el 8.2 y no en el 8.1 */
    public const NO_DOMICILIADO = '91';

    /** Subtotal de cada tipo de comprobante en el registro de ventas (como lo imprime el formato) */
    private const SUBTOTALES = ['01' => 'TOTAL F', '03' => 'TOTAL BV', '07' => 'TOTAL N/C', '08' => 'TOTAL N/D'];

    /** En compras no van los documentos internos (nota de venta, otros) */
    private const COMPRAS_FUERA = ['13', '00', self::NO_DOMICILIADO];

    /**
     * Columnas: clave => [grupo de la cabecera, título, es monto]. Las que comparten grupo van juntas bajo él.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function columnas(string $tipo): array
    {
        $ref = ['ref_fecha' => ['Doc. que se modifica', 'Fecha', false], 'ref_tipo' => ['Doc. que se modifica', 'Tipo (10)', false],
            'ref_serie' => ['Doc. que se modifica', 'Serie', false], 'ref_numero' => ['Doc. que se modifica', 'Número', false]];
        if ($tipo === 'no_domiciliados') {
            return ['correl' => ['', 'Nº correl.', false], 'fecha' => ['', 'Fecha emisión', false],
                'tipo' => ['Comprobante de pago', 'Tipo (10)', false], 'serie' => ['Comprobante de pago', 'Serie', false], 'dua' => ['Comprobante de pago', 'Año DUA/DSI', false],
                'numero' => ['Comprobante de pago', 'Número', false],
                'doc_tipo' => ['Información del proveedor', 'Tipo (2)', false], 'doc' => ['Información del proveedor', 'Número', false],
                'nombre' => ['Información del proveedor', 'Razón social', false],
                'valor' => ['', 'Valor de adquisiciones', true], 'otros' => ['', 'Otros trib. y cargos', true], 'total' => ['', 'Importe total', true],
                'moneda' => ['', 'Moneda (tabla 4)', false], 'tc' => ['', 'Tipo de cambio', false], 'pais' => ['', 'País de residencia (tabla 35)', false],
                'domicilio' => ['', 'Domicilio en el extranjero', false], 'convenio' => ['', 'Convenio doble imposición (tabla 25)', false],
                'exoneracion' => ['', 'Exoneraciones (tabla 33)', false], 'renta' => ['', 'Tipo de renta (tabla 31)', false],
                'modalidad' => ['', 'Modalidad servicio (tabla 32)', false]];
        }
        if ($tipo === 'ventas') {
            return ['correl' => ['', 'Nº correl.', false], 'fecha' => ['', 'Fecha emisión', false], 'vence' => ['', 'Fecha venc. y/o pago', false],
                'tipo' => ['Comprobante de pago', 'Tipo (10)', false], 'serie' => ['Comprobante de pago', 'Serie', false], 'numero' => ['Comprobante de pago', 'Número', false],
                'doc_tipo' => ['Información del cliente', 'Tipo (2)', false], 'doc' => ['Información del cliente', 'Número', false],
                'nombre' => ['Información del cliente', 'Denominación o razón social', false],
                'exporta' => ['', 'Valor facturado exportación', true], 'gravada' => ['', 'Base imp. operac. gravada', true],
                'exonerada' => ['Importe total exonerada o inafecta', 'Exonerada', true], 'inafecta' => ['Importe total exonerada o inafecta', 'Inafecta', true],
                'igv' => ['', 'I.G.V.', true], 'icbper' => ['', 'ICBPER', true], 'total' => ['', 'Importe total', true], 'tc' => ['', 'Tipo de cambio', false]] + $ref;
        }

        return ['correl' => ['', 'Nº correl.', false], 'fecha' => ['', 'Fecha emisión', false], 'vence' => ['', 'Fecha venc. y/o pago', false],
            'tipo' => ['Comprobante de pago', 'Tipo (10)', false], 'serie' => ['Comprobante de pago', 'Serie', false], 'dua' => ['Comprobante de pago', 'Año DUA/DSI', false],
            'numero' => ['Comprobante de pago', 'Número', false],
            'doc_tipo' => ['Información del proveedor', 'Tipo (2)', false], 'doc' => ['Información del proveedor', 'Número', false],
            'nombre' => ['Información del proveedor', 'Razón social', false],
            'g1_bi' => ['Adq. grav. dest. a op. gravadas y/o exp.', 'B.I.', true], 'g1_igv' => ['Adq. grav. dest. a op. gravadas y/o exp.', 'I.G.V.', true],
            'g2_bi' => ['Adq. grav. dest. a op. grav. y/o exp. y a no gravadas', 'B.I.', true], 'g2_igv' => ['Adq. grav. dest. a op. grav. y/o exp. y a no gravadas', 'I.G.V.', true],
            'g3_bi' => ['Adq. grav. dest. a op. no gravadas', 'B.I.', true], 'g3_igv' => ['Adq. grav. dest. a op. no gravadas', 'I.G.V.', true],
            'no_gravada' => ['', 'Valor adq. no gravadas', true], 'otros' => ['', 'ICBPER y otros tributos', true], 'total' => ['', 'Importe total', true],
            'tc' => ['', 'Tipo de cambio', false]] + $ref;
    }

    /**
     * El registro del mes, en bloques (en ventas uno por tipo de comprobante, con su subtotal).
     *
     * @param  list<int>|null  $sucursales  null = toda la empresa
     * @return array{tipo: string, formato: string, periodo: string, columnas: array, bloques: list<array{titulo: string, filas: list<array>, totales: array}>, totales: array, registros: int}
     */
    public static function generar(string $tipo, string $ruc, string $mes, ?array $sucursales = null): array
    {
        $inicio = Carbon::parse($mes.'-01');
        $filas = match ($tipo) {
            'ventas' => self::ventas($ruc, $inicio, $sucursales),
            'no_domiciliados' => self::noDomiciliados($ruc, $inicio, $sucursales),
            default => self::compras($ruc, $inicio, $sucursales),
        };
        $columnas = self::columnas($tipo);
        $montos = array_keys(array_filter($columnas, fn ($c) => $c[2]));

        // Correlativo del mes: MM + 4 dígitos, en el orden del registro
        foreach ($filas as $i => &$fila) {
            $fila['correl'] = $inicio->format('m').str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT);
        }
        unset($fila);

        $grupos = $tipo === 'ventas' ? collect($filas)->groupBy('tipo')->all() : ['' => collect($filas)];
        $bloques = [];
        foreach ($grupos as $codigo => $deTipo) {
            $bloques[] = ['titulo' => $tipo === 'ventas' ? (self::SUBTOTALES[$codigo] ?? 'TOTAL '.$codigo) : '',
                'filas' => $deTipo->values()->all(), 'totales' => self::sumar($deTipo->all(), $montos)];
        }

        return ['tipo' => $tipo, 'formato' => self::FORMATOS[$tipo], 'periodo' => mb_strtoupper($inicio->locale('es')->translatedFormat('F')).' /'.$inicio->year,
            'columnas' => $columnas, 'bloques' => $bloques, 'totales' => self::sumar($filas, $montos), 'registros' => count($filas), 'etiqueta_total' => self::TOTALES[$tipo]];
    }

    /** @return array<string, float> */
    private static function sumar(array $filas, array $montos): array
    {
        return collect($montos)->mapWithKeys(fn ($k) => [$k => round(array_sum(array_map(fn ($f) => (float) ($f[$k] ?? 0), $filas)), 2)])->all();
    }

    private static function fecha(?string $fecha): string
    {
        return $fecha ? Carbon::parse($fecha)->format('d/m/y') : '';
    }

    /** @return list<array<string, mixed>> */
    private static function ventas(string $ruc, Carbon $inicio, ?array $sucursales): array
    {
        $orden = array_flip(VentasDbf::TIPOS);
        $comprobantes = collect(VentasDbf::comprobantes($ruc, $inicio->format('Ym'), $sucursales))
            ->sortBy(fn ($c) => sprintf('%d|%s|%012d', $orden[$c['tipo']] ?? 9, $c['serie'], (int) $c['numero']))->values();

        return $comprobantes->map(function ($c) {
            $tc = $c['moneda'] === 'USD' ? (float) $c['tc'] : 1.0;
            $monto = fn (string $k) => $c['anulado'] ? null : round($c['montos'][$k] * $tc, 2);

            return ['tipo' => $c['tipo'], 'fecha' => self::fecha($c['fecha']), 'vence' => $c['vence'] && $c['vence'] !== $c['fecha'] ? self::fecha($c['vence']) : '',
                'serie' => $c['serie'], 'numero' => str_pad($c['numero'], 12, '0', STR_PAD_LEFT), 'anulado' => $c['anulado'],
                'doc_tipo' => $c['doc_tipo'], 'doc' => $c['anulado'] ? '' : $c['ruc'], 'nombre' => $c['anulado'] ? 'A N U L A D O' : $c['nombre'],
                'exporta' => null, 'gravada' => $monto('gravada'), 'exonerada' => $monto('exonerada'), 'inafecta' => $monto('inafecta'),
                'igv' => $monto('igv'), 'icbper' => $monto('icbper'), 'total' => $monto('total'),
                'tc' => $c['moneda'] === 'USD' ? number_format($tc, 3) : '',
                'ref_fecha' => self::fecha($c['ref']['fecha'] ?? null), 'ref_tipo' => $c['ref']['tipo'] ?? '', 'ref_serie' => $c['ref']['serie'] ?? '',
                'ref_numero' => isset($c['ref']['numero']) ? str_pad($c['ref']['numero'], 8, '0', STR_PAD_LEFT) : ''];
        })->all();
    }

    /**
     * Compras registradas del mes. La base y el IGV van en la columna de su destino: si la sucursal vende exonerado
     * (Amazonía), en "destinadas a operaciones gravadas y a no gravadas", como lo lleva el formato del contador;
     * si no, en "destinadas a operaciones gravadas".
     *
     * @return list<array<string, mixed>>
     */
    private static function compras(string $ruc, Carbon $inicio, ?array $sucursales): array
    {
        $exonerada = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)
            ->when($sucursales !== null, fn ($q) => $q->whereIn('id_empresa_negocio', $sucursales))->where('tip_igv_pred', '20')->exists();
        $grupo = $exonerada ? 'g2' : 'g1';

        return DB::table('compras_cabecera as c')->leftJoin('proveedor as p', 'p.prov_id', '=', 'c.prov_id')
            ->where('c.IdEmpresa', $ruc)->when($sucursales !== null, fn ($q) => $q->whereIn('c.id_empresa_negocio', $sucursales))
            ->whereBetween('c.com_fec', [$inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()])
            ->where('c.est_compra', 'Registrado')->whereNotIn('c.tdocod', self::COMPRAS_FUERA)
            ->orderBy('c.com_fec')->orderBy('c.com_cab_id')->get(['c.*', 'p.tdicod as prov_tdi', 'p.prov_ruc', 'p.prov_raz'])
            ->map(function ($c) use ($grupo) {
                $tc = $c->mon_id === 'USD' ? (float) $c->tip_cam : 1.0;
                $signo = $c->tdocod === '07' ? -1 : 1;
                $soles = fn ($v) => round((float) $v * $tc * $signo, 2);
                $partes = (float) $c->com_grav + (float) $c->igv_com + (float) $c->com_exo + (float) $c->com_inaf;
                $otros = max(0.0, round((float) $c->total_com - $partes, 2));
                $fila = ['tipo' => $c->tdocod, 'fecha' => self::fecha($c->com_fec),
                    'vence' => $c->com_fec_ven && $c->com_fec_ven !== $c->com_fec ? self::fecha($c->com_fec_ven) : '',
                    'serie' => $c->com_doc_ser, 'dua' => '', 'numero' => str_pad((string) $c->com_doc_num, 12, '0', STR_PAD_LEFT), 'anulado' => false,
                    'doc_tipo' => $c->prov_tdi ?: (strlen((string) $c->prov_ruc) === 11 ? '6' : '1'), 'doc' => $c->prov_ruc, 'nombre' => $c->prov_raz,
                    'g1_bi' => null, 'g1_igv' => null, 'g2_bi' => null, 'g2_igv' => null, 'g3_bi' => null, 'g3_igv' => null,
                    'no_gravada' => (float) $c->com_exo + (float) $c->com_inaf ? $soles((float) $c->com_exo + (float) $c->com_inaf) : null,
                    'otros' => $otros ? $soles($otros) : null, 'total' => $soles($c->total_com), 'tc' => $c->mon_id === 'USD' ? number_format($tc, 3) : '',
                    'ref_fecha' => '', 'ref_tipo' => '', 'ref_serie' => '', 'ref_numero' => ''];
                if ((float) $c->com_grav || (float) $c->igv_com) {
                    $fila[$grupo.'_bi'] = $soles($c->com_grav);
                    $fila[$grupo.'_igv'] = $soles($c->igv_com);
                }

                return $fila;
            })->all();
    }

    /**
     * Compras con comprobante de no domiciliado (91) del mes, en soles. Si no hubo ninguna el formato sale "SIN OPERACIONES".
     *
     * @return list<array<string, mixed>>
     */
    private static function noDomiciliados(string $ruc, Carbon $inicio, ?array $sucursales): array
    {
        return DB::table('compras_cabecera as c')->leftJoin('proveedor as p', 'p.prov_id', '=', 'c.prov_id')
            ->where('c.IdEmpresa', $ruc)->when($sucursales !== null, fn ($q) => $q->whereIn('c.id_empresa_negocio', $sucursales))
            ->whereBetween('c.com_fec', [$inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()])
            ->where('c.est_compra', 'Registrado')->where('c.tdocod', self::NO_DOMICILIADO)
            ->orderBy('c.com_fec')->orderBy('c.com_cab_id')->get(['c.*', 'p.tdicod as prov_tdi', 'p.prov_ruc', 'p.prov_raz', 'p.prov_dir'])
            ->map(function ($c) {
                $tc = $c->mon_id === 'USD' ? (float) $c->tip_cam : 1.0;
                $valor = round(((float) $c->com_grav + (float) $c->com_exo + (float) $c->com_inaf) * $tc, 2);
                $total = round((float) $c->total_com * $tc, 2);

                return ['tipo' => $c->tdocod, 'fecha' => self::fecha($c->com_fec), 'serie' => $c->com_doc_ser, 'dua' => '',
                    'numero' => str_pad((string) $c->com_doc_num, 12, '0', STR_PAD_LEFT), 'anulado' => false,
                    'doc_tipo' => $c->prov_tdi ?: '0', 'doc' => $c->prov_ruc ?: $c->prov_num, 'nombre' => $c->prov_raz,
                    'valor' => $valor, 'otros' => round($total - $valor, 2) ?: null, 'total' => $total,
                    'moneda' => $c->mon_id ?: 'PEN', 'tc' => $c->mon_id === 'USD' ? number_format($tc, 3) : '',
                    'pais' => '', 'domicilio' => $c->prov_dir && $c->prov_dir !== '--' ? $c->prov_dir : '',
                    'convenio' => '', 'exoneracion' => '', 'renta' => '', 'modalidad' => ''];
            })->all();
    }

    /**
     * Las dos filas de la cabecera: arriba los grupos (con colspan) o el título de la columna sola (rowspan 2); abajo los
     * títulos de las columnas agrupadas.
     *
     * @return array{0: list<array{0: string, 1: int, 2: int}>, 1: list<string>}
     */
    public static function cabecera(array $columnas): array
    {
        $arriba = [];
        $abajo = [];
        $previo = null;
        foreach ($columnas as [$grupo, $titulo]) {
            if ($grupo === '') {
                $arriba[] = [$titulo, 1, 2];
                $previo = null;

                continue;
            }
            if ($previo === $grupo) {
                $arriba[count($arriba) - 1][1]++;
            } else {
                $arriba[] = [$grupo, 1, 1];
            }
            $abajo[] = $titulo;
            $previo = $grupo;
        }

        return [$arriba, $abajo];
    }
}

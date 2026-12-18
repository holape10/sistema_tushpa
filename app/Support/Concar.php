<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exporta ventas y compras como asientos para la plantilla "Importar asientos desde Excel" de CONCAR (SQL/CB):
 * columna A "Campo" + 40 campos, 3 filas de títulos (campo, restricciones, tamaño) y los datos desde la fila 4.
 * Un asiento por comprobante; cuentas, subdiarios y tipo de conversión salen de concar_config (por empresa).
 */
class Concar
{
    // [campo, restricciones, tamaño/formato] en el orden de la plantilla
    public const CAMPOS = [
        ['Sub Diario', 'Ver T.G. 02', '4 Caracteres'],
        ['Número de Comprobante', 'Los dos primeros dígitos son el mes y los otros 4 siguientes un correlativo', '6 Caracteres'],
        ['Fecha de Comprobante', 'Mes del Comprobante debe coincidir con el mes del Número de Comprobante', 'dd/mm/aaaa'],
        ['Código de Moneda', 'Ver T.G. 03', '2 Caracteres'],
        ['Glosa Principal', '', '40 Caracteres'],
        ['Tipo de Cambio', "Llenar solo si Tipo de Conversión es 'C'. Debe estar entre >=0 y <=9999.999999", 'Numérico 11, 6'],
        ['Tipo de Conversión', "Solo: 'C'= Especial, 'M'=Compra, 'V'=Venta , 'F' De acuerdo a fecha", '1 Caracter'],
        ['Flag de Conversión de Moneda', "Solo: 'S' = Si se convierte, 'N'= No se convierte", '1 Caracter'],
        ['Fecha Tipo de Cambio', "Si Tipo de Conversión 'F'", 'dd/mm/aaaa'],
        ['Cuenta Contable', 'Debe existir en el Plan de Cuentas', '12 Caracteres'],
        ['Código de Anexo', 'Si Cuenta Contable tiene seleccionado Tipo de Anexo, debe existir en la tabla de Anexos', '18 Caracteres'],
        ['Código de Centro de Costo', 'Si Cuenta Contable tiene habilitado C. Costo, Ver T.G. 05', '6 Caracteres'],
        ['Debe / Haber', 'D ó H', '1 Caracter'],
        ['Importe Original', 'Importe positivo siempre', 'Numérico 14,2'],
        ['Importe en Dólares', "Importe de Conversión a Dólares. Si Flag de Conversión de Moneda es 'N' debe llenarse", 'Numérico 14,2'],
        ['Importe en Soles', "Importe de Conversión a Soles. Si Flag de Conversión de Moneda es 'N' debe llenarse", 'Numérico 14,2'],
        ['Tipo de Documento', 'Si Cuenta Contable tiene habilitado el Documento Referencia Ver T.G. 06', '2 Caracteres'],
        ['Número de Documento', 'Si Cuenta Contable tiene habilitado el Documento Referencia Incluye Serie y Número', '20 Caracteres'],
        ['Fecha de Documento', 'Si Cuenta Contable tiene habilitado el Documento Referencia', 'dd/mm/aaaa'],
        ['Fecha de Vencimiento', 'Si Cuenta Contable tiene habilitada la Fecha de Vencimiento', 'dd/mm/aaaa'],
        ['Código de Area', 'Si Cuenta Contable tiene habilitada el Area. Ver T.G. 26', '3 Caracteres'],
        ['Glosa Detalle', '', '30 Caracteres'],
        ['Código de Anexo Auxiliar', 'Si Cuenta Contable tiene seleccionado Tipo de Anexo Referencia', '18 Caracteres'],
        ['Medio de Pago', "Si Cuenta Contable tiene habilitado Tipo Medio Pago. Ver T.G. 'S1'", '8 Caracteres'],
        ['Tipo de Documento de Referencia', "Si Tipo de Documento es 'NA' ó 'ND' Ver T.G. 06", '2 Caracteres'],
        ['Número de Documento Referencia', "Si Tipo de Documento es 'NC', 'NA' ó 'ND', incluye Serie y Número", '20 Caracteres'],
        ['Fecha Documento Referencia', "Si Tipo de Documento es 'NC', 'NA' ó 'ND'", 'dd/mm/aaaa'],
        ['Nro Máq. Registradora Tipo Doc. Ref.', "Si Tipo de Documento es 'NC', 'NA' ó 'ND' y Tipo Doc. Ref. es Ticket", '20 Caracteres'],
        ['Base Imponible Documento Referencia', "Si Tipo de Documento es 'NA' ó 'ND'", 'Numérico 14,2'],
        ['IGV Documento Provisión', "Si Tipo de Documento es 'NA' ó 'ND'", 'Numérico 14,2'],
        ['Tipo Referencia en estado MQ', 'MQ', '10 Caracteres'],
        ['Número Serie Caja Registradora', 'Si Tipo de Documento es Ticket', '20 Caracteres'],
        ['Fecha de Operación', '', 'dd/mm/aaaa'],
        ['Tipo de Tasa', 'Si la Cuenta Contable tiene habilitada la detracción/percepción', '5 Caracteres'],
        ['Tasa Detracción/Percepción', '', 'Numérico 4,2'],
        ['Importe Base Detracción/Percepción Dólares', '', 'Numérico 14,2'],
        ['Importe Base Detracción/Percepción Soles', '', 'Numérico 14,2'],
        // Con comillas simples: CONCAR compara el título letra por letra y rechaza el archivo si cambia
        ["Tipo Cambio para 'F'", "Especificar solo si Tipo de Conversión es 'F'. Se permite 'M' Compra y 'V' Venta", '1 Caracter'],
        ['Importe de IGV sin derecho crédito fiscal', '', 'Numérico 14,2'],
        ['Tasa IGV', '', 'Numérico 14,2'],
    ];

    // Tabla general 06 de CONCAR: tipo de documento (cada empresa puede tener sus propios códigos en concar_config)
    public const TIPOS_DOC = ['01' => 'FT', '03' => 'BV', '07' => 'NA', '08' => 'ND', '12' => 'TK'];

    public const DEFECTO = [
        'subdiario_ventas' => '05', 'subdiario_compras' => '11',
        'cta_por_cobrar' => '121201', 'cta_igv' => '401111', 'cta_ventas' => '701111', 'cta_ventas_exo' => '701111',
        'cta_compras' => '601111', 'cta_por_pagar' => '421201', 'anexo_varios' => '00000000', 'tipo_conversion' => 'V',
        // PLANTILLA = plantilla oficial (3 filas de títulos); ANTERIOR = como el Excel del sistema antiguo (1 fila de títulos)
        'formato' => 'PLANTILLA', 'doc_factura' => 'FT', 'doc_boleta' => 'BV', 'doc_nc' => 'NA', 'doc_nd' => 'ND',
        // Cancelación (el cobro): Caja (Debe) contra la cuenta por cobrar (Haber), en su propio subdiario
        // Boletas al contado: DNI = cada cliente con su anexo; VARIOS = todas al anexo de clientes varios (no hay que crear los DNI).
        // Las facturas van siempre con su RUC y las boletas al crédito con su DNI (para saber quién debe)
        'clientes_sin_ruc' => 'DNI',
        'cancelacion' => 'S', 'subdiario_cancelacion' => '01', 'cta_caja' => '101101',
    ];

    public static function config(string $ruc): array
    {
        $c = DB::table('concar_config')->where('IdEmpresa', $ruc)->first();

        return array_merge(self::DEFECTO, $c ? array_filter(array_intersect_key((array) $c, self::DEFECTO), fn ($v) => $v !== null && $v !== '') : []);
    }

    /** Anexo del cliente: su documento, o el de clientes varios si no tiene */
    private static function anexoCliente(?string $documento, array $cfg): string
    {
        $documento = trim((string) $documento);

        return in_array($documento, ['', '0', '00000000'], true) ? $cfg['anexo_varios'] : $documento;
    }

    /** ¿Es una boleta al contado, o una nota de una boleta al contado? La nota va al mismo anexo que su boleta */
    private static function esBoletaAlContado(object $doc): bool
    {
        if ($doc->tdocod === '03') {
            return $doc->estadopago === 'CONTADO';
        }
        if (! in_array($doc->tdocod, ['07', '08'], true) || $doc->tdocod_ref !== '03') {
            return false;
        }
        // Las notas se guardan como CONTADO: manda la forma de pago de la boleta
        $boleta = DB::table('cpe_cabecera')->where('IdEmpresa', $doc->IdEmpresa)->where('tdocod', '03')
            ->where('serdoc', $doc->serie_ref)->where('numdoc', (int) $doc->num_ref)->value('estadopago');

        return $boleta === null || $boleta === 'CONTADO';
    }

    /**
     * Clientes que aparecen en los asientos de ventas del mes: los que deben existir como anexos en CONCAR
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}> [código, nombre, tipo de documento, dirección]
     */
    public static function anexos(string $ruc, string $periodo): array
    {
        $codigos = collect(self::ventas($ruc, $periodo)['filas'])->pluck(11)->filter()->map(fn ($c) => (string) $c)->unique()->sort()->values();
        $clientes = collect();
        foreach ($codigos->chunk(1000) as $parte) {
            $clientes = $clientes->union(DB::table('cpe_cabecera')->where('IdEmpresa', $ruc)->whereIn('ccandi', $parte)
                ->orderBy('IdCpe_cabecera')->get(['ccandi', 'ccanom', 'direccion'])->keyBy(fn ($c) => trim($c->ccandi)));
        }
        $varios = self::config($ruc)['anexo_varios'];

        return $codigos->map(fn ($c) => [$c, $c === $varios ? 'VENTA AL PORTADOR' : mb_strtoupper(trim((string) ($clientes[$c]->ccanom ?? ''))),
            match (true) {
                $c === $varios => 'VARIOS', (bool) preg_match('/^\d{11}$/', $c) => 'RUC', (bool) preg_match('/^\d{8}$/', $c) => 'DNI', default => 'OTRO'
            }, $c === $varios ? '' : trim((string) ($clientes[$c]->direccion ?? ''))])->all();
    }

    /** Códigos de tipo de documento de la empresa */
    private static function tiposDoc(array $cfg): array
    {
        return ['01' => $cfg['doc_factura'], '03' => $cfg['doc_boleta'], '07' => $cfg['doc_nc'], '08' => $cfg['doc_nd']] + self::TIPOS_DOC;
    }

    /** Títulos: plantilla oficial (3 filas: Campo / Restricciones / Tamaño) o una sola fila como el sistema antiguo */
    public static function titulos(?array $cfg = null): array
    {
        if (($cfg['formato'] ?? 'PLANTILLA') === 'ANTERIOR') {
            return [array_merge([''], array_column(self::CAMPOS, 0))];
        }

        return [
            array_merge(['Campo'], array_column(self::CAMPOS, 0)),
            array_merge(['Restricciones'], array_column(self::CAMPOS, 1)),
            array_merge(['Tamaño/Formato'], array_column(self::CAMPOS, 2)),
        ];
    }

    /** Reparte $total según los pesos (redondeo a céntimos; la diferencia va a la línea más grande) */
    private static function repartir(float $total, array $pesos): array
    {
        $suma = array_sum($pesos);
        if (! $pesos || $suma <= 0) {
            return [];
        }
        $r = [];
        foreach ($pesos as $k => $p) {
            $r[$k] = round($total * $p / $suma, 2);
        }
        $dif = round($total - array_sum($r), 2);
        if ($dif != 0) {
            $mayor = array_search(max($pesos), $pesos, true);
            $r[$mayor] = round($r[$mayor] + $dif, 2);
        }

        return array_filter($r, fn ($v) => $v != 0);
    }

    /**
     * Asientos de ventas: uno por comprobante y, dentro, una línea por cuenta contable.
     * Cuenta de cada línea: la guardada al vender (cpe_detalle.debe/haber) -> la actual del producto -> la de su tipo de producto
     * -> las generales de CONCAR. Las notas de crédito van al revés.
     *
     * @return array{filas: array, asientos: int, total: float, omitidos: array}
     */
    public static function ventas(string $ruc, string $periodo, int $desde = 1, int $desdeCancelacion = 1): array
    {
        $cancelar = [];
        $cfg = self::config($ruc);
        $tipos = self::tiposDoc($cfg);
        $anterior = $cfg['formato'] === 'ANTERIOR';
        [$ini, $fin] = self::rango($periodo);
        $q = DB::table('cpe_cabecera')->where('IdEmpresa', $ruc)->whereBetween('ccafem', [$ini, $fin]);
        // El sistema antiguo numeraba primero todas las facturas y luego las boletas
        $docs = ($anterior ? $q->orderBy('tdocod')->orderBy('serdoc')->orderBy('numdoc')
            : $q->orderBy('ccafem')->orderBy('tdocod')->orderBy('serdoc')->orderBy('numdoc'))->get();

        // Detalle con sus cuentas (y las del producto / tipo de producto para lo vendido antes de configurarlas)
        $tipoCtas = Schema::hasColumn('tipo_producto', 'cta_contable_12');
        $detalles = DB::table('cpe_detalle as d')->leftJoin('productos as p', 'p.IdProducto', '=', 'd.IdProducto')
            ->when($tipoCtas, fn ($w) => $w->leftJoin('tipo_producto as t', 't.tip_pro_id', '=', 'p.tip_pro_id'))
            ->whereIn('d.IdCpe_cabecera', $docs->pluck('IdCpe_cabecera'))
            ->get(array_merge(['d.IdCpe_cabecera', 'd.cdevve', 'd.cdepve', 'd.tigcod', 'd.debe', 'd.haber', 'p.debe as p_debe', 'p.haber as p_haber'],
                $tipoCtas ? ['t.cta_contable_12 as t_debe', 't.cta_contable_70 as t_haber'] : []))
            ->groupBy('IdCpe_cabecera');

        $filas = [];
        $omitidos = ['Anulados' => 0, 'Notas de venta (no van a contabilidad)' => 0];
        $n = $desde;
        $total = 0;
        foreach ($docs as $d) {
            if (! isset($tipos[$d->tdocod])) {
                $omitidos['Notas de venta (no van a contabilidad)']++;

                continue;
            }
            $anulado = (bool) $d->ccabaj;
            // Plantilla: los anulados no van. Formato anterior: van con importe 0 (así los registraba el sistema antiguo)
            if ($anulado && ! $anterior) {
                $omitidos['Anulados']++;

                continue;
            }

            $esNota = $d->tdocod === '07';                 // nota de crédito: el asiento va al revés
            $numero = $d->serdoc.'-'.($anterior ? (int) $d->numdoc : str_pad($d->numdoc, 8, '0', STR_PAD_LEFT));
            $anexo = $cfg['clientes_sin_ruc'] === 'VARIOS' && self::esBoletaAlContado($d) ? $cfg['anexo_varios'] : self::anexoCliente($d->ccandi, $cfg);
            $glosa = $anterior ? 'VENTAS '.$tipos[$d->tdocod].' '.$numero : ($esNota ? 'N.CRED. ' : 'VENTA ').$numero.' '.$d->ccanom;
            $cab = self::cabecera($cfg, $cfg['subdiario_ventas'], $periodo, $n++, $d->ccafem, $d->moncod ?: 'PEN', null, $glosa);
            $doc = [
                'tipo' => $tipos[$d->tdocod], 'numero' => $numero, 'fecha' => $d->ccafem, 'vence' => $d->ccafve ?: $d->ccafem,
                'ref' => $d->tdocod_ref ? [$tipos[$d->tdocod_ref] ?? $d->tdocod_ref,
                    $d->serie_ref.'-'.($anterior ? (int) $d->num_ref : str_pad((string) $d->num_ref, 8, '0', STR_PAD_LEFT)), $d->ccafem_ref] : null,
                'glosa' => $anterior ? $tipos[$d->tdocod].' '.$numero : null,
            ];
            $dh = fn (string $normal) => $esNota ? ($normal === 'D' ? 'H' : 'D') : $normal;
            $lineas = $detalles[$d->IdCpe_cabecera] ?? collect();
            $porCobrarDef = ($d->cuenta12 ?? null) ?: $cfg['cta_por_cobrar'];
            // Una cuenta incompleta guardada al vender ("70") no sirve en CONCAR: se usa la siguiente (la del producto hoy, etc.)
            $debeDe = fn ($l) => self::util($l->debe) ?: self::util($l->p_debe) ?: self::util($l->t_debe ?? null) ?: $porCobrarDef;
            $haberDe = fn ($l, bool $grav) => self::util($l->haber) ?: self::util($l->p_haber) ?: self::util($l->t_haber ?? null) ?: ($grav ? $cfg['cta_ventas'] : $cfg['cta_ventas_exo']);

            if ($anulado) {
                $l = $lineas->first();
                $filas[] = self::linea($cab, $l ? $debeDe($l) : $porCobrarDef, $anexo, $dh('D'), 0, $doc, 'ANULADO', $anterior);
                $filas[] = self::linea($cab, $l ? $haberDe($l, $l->tigcod === '10') : $cfg['cta_ventas_exo'], $anexo, $dh('H'), 0, $doc, 'ANULADO', $anterior);

                continue;
            }

            $igv = round((float) $d->ccaigv, 2);
            $grav = round((float) $d->ccatvg, 2);
            $exo = round((float) $d->ccatexo + (float) $d->ccatinaf, 2);
            $tot = round((float) $d->ccaitv, 2);
            // Lo que no cuadre por redondeo (o ICBPER) se carga a la venta
            $resto = round($tot - $igv - $grav - $exo, 2);
            if ($exo > 0 && $grav <= 0) {
                $exo = round($exo + $resto, 2);
            } else {
                $grav = round($grav + $resto, 2);
            }

            // Pesos por cuenta según el detalle; los importes salen de los totales del comprobante (siempre cuadra)
            $pDebe = $pGrav = $pExo = [];
            foreach ($lineas as $l) {
                $cDebe = $debeDe($l);
                $pDebe[$cDebe] = ($pDebe[$cDebe] ?? 0) + (float) $l->cdevve;
                if ($l->tigcod === '10') {
                    $cHaber = $haberDe($l, true);
                    $pGrav[$cHaber] = ($pGrav[$cHaber] ?? 0) + (float) $l->cdepve;
                } else {
                    $cHaber = $haberDe($l, false);
                    $pExo[$cHaber] = ($pExo[$cHaber] ?? 0) + (float) $l->cdevve;
                }
            }
            $debe = self::repartir($tot, $pDebe) ?: [$porCobrarDef => $tot];
            $hGrav = $grav > 0 ? (self::repartir($grav, $pGrav) ?: [$cfg['cta_ventas'] => $grav]) : [];
            $hExo = $exo > 0 ? (self::repartir($exo, $pExo) ?: [$cfg['cta_ventas_exo'] => $exo]) : [];

            foreach ($debe as $cta => $imp) {
                $filas[] = self::linea($cab, (string) $cta, $anexo, $dh('D'), $imp, $doc, 'POR COBRAR', $anterior);
            }
            if ($igv > 0) {
                $filas[] = self::linea($cab, $cfg['cta_igv'], $anexo, $dh('H'), $igv, $doc, 'IGV', $anterior);
            }
            foreach ($hGrav as $cta => $imp) {
                $filas[] = self::linea($cab, (string) $cta, $anexo, $dh('H'), $imp, $doc, 'VENTA GRAVADA', $anterior);
            }
            foreach ($hExo as $cta => $imp) {
                $filas[] = self::linea($cab, (string) $cta, $anexo, $dh('H'), $imp, $doc, 'VENTA EXONERADA', $anterior);
            }
            $total += $esNota ? -$tot : $tot;
            // Al contado se cobra el mismo día: su cancelación (las notas de crédito y débito no se cancelan aquí)
            if (! $esNota && $d->tdocod !== '08' && $d->estadopago === 'CONTADO') {
                $cancelar[] = ['fecha' => $d->ccafem, 'moneda' => $d->moncod ?: 'PEN', 'importe' => $tot, 'cuentas' => $debe, 'anexo' => $anexo,
                    'doc' => $doc, 'glosa' => 'COBRO '.$numero.' '.$d->ccanom];
            }
        }

        $cancelaciones = ['filas' => [], 'asientos' => 0];
        if ($cfg['cancelacion'] === 'S') {
            $cancelaciones = self::cancelaciones($ruc, $periodo, $cfg, $cancelar, $desdeCancelacion, $anterior);
            $filas = array_merge($filas, $cancelaciones['filas']);
        }

        return ['filas' => $filas, 'asientos' => $n - $desde, 'total' => round($total, 2), 'omitidos' => array_filter($omitidos),
            'cancelaciones' => $cancelaciones['asientos'], 'revisar' => self::cuentasRaras($filas)];
    }

    /**
     * Asientos de cancelación (el cobro), en su propio subdiario y correlativo, como el sistema antiguo:
     * Caja (Debe) contra la cuenta por cobrar del comprobante (Haber). Las ventas al contado del mes se cancelan el mismo
     * día; las ventas al crédito, en la fecha de cada cobro registrado en Cuentas por cobrar (aunque la venta sea de otro mes).
     *
     * @param  list<array{fecha: string, moneda: string, importe: float, cuentas: array<string, float>, anexo: string, doc: array, glosa: string}>  $contado
     * @return array{filas: array, asientos: int}
     */
    private static function cancelaciones(string $ruc, string $periodo, array $cfg, array $contado, int $desde, bool $anterior): array
    {
        $tipos = self::tiposDoc($cfg);
        [$ini, $fin] = self::rango($periodo);
        $cobros = Schema::hasTable('cuentas_cobrar_detalle') ? DB::table('cuentas_cobrar_detalle as cd')
            ->join('cuentas_cobrar as cc', 'cc.cue_cob_id', '=', 'cd.cue_cob_id')
            ->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('c.IdEmpresa', $ruc)->whereNull('c.ccabaj')->whereIn('c.tdocod', ['01', '03'])
            ->where('cd.est_cue_cob_det', '!=', 'ANULADO')->where('cd.abono', '>', 0)->whereBetween('cd.fec_dep', [$ini, $fin])
            ->tap(fn ($q) => ConsumoTrabajadores::soloDinero($q, 'cd'))
            ->orderBy('cd.fec_dep')->orderBy('cd.cue_cob_det_id')
            ->get(['cd.fec_dep', 'cd.abono', 'cd.numero_recibo', 'c.tdocod', 'c.serdoc', 'c.numdoc', 'c.ccafem', 'c.ccafve', 'c.ccandi', 'c.ccanom', 'c.moncod', 'c.cuenta12'])
            : collect();

        $lista = $contado;
        foreach ($cobros as $c) {
            $numero = $c->serdoc.'-'.($anterior ? (int) $c->numdoc : str_pad($c->numdoc, 8, '0', STR_PAD_LEFT));
            $lista[] = [
                'fecha' => $c->fec_dep, 'moneda' => $c->moncod ?: 'PEN', 'importe' => round((float) $c->abono, 2),
                'cuentas' => [(($c->cuenta12 ?? null) ?: $cfg['cta_por_cobrar']) => round((float) $c->abono, 2)],
                'anexo' => self::anexoCliente($c->ccandi, $cfg),
                'doc' => ['tipo' => $tipos[$c->tdocod], 'numero' => $numero, 'fecha' => $c->ccafem, 'vence' => $c->ccafve ?: $c->ccafem, 'ref' => null,
                    'glosa' => $anterior ? $tipos[$c->tdocod].' '.$numero : null],
                'glosa' => 'COBRO '.$numero.' '.$c->ccanom.($c->numero_recibo ? ' '.$c->numero_recibo : ''),
            ];
        }
        usort($lista, fn ($a, $b) => strcmp((string) $a['fecha'], (string) $b['fecha']));

        $filas = [];
        $n = $desde;
        foreach ($lista as $x) {
            $cab = self::cabecera($cfg, $cfg['subdiario_cancelacion'], $periodo, $n++, $x['fecha'], $x['moneda'], null, $x['glosa']);
            $filas[] = self::linea($cab, $cfg['cta_caja'], $x['anexo'], 'D', $x['importe'], $x['doc'], 'COBRO', $anterior);
            // La misma cuenta por cobrar de la provisión: así CONCAR cruza el documento y queda saldado
            foreach (self::repartir($x['importe'], $x['cuentas']) ?: [$cfg['cta_por_cobrar'] => $x['importe']] as $cta => $imp) {
                $filas[] = self::linea($cab, (string) $cta, $x['anexo'], 'H', $imp, $x['doc'], 'CANCELACION', $anterior);
            }
        }

        return ['filas' => $filas, 'asientos' => $n - $desde];
    }

    /**
     * Productos con una cuenta que no sirve para CONCAR ("70"): sus ventas se van a la cuenta general hasta corregirlos
     *
     * @return Collection<int, object>
     */
    public static function productosConCuentaIncompleta(string $ruc)
    {
        return DB::table('productos')->where('IdEmpresa', $ruc)
            ->where(fn ($q) => $q->where(fn ($d) => $d->where('debe', '<>', '')->whereRaw('CHAR_LENGTH(TRIM(debe)) < 4'))
                ->orWhere(fn ($h) => $h->where('haber', '<>', '')->whereRaw('CHAR_LENGTH(TRIM(haber)) < 4')))
            ->orderBy('pronom')->limit(50)->get(['IdProducto', 'pronom', 'debe', 'haber']);
    }

    /** Cuenta que sirve para CONCAR: al menos 4 caracteres (una de 2, como "70", es solo el elemento del plan) */
    private static function util(?string $cuenta): ?string
    {
        $cuenta = trim((string) $cuenta);

        return strlen($cuenta) >= 4 ? $cuenta : null;
    }

    /**
     * Cuentas que no tienen el largo de las demás (ej. "7599901" entre cuentas de 6 dígitos): seguro un error al escribirla
     * en el producto; CONCAR las rechaza si no están en su plan. Se avisan antes de descargar.
     *
     * @return array<int, array{cuenta: string, lineas: int, documento: string, glosa: string}>
     */
    private static function cuentasRaras(array $filas): array
    {
        $porCuenta = collect($filas)->filter(fn ($f) => $f[10] !== null)->groupBy(fn ($f) => (string) $f[10]);
        $largos = $porCuenta->map(fn ($g) => $g->count())->groupBy(fn ($n, $cta) => strlen((string) $cta), true)->map(fn ($g) => $g->sum());
        if ($largos->count() < 2) {
            return [];
        }
        $comun = $largos->sortDesc()->keys()->first();

        return $porCuenta->filter(fn ($g, $cta) => strlen((string) $cta) !== $comun)
            ->map(fn ($g, $cta) => ['cuenta' => (string) $cta, 'lineas' => $g->count(), 'documento' => (string) $g->first()[18], 'glosa' => (string) $g->first()[5]])
            ->values()->all();
    }

    /** @return array{filas: array, asientos: int, total: float, omitidos: array} */
    public static function compras(string $ruc, string $periodo, int $desde = 1): array
    {
        $cfg = self::config($ruc);
        $tipos = self::tiposDoc($cfg);
        [$ini, $fin] = self::rango($periodo);
        $docs = DB::table('compras_cabecera as c')->leftJoin('proveedor as p', 'p.prov_id', '=', 'c.prov_id')
            ->where('c.IdEmpresa', $ruc)->where('c.est_compra', 'Registrado')->whereBetween('c.com_fec', [$ini, $fin])
            ->orderBy('c.com_fec')->orderBy('c.com_cab_id')
            ->get(['c.*', 'p.prov_ruc', 'p.prov_raz']);

        $filas = [];
        $omitidos = ['Notas de venta / otros sin tipo CONCAR' => 0];
        $n = $desde;
        $total = 0;
        foreach ($docs as $d) {
            if (! isset($tipos[$d->tdocod])) {
                $omitidos['Notas de venta / otros sin tipo CONCAR']++;

                continue;
            }
            $esNota = $d->tdocod === '07';
            $numero = $d->com_doc_ser.'-'.str_pad((string) $d->com_doc_num, 8, '0', STR_PAD_LEFT);
            $usd = $d->mon_id === 'USD' && (float) $d->tip_cam > 0;
            $cab = self::cabecera($cfg, $cfg['subdiario_compras'], $periodo, $n++, $d->com_fec, $usd ? 'USD' : 'PEN', $usd ? (float) $d->tip_cam : null,
                ($esNota ? 'N.CRED. ' : 'COMPRA ').$numero.' '.$d->prov_raz);
            $doc = ['tipo' => $tipos[$d->tdocod], 'numero' => $numero, 'fecha' => $d->com_fec, 'vence' => $d->com_fec_ven ?: $d->com_fec, 'ref' => null, 'glosa' => null];

            $igv = round((float) $d->igv_com, 2);
            $tot = round((float) $d->total_com, 2);
            $base = round($tot - $igv, 2);

            $dh = fn (string $normal) => $esNota ? ($normal === 'D' ? 'H' : 'D') : $normal;
            if ($base > 0) {
                $filas[] = self::linea($cab, $cfg['cta_compras'], $d->prov_ruc, $dh('D'), $base, $doc, 'COMPRA');
            }
            if ($igv > 0) {
                $filas[] = self::linea($cab, $cfg['cta_igv'], $d->prov_ruc, $dh('D'), $igv, $doc, 'IGV');
            }
            $filas[] = self::linea($cab, $cfg['cta_por_pagar'], $d->prov_ruc, $dh('H'), $tot, $doc, 'POR PAGAR');
            $total += ($esNota ? -$tot : $tot) * ($usd ? (float) $d->tip_cam : 1);
        }

        return ['filas' => $filas, 'asientos' => $n - $desde, 'total' => round($total, 2), 'omitidos' => array_filter($omitidos)];
    }

    /**
     * Compras del SIRE con su detalle: un asiento por comprobante de la propuesta de SUNAT y, dentro, una línea por
     * cuenta contable. La base (total − IGV, como la declara SUNAT) se reparte según el valor de cada línea del XML;
     * sin XML o sin cuenta va a la cuenta de compras. Las notas de crédito van al revés.
     *
     * @param  array<int, array>  $comprobantes  de ComprasDetalle::delPeriodo
     * @return array{filas: array, asientos: int, total: float, omitidos: array}
     */
    public static function comprasConDetalle(string $ruc, string $periodo, array $comprobantes, int $desde = 1): array
    {
        $cfg = self::config($ruc);
        $tipos = self::tiposDoc($cfg);
        $filas = [];
        $omitidos = [];
        $n = $desde;
        $total = 0;
        foreach (collect($comprobantes)->sortBy(fn ($c) => ($c['fecha'] ?? '').$c['ruc'].$c['serie'].str_pad($c['numero'], 8, '0', STR_PAD_LEFT)) as $c) {
            if (! isset($tipos[$c['tipo']])) {
                $omitidos["Tipo {$c['tipo']} sin código en CONCAR"] = ($omitidos["Tipo {$c['tipo']} sin código en CONCAR"] ?? 0) + 1;

                continue;
            }
            $esNota = $c['tipo'] === '07';
            $numero = $c['serie'].'-'.str_pad($c['numero'], 8, '0', STR_PAD_LEFT);
            $usd = $c['moneda'] === 'USD';
            $cab = self::cabecera($cfg, $cfg['subdiario_compras'], $periodo, $n++, $c['fecha'] ?? self::rango($periodo)[0], $usd ? 'USD' : 'PEN',
                $usd ? $c['tc'] : null, ($esNota ? 'N.CRED. ' : 'COMPRA ').$numero.' '.$c['nombre']);
            $doc = ['tipo' => $tipos[$c['tipo']], 'numero' => $numero, 'fecha' => $c['fecha'], 'vence' => $c['vence'] ?: $c['fecha'],
                'ref' => $c['ref'] ? [$tipos[$c['ref'][0]] ?? $c['ref'][0], $c['ref'][1], $c['ref'][2]] : null, 'glosa' => null];
            $dh = fn (string $normal) => $esNota ? ($normal === 'D' ? 'H' : 'D') : $normal;

            // Una línea por cuenta y centro de costo (las de gasto 62–68 llevan el suyo: 94, 95, 97…)
            $pesos = [];
            foreach ($c['lineas'] as $l) {
                $clave = ($l->cuenta ?: $cfg['cta_compras']).'|'.($l->centro_costo ?? '');
                $pesos[$clave] = ($pesos[$clave] ?? 0) + abs((float) $l->base);
            }
            $base = round($c['total'] - $c['igv'], 2);
            $reparto = array_sum($pesos) > 0 ? self::repartir($base, $pesos) : ($base > 0 ? [$cfg['cta_compras'].'|' => $base] : []);
            $detalle = collect($c['lineas'])->keyBy(fn ($l) => ($l->cuenta ?: $cfg['cta_compras']).'|'.($l->centro_costo ?? ''))->map(fn ($l) => $l->descripcion);
            foreach ($reparto as $clave => $importe) {
                [$cuenta, $centro] = explode('|', (string) $clave, 2);
                $fila = self::linea($cab, $cuenta, $c['ruc'], $dh('D'), $importe, ['glosa' => $detalle[$clave] ?? null] + $doc, 'COMPRA');
                $fila[12] = $centro !== '' && Contabilidad\CuentasCompras::activo() ? $centro : null;
                $filas[] = $fila;
            }
            if ($c['igv'] > 0) {
                $filas[] = self::linea($cab, $cfg['cta_igv'], $c['ruc'], $dh('D'), $c['igv'], $doc, 'IGV');
            }
            $filas[] = self::linea($cab, $cfg['cta_por_pagar'], $c['ruc'], $dh('H'), $c['total'], $doc, 'POR PAGAR');
            $total += ($esNota ? -$c['total'] : $c['total']) * ($usd && $c['tc'] ? $c['tc'] : 1);
        }

        return ['filas' => $filas, 'asientos' => $n - $desde, 'total' => round($total, 2), 'omitidos' => $omitidos];
    }

    /** Datos comunes a todas las líneas de un asiento */
    private static function cabecera(array $cfg, string $subdiario, string $periodo, int $correlativo, string $fecha, string $moneda, ?float $tc, string $glosa): array
    {
        $usd = $moneda === 'USD';
        // Dólares con tipo de cambio conocido: conversión especial 'C' con ese tipo de cambio
        $conversion = $usd && $tc ? 'C' : $cfg['tipo_conversion'];

        return [
            'subdiario' => $subdiario,
            'numero' => substr($periodo, 4, 2).str_pad((string) $correlativo, 4, '0', STR_PAD_LEFT),
            'fecha' => self::fecha($fecha),
            'moneda' => $usd ? 'US' : 'MN',
            'glosa' => mb_substr(mb_strtoupper($glosa), 0, 40),
            'tc' => $conversion === 'C' ? ($tc ?: 1) : null,
            'conversion' => $conversion,
            'fecha_tc' => $conversion === 'F' ? self::fecha($fecha) : null,
            'tc_f' => $conversion === 'F' ? 'V' : null,
        ];
    }

    /** Una fila de la plantilla: columna A vacía + los 40 campos */
    private static function linea(array $cab, string $cuenta, ?string $anexo, string $dh, float $importe, array $doc, string $detalle, bool $anterior = false): array
    {
        $f = array_fill(0, 41, null);
        $f[1] = $cab['subdiario'];
        $f[2] = $cab['numero'];
        $f[3] = $cab['fecha'];
        $f[4] = $cab['moneda'];
        $f[5] = $cab['glosa'];
        $f[6] = $cab['tc'];
        $f[7] = $cab['conversion'];
        $f[8] = 'S';
        $f[9] = $cab['fecha_tc'];
        $f[10] = $cuenta;
        $f[11] = $anexo ? mb_substr($anexo, 0, 18) : null;
        $f[13] = $dh;
        $f[14] = round($importe, 2);
        $f[17] = $doc['tipo'];
        $f[18] = $doc['numero'];
        $f[19] = self::fecha($doc['fecha']);
        $f[20] = self::fecha($doc['vence']);
        $f[22] = mb_substr($doc['glosa'] ?? $detalle, 0, 30);
        if ($doc['ref']) {
            [$f[25], $f[26], $fechaRef] = $doc['ref'];
            $f[27] = $fechaRef ? self::fecha($fechaRef) : null;
        }
        $f[38] = $cab['tc_f'];
        if ($anterior) {
            // Igual que el Excel del sistema antiguo que ya importa su CONCAR
            $f[6] = $f[6] ?? 0;
            $f[9] = $f[9] ?? $cab['fecha'];
            $f[15] = 0;
            $f[16] = round($importe, 2);
            $f[26] = $f[26] ?? '-';
            $f[29] = 0;
            $f[30] = 0;
        }

        return $f;
    }

    private static function fecha(?string $fecha): ?string
    {
        return $fecha ? date('d/m/Y', strtotime($fecha)) : null;
    }

    private static function rango(string $periodo): array
    {
        $ini = substr($periodo, 0, 4).'-'.substr($periodo, 4, 2).'-01';

        return [$ini, date('Y-m-t', strtotime($ini))];
    }
}

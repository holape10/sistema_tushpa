<?php

namespace Tests\Flujos;

use App\Support\ComprasDetalle;
use App\Support\Contabilidad\Dbf;
use App\Support\Contabilidad\SireAuditoria;
use App\Support\Contabilidad\SireDbf;
use App\Support\Sunat\CompraXml;
use App\Support\Sunat\Sire;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Unit\CompraXmlTest;

/** La propuesta del SIRE revisada por el contador y descargada para su sistema en FoxPro (almaingr / tienfact) */
class SireDbfTest extends FlujoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // El centro de costo está apagado por defecto: estas pruebas lo revisan encendido
        config(['services.contabilidad.centro_costo' => true]);
    }

    private const RCE = 'RUC|Apellidos y Nombres o Razón social|Periodo|CAR SUNAT|Fecha de emisión|Fecha Vcto/Pago|Tipo CP/Doc.|Serie del CDP|Año|Nro CP o Doc. Nro Inicial (Rango)|Nro Final (Rango)|Tipo Doc Identidad|Nro Doc Identidad|Apellidos Nombres/ Razón  Social|BI Gravado DG|IGV / IPM DG|BI Gravado DGNG|IGV / IPM DGNG|BI Gravado DNG|IGV / IPM DNG|Valor Adq. NG|ISC|ICBPER|Otros Trib/ Cargos|Total CP|Moneda|Tipo de Cambio|Fecha Emisión Doc Modificado|Tipo CP Modificado|Serie CP Modificado|COD. DAM O DSI|Nro CP Modificado';

    private const RVIE = 'Ruc|Razon Social|Periodo|CAR SUNAT|Fecha de emisión|Fecha Vcto/Pago|Tipo CP/Doc.|Serie del CDP|Nro CP o Doc. Nro Inicial (Rango)|Nro Final (Rango)|Tipo Doc Identidad|Nro Doc Identidad|Apellidos Nombres/ Razón Social|Valor Facturado Exportación|BI Gravada|Dscto BI|IGV / IPM|Dscto IGV / IPM|Mto Exonerado|Mto Inafecto|ISC|BI Grav IVAP|IVAP|ICBPER|Otros Tributos|Total CP|Moneda|Tipo Cambio|Fecha Emisión Doc Modificado|Tipo CP Modificado|Serie CP Modificado|Nro CP Modificado|ID Proyecto Operadores Atribución|Tipo de Nota|Est. Comp';

    private function propuesta(string $libro, string $cabecera, array $filas, string $periodo = '202605'): void
    {
        $ruc = $this->usuario->IdEmpresa;
        $ruta = tempnam(sys_get_temp_dir(), 'sire');
        $zip = new \ZipArchive;
        $zip->open($ruta, \ZipArchive::OVERWRITE);
        $zip->addFromString('propuesta.txt', "\xEF\xBB\xBF".implode("\n", array_merge([$cabecera], $filas)));
        $zip->close();
        $archivo = "sire/{$ruc}/{$libro}/{$periodo}-1.zip";
        Storage::put($archivo, file_get_contents($ruta));
        DB::table('sire_solicitudes')->insert(['IdEmpresa' => $ruc, 'libro' => $libro, 'periodo' => $periodo, 'num_ticket' => '1',
            'cod_estado' => '06', 'archivo' => $archivo, 'filas' => count($filas), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Fila del RCE: [fecha, tipo, serie, número, RUC, proveedor, bases y montos DG/DGNG/DNG/NG..., total, ref] */
    private function compra(string $fecha, string $tipo, string $serie, string $num, string $rucProv, string $prov, array $m, array $ref = ['', '', '', ''], string $moneda = 'PEN', string $tc = '1.000'): string
    {
        $v = fn ($k) => number_format($m[$k] ?? 0, 2, '.', '');
        $ruc = $this->usuario->IdEmpresa;

        return "{$ruc}|WILCAT|202605|CAR|{$fecha}|{$fecha}|{$tipo}|{$serie}||{$num}||6|{$rucProv}|{$prov}|{$v('base_dg')}|{$v('igv_dg')}|0.00|0.00|{$v('base_dng')}|{$v('igv_dng')}|{$v('ng')}|0.00|0.00|0.00|{$v('total')}|{$moneda}|{$tc}|{$ref[0]}|{$ref[1]}|{$ref[2]}||{$ref[3]}";
    }

    private function dbf(string $libro): array
    {
        $r = $this->get(route('sire.dbf.descargar', [$libro, 'periodo' => '202605']))->assertOk();
        $this->assertStringContainsString($libro === 'ventas' ? 'tienfact_' : 'almaingr_', $r->headers->get('Content-Disposition'));

        return [$r->getContent(), Dbf::leer($r->getContent())];
    }

    public function test_compras_revisadas_y_descargadas_en_almaingr(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('22/05/2026', '01', 'F001', '134277', '20553510661', 'LLAMA PE SA', ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177]),
            $this->compra('13/05/2026', '07', 'FC02', '152', '20601312710', 'CONSORCIO FLUVIAL DEL AMAZONAS', ['ng' => -160, 'total' => -160], ['22/04/2026', '01', 'FE02', '5907']),
            $this->compra('26/05/2026', '01', 'FX02', '3444', '20603067534', 'INVERSIONES FU YUAN S.A.C.', ['ng' => 42, 'total' => 42]),
            // El XML del proveedor dice 40.10 pero sus líneas suman 40.09: SUNAT lo copia así
            $this->compra('27/05/2026', '01', 'F001', '47676', '20603837739', 'COMERCIAL KARINA HYM E.I.R.L.', ['ng' => 40.09, 'total' => 40.10]),
        ]);
        // El detalle de la factura de internet ya tiene su cuenta: se propone como cuenta de cargo
        ComprasDetalle::guardar($ruc, [CompraXml::leer(CompraXmlTest::factura($ruc))]);
        ComprasDetalle::asignar($ruc, DB::table('compras_xml_lineas')->pluck('id')->all(), '63691');

        $this->get(route('sire.dbf', ['libro' => 'compras', 'periodo' => '202605']))->assertOk()
            ->assertSee('LLAMA PE SA')->assertSee('INTERNET DEDICADO JULIO 2026')->assertSee('Descargar almaingr.dbf');

        $guardar = fn (string $clave, array $datos) => $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => $clave] + $datos)->assertOk();
        // Corrige el IGV sin cuadrar: no deja descargar
        $r = $guardar('20553510661|01|F001|134277', ['montos' => ['base_dg' => 150, 'igv_dg' => 20, 'total' => 177]]);
        $this->assertEquals(7, $r->json('diferencia'));
        $this->assertSame(1, $r->json('totales.descuadrados'));
        $this->from(route('sire.dbf', ['libro' => 'compras', 'periodo' => '202605']))
            ->get(route('sire.dbf.descargar', ['compras', 'periodo' => '202605']))->assertRedirect()->assertSessionHas('error');
        // El IGV en otra casilla (IGV 2, que no es el de su base): suma el total, pero no deja descargar
        $r = $guardar('20553510661|01|F001|134277', ['montos' => ['base_dg' => 150, 'igv_dgng' => 27, 'total' => 177]]);
        $this->assertEquals(0, $r->json('diferencia'));
        $this->assertStringContainsString('IGV 1', $r->json('alerta'));
        $this->assertSame(1, $r->json('totales.descuadrados'));
        // Lo mismo con el IGV escrito en la base y la base en el IGV
        $r = $guardar('20553510661|01|F001|134277', ['montos' => ['igv_dg' => 150, 'base_dgng' => 27, 'total' => 177]]);
        $this->assertNotNull($r->json('alerta'));
        // Cada IGV junto a su base: cuadra, pero la 63691 es de gasto y le falta su centro de costo
        $r = $guardar('20553510661|01|F001|134277', ['montos' => ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177], 'ctaabono' => '42121', 'ctacance' => '1041']);
        // El medio de pago trae su cuenta de cancelación (03 transferencia → 10411) y la fecha de pago va aparte
        $this->postJson(route('sire.dbf.medio_pago'), ['codigo' => '03', 'cuenta' => '10411'])->assertOk();
        $this->postJson(route('sire.dbf.medio_pago'), ['codigo' => '77', 'cuenta' => '1'])->assertStatus(422);
        $guardar('20553510661|01|F001|134277', ['mpago' => '03'])->assertJsonPath('ctacance', '10411');
        $guardar('20553510661|01|F001|134277', ['fepago' => '2026-05-25']);
        $this->assertStringContainsString('centro de costo', $r->json('alerta'));
        // Al contado por transferencia: sin N° de operación no se descarga
        $guardar('20553510661|01|F001|134277', ['ccosto' => '94'])->assertJsonPath('alerta', 'Falta el N° de operación del pago (Cancelación).');
        $guardar('20553510661|01|F001|134277', ['ncheque' => ' op-778899 '])->assertJsonPath('ncheque', 'OP-778899');
        // Con su centro de costo (94 gastos de administración) ya se puede; la tercera compra no se lleva
        $r = $guardar('20553510661|01|F001|134277', ['ccosto' => '94']);
        $this->assertNull($r->json('alerta'));
        $r = $guardar('20603067534|01|FX02|3444', ['excluido' => true]);
        $this->assertGreaterThan(0, $r->json('totales.no_llevan.total'), 'Lo que no se lleva se ve aparte (la diferencia con SUNAT).');
        $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => '1|01|X|1', 'excluido' => true])->assertNotFound();
        // Una fecha de pago con el año mal escrito (26202) no se guarda
        $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => '20603067534|01|FX02|3444', 'fepago' => '26202-10-31'])
            ->assertStatus(422)->assertJsonValidationErrors('fepago');

        [$bytes, $filas] = $this->dbf('compras');
        $plantilla = file_get_contents(resource_path('dbf/almaingr.dbf'));
        $this->assertSame(substr($plantilla, 32, 4776), substr($bytes, 32, 4776), 'La misma estructura de la tabla del sistema contable.');
        $this->assertCount(3, $filas, 'La excluida no va.');
        [$nota, $factura, $redondeo] = $filas;
        $this->assertSame(['SIRE', 'F001', '000000134277', '20553510661', '01', 'FACTURA', '2026-05-22', 150.0, 27.0, null, null, 177.0, '63691', '42121', '050002', '0002', '052026', 'S/'],
            [$factura['ORIGEN'], $factura['SERIEDOC'], $factura['NUMDOC'], $factura['RUC_DNI'], $factura['CODDOC'], $factura['DESDOC'], $factura['FECHADOC'],
                $factura['OGYE'], $factura['IGV_1'], $factura['IGV_2'], $factura['IGV_3'], $factura['TOTAL'], $factura['CTACARGO'], $factura['CTAABONO'], $factura['NORDEN'], $factura['NUM1'], $factura['FCON'], $factura['MONEDA']]);
        $this->assertSame(['CO052600001', 'CO052600002', 'CO052600003'], array_column($filas, 'CODMOV'), 'CO + mes + año + correlativo del mes.');
        $this->assertSame([94.0, ''], [$factura['IMP7'], $factura['CODDESTINO']], 'El centro de costo va en IMP7.');
        $this->assertSame('10411', $factura['CTACANCE'], 'La cuenta de cancelación (la del medio de pago) va en CTACANCE.');
        $this->assertSame(['01', '03', 'OP-778899', '2026-05-25'], [$factura['FPAGO'], $factura['MPAGO'], $factura['NCHEQUE'], $factura['FEPAGO']],
            'Contado, medio, N° de operación y fecha de pago en FPAGO, MPAGO, NCHEQUE y FEPAGO.');
        $this->assertSame(177.0, $factura['IMPOPAGO'], 'Al contado lo cancelado (IMPOPAGO) es el total.');
        $this->assertSame(['01', '08', $redondeo['FECHADOC']], [$redondeo['FPAGO'], $redondeo['MPAGO'], $redondeo['FEPAGO']], 'Sin medio elegido sale contado, 08 (efectivo) y se paga el día que se emitió.');
        $this->assertSame('10101', $redondeo['CTACANCE'], 'Al contado en efectivo sin cuenta: la 10101 (caja).');
        // Al crédito todavía no se paga: sin medio, operación, fecha ni cuenta de cancelación
        $guardar('20553510661|01|F001|134277', ['fpago' => '02'])->assertJsonPath('alerta', null);
        $credito = collect($this->dbf('compras')[1])->firstWhere('SERIEDOC', 'F001');
        $this->assertSame(['02', '', '', null, ''], [$credito['FPAGO'], $credito['MPAGO'], $credito['NCHEQUE'], $credito['FEPAGO'], $credito['CTACANCE']]);
        $this->assertSame([0.0, 177.0], [$credito['IMPOPAGO'], $credito['TOTAL']], 'Al crédito no se canceló nada (IMPOPAGO en 0).');
        $guardar('20553510661|01|F001|134277', ['fpago' => '01']);
        // De vuelta a efectivo: la cuenta de cancelación vuelve a la de caja (10101), no la del banco
        $guardar('20553510661|01|F001|134277', ['mpago' => '08'])->assertJsonPath('ctacance', '10101');
        $guardar('20553510661|01|F001|134277', ['mpago' => '03'])->assertJsonPath('ctacance', '10411');
        // El centro de costo solo va con las cuentas de gasto (62, 63, 64, 65, 67, 68)
        $guardar('20553510661|01|F001|134277', ['ctacargo' => '601111']);
        $this->assertNull(collect($this->dbf('compras')[1])->firstWhere('SERIEDOC', 'F001')['IMP7'], 'Con la 60 no lleva centro de costo.');
        $guardar('20553510661|01|F001|134277', ['ctacargo' => '63691']);
        // Apagado, el .dbf sale como antes aunque haya un centro guardado
        config(['services.contabilidad.centro_costo' => false]);
        $this->assertNull($this->dbf('compras')[1][1]['IMP7'], 'IMP7 en blanco, como antes.');
        config(['services.contabilidad.centro_costo' => true]);
        $this->assertSame([40.10, 40.10], [$redondeo['NG'], $redondeo['TOTAL']], 'El céntimo de redondeo del proveedor se corrige solo.');
        $this->get(route('sire.dbf.excel', ['compras', 'periodo' => '202605']))->assertOk()->assertDownload("almaingr_{$ruc}_202605.xlsx");
        $this->assertSame('6', $nota['TIPO_2'], 'TIPO_2: el tipo de documento del proveedor (6 = RUC).');
        $this->assertSame(['07', 'NOTA CRED', 160.0, 160.0, '01', 'FE02', '000000005907', '2026-04-22', '601111', '421201'],
            [$nota['CODDOC'], $nota['DESDOC'], $nota['NG'], $nota['TOTAL'], $nota['FCODDOC'], $nota['FSERIE'], $nota['FNUMERO'], $nota['FECHANC'], $nota['CTACARGO'], $nota['CTAABONO']],
            'La nota de crédito en positivo (el sistema contable la resta por su tipo); sin cuentas propias, las de CONCAR.');

        // El mes siguiente el mismo proveedor ya trae las cuentas que se le pusieron
        $this->propuesta(Sire::COMPRAS, self::RCE, [$this->compra('20/06/2026', '01', 'F001', '135001', '20553510661', 'LLAMA PE SA', ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177])], '202606');
        $this->get(route('sire.dbf', ['libro' => 'compras', 'periodo' => '202606']))->assertOk();
        $junio = SireDbf::delPeriodo($ruc, 'compras', '202606')['comprobantes'][0];
        $this->assertSame(['63691', '42121', '10411', '03'], [$junio['ctacargo'], $junio['ctaabono'], $junio['ctacance'], $junio['mpago']], 'El proveedor recuerda sus cuentas y su medio de pago.');

        // «Mismas cuentas a todos» también pone la forma de pago
        $this->from(route('sire.detalle', ['periodo' => '202606']))->post(route('sire.dbf.aplicar'), ['libro' => 'compras', 'periodo' => '202606', 'fpago' => '02'])
            ->assertSessionHas('success');
        $this->assertSame(['02'], array_values(array_unique(array_column(SireDbf::delPeriodo($ruc, 'compras', '202606')['comprobantes'], 'fpago'))));
    }

    /** @return array<string, mixed> archivo => sus registros (los .dbf del ZIP de asientos) o su contenido */
    private function asientos(string $libro): array
    {
        $r = $this->get(route('sire.dbf.asientos', [$libro, 'periodo' => '202605']))->assertOk();
        $zip = new \ZipArchive;
        $zip->open($r->baseResponse->getFile()->getPathname());
        $res = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombre = $zip->getNameIndex($i);
            $res[$nombre] = str_ends_with($nombre, '.dbf') ? Dbf::leer($zip->getFromIndex($i)) : $zip->getFromIndex($i);
        }
        $zip->close();

        return $res;
    }

    public function test_cada_compra_con_su_provision_y_su_pago_en_asiento_sin_destino(): void
    {
        Storage::fake();
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('22/05/2026', '01', 'F001', '134277', '20553510661', 'LLAMA PE SA', ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177]),
            $this->compra('26/05/2026', '01', 'FX02', '3444', '20603067534', 'INVERSIONES FU YUAN S.A.C.', ['ng' => 42, 'total' => 42]),
        ]);
        $guardar = fn (string $clave, array $datos) => $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => $clave] + $datos)->assertOk();
        // Al contado por transferencia, gasto con centro de costo 94
        $r = $guardar('20553510661|01|F001|134277', ['ctacargo' => '63691', 'ctaabono' => '42121', 'ccosto' => '94', 'mpago' => '03', 'ncheque' => 'OP-778899', 'ctacance' => '10411']);
        $this->assertSame([], $r->json('asiento.errores'));
        // Sin el destino (diario 99): ese lo hace el sistema contable del cliente
        $this->assertSame(['13', '13', '13', '11', '11'], array_column($r->json('asiento.lineas'), 'tcomp'));
        // La otra al crédito: solo su provisión
        $guardar('20603067534|01|FX02|3444', ['ctacargo' => '601111', 'ctaabono' => '421201', 'fpago' => '02']);

        $zip = $this->asientos('compras');
        $this->assertSame(['almaingr.dbf', 'asiento.dbf'], array_keys($zip));
        $almaingr = collect($zip['almaingr.dbf'])->keyBy('SERIEDOC');
        $asiento = collect($zip['asiento.dbf']);
        // Cada compra se une al almaingr por su CODMOV (y su NORDEN va como NREG)
        $factura = $asiento->where('CODMOV', $almaingr['F001']['CODMOV']);
        // El IGV a la 40111 (o la de movimiento que empieza así en el plan contable, como la 401111 del PCGE)
        $this->assertSame([['13', '63691', '1', 150.0, 94.0], ['13', '40111', '1', 27.0, null], ['13', '42121', '2', 177.0, null]],
            $factura->where('TCOMP', '13')->map(fn ($l) => [$l['TCOMP'], substr($l['CTA'], 0, 5) === '40111' ? '40111' : $l['CTA'], $l['SIGNO'], $l['IMPORTE'], $l['CCOSTO'] ?: null])->values()->all());
        $pago = $factura->where('TCOMP', '11')->values();
        $this->assertSame([['42121', '1'], ['10411', '2']], $pago->map(fn ($l) => [$l['CTA'], $l['SIGNO']])->all(), 'Por banco: diario 11.');
        $this->assertSame(['OP-778899', '03', $almaingr['F001']['NORDEN'], 'AU'], [$pago[0]['CHEQUE'], $pago[0]['MPAGO'], $pago[0]['NREG'], $pago[0]['ORIGEN']]);
        $credito = $asiento->where('CODMOV', $almaingr['FX02']['CODMOV']);
        $this->assertSame(['13'], $credito->pluck('TCOMP')->unique()->values()->all(), 'Al crédito no hay pago todavía, y el 99 no sale.');
        // Cada asiento cuadra
        foreach ($asiento->groupBy(fn ($l) => $l['CODMOV'].$l['TCOMP']) as $grupo) {
            $this->assertEquals($grupo->where('SIGNO', '1')->sum('IMPORTE'), $grupo->where('SIGNO', '2')->sum('IMPORTE'));
        }
    }

    public function test_las_ventas_del_mes_en_un_voucher_de_provision_y_otro_de_cobranza(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $venta = fn (string $num, string $doc, string $cliente, string $grav, string $igv, string $total) => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|01|F001|{$num}||6|{$doc}|{$cliente}|0.00|{$grav}|0.00|{$igv}|0.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|{$total}|PEN|1.000|||||||1";
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            $venta('8067', '20100070970', 'CLIENTE LIMA SAC', '100.00', '18.00', '118.00'),
            $venta('8068', '20607721956', 'SANTA MARIA CAPITAL S.A.C.', '50.00', '9.00', '59.00'),
        ]);
        $this->from(route('sire.ventas.detalle', ['periodo' => '202605']))
            ->post(route('sire.dbf.aplicar'), ['libro' => 'ventas', 'periodo' => '202605', 'ctacargo' => '12131', 'ctaabono' => '70111'])->assertSessionHas('success');
        $this->postJson(route('sire.dbf.guardar'), ['libro' => 'ventas', 'periodo' => '202605', 'clave' => '20607721956|01|F001|8068', 'fpago' => '02'])->assertOk();

        $zip = $this->asientos('ventas');
        $this->assertSame(['tienfact.dbf', 'voucher.dbf', 'voucher.fpt', 'asiento5.dbf'], array_keys($zip));
        $vouchers = collect($zip['voucher.dbf'])->keyBy('TCOMP');
        $this->assertSame(['0001', '052026', '052026', 177.0, 177.0], [$vouchers['12']['NCOMP'], $vouchers['12']['NORDEN'], $vouchers['12']['CODMOV'], $vouchers['12']['DEBE'], $vouchers['12']['HABER']]);
        $this->assertSame(['CO052026', 118.0], [$vouchers['08']['CODMOV'], $vouchers['08']['DEBE']], 'Solo la venta al contado se cobra.');
        $this->assertStringContainsString('VENTAS DEL MES 05/2026', $zip['voucher.fpt'], 'La glosa va en el .fpt del voucher.');

        $lineas = collect($zip['asiento5.dbf']);
        $this->assertSame([['12131', '1', 118.0], ['70111', '2', 100.0], ['40111', '2', 18.0]],
            $lineas->where('TCOMP', '12')->where('NDOC', '000000008067')->map(fn ($l) => [substr($l['CTA'], 0, 5) === '40111' ? '40111' : $l['CTA'], $l['SIGNO'], $l['IMPORTE']])->values()->all());
        $this->assertSame([['10101', '1'], ['12131', '2']], $lineas->where('TCOMP', '08')->map(fn ($l) => [$l['CTA'], $l['SIGNO']])->values()->all(), 'Cobranza: caja al Debe, cliente al Haber.');

        // Cada archivo también se baja suelto, igual al del ZIP
        $suelto = $this->get(route('sire.dbf.asientos', ['ventas', 'periodo' => '202605', 'archivo' => 'asiento5.dbf']))->assertOk()
            ->assertDownload("asiento5_{$ruc}_202605.dbf");
        $this->assertEquals($zip['asiento5.dbf'], Dbf::leer($suelto->streamedContent()));
        $this->get(route('sire.dbf.asientos', ['ventas', 'periodo' => '202605', 'archivo' => 'otro.dbf']))->assertNotFound();
    }

    public function test_las_compras_en_dolares_van_en_dolares_con_su_tc_y_se_comparan_con_su_xml(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('22/05/2026', '01', 'F001', '1', '20553510661', 'LLAMA PE SA', ['base_dg' => 100, 'igv_dg' => 18, 'total' => 118]),
            $this->compra('27/05/2026', '01', 'F581', '8323900', '20100041953', 'RIMAC SEGUROS', ['base_dg' => 194.98, 'igv_dg' => 35.09, 'total' => 230.07], ['', '', '', ''], 'USD', '3.446'),
        ]);
        // Sus XML: el de LLAMA dice 118.10 (10 céntimos más que lo que se lleva)
        $this->xmlCompra('20553510661', 'F001', '1', 'PEN', 118.10);
        $this->xmlCompra('20100041953', 'F581', '8323900', 'USD', 230.07);
        $clave = '20100041953|01|F581|8323900';

        // Los totales de la pantalla van en soles: la de dólares con su tipo de cambio (230.07 × 3.446 = 792.82)
        $pantalla = $this->get(route('sire.detalle', ['periodo' => '202605']))->assertOk()->assertSee('US$ DÓLARES · TC 3.446', false)
            ->assertSee('💳 Cancelación')->assertSee('F. pago')->assertSee('C. costo')
            ->assertSee('En dólares')->assertSee('Distinto al XML')->assertSee('Buscar número, RUC o nombre')->assertSee('Factura (2)');
        $this->assertEquals(round(118 + 792.82, 2), $pantalla->viewData('totales')['total']);
        $this->assertSame([1, 1], [$pantalla->viewData('totales')['en_dolares'], $pantalla->viewData('totales')['distinto_xml']]);
        $this->assertEquals(-0.10, collect($pantalla->viewData('dbf'))->firstWhere('serie', 'F001')['xml_dif']);

        // En el .dbf va en dólares con su tipo de cambio (el sistema contable la pasa a soles)
        $filas = collect($this->dbf('compras')[1])->keyBy('SERIEDOC');
        $this->assertEquals([230.07, 3.446, 'US$'], [(float) $filas['F581']['TOTAL'], (float) $filas['F581']['TC'], trim($filas['F581']['MONEDA'])]);
        $this->assertSame('S/', trim($filas['F001']['MONEDA']));

        // Si se escribieron en soles, se vuelven a pasar a dólares (como su XML): nunca baja convertida dos veces
        $r = $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => $clave,
            'montos' => ['base_dng' => 671.90, 'igv_dng' => 120.92, 'total' => 792.82]])->assertOk();
        $this->assertEquals([792.82, 0.0, 230.07], [$r->json('de_soles'), $r->json('xml_dif'), $r->json('montos.total')]);
        $filas = collect($this->dbf('compras')[1])->keyBy('SERIEDOC');
        $this->assertEquals([194.98, 35.09, 230.07, 3.446, 'US$'], [(float) $filas['F581']['ONG'], (float) $filas['F581']['IGV_3'], (float) $filas['F581']['TOTAL'],
            (float) $filas['F581']['TC'], trim($filas['F581']['MONEDA'])]);
    }

    public function test_si_sunat_trae_en_soles_una_compra_en_dolares_se_muestra_en_dolares_como_su_xml(): void
    {
        Storage::fake();
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('27/05/2026', '01', 'F581', '8323900', '20100041953', 'RIMAC SEGUROS', ['base_dng' => 671.90, 'igv_dng' => 120.92, 'total' => 792.82], ['', '', '', ''], 'USD', '3.446'),
        ]);
        $this->xmlCompra('20100041953', 'F581', '8323900', 'USD', 230.07);

        $pantalla = $this->get(route('sire.detalle', ['periodo' => '202605']))->assertOk()->assertSee('venía en S/ 792.82');
        $c = $pantalla->viewData('dbf')[0];
        $this->assertEquals([194.98, 35.09, 230.07, 0.0, 0.0], [$c['montos']['base_dng'], $c['montos']['igv_dng'], $c['montos']['total'], $c['diferencia'], $c['xml_dif']]);
        $this->assertEquals(792.82, $pantalla->viewData('totales')['total']);
        $fila = Dbf::leer($this->get(route('sire.dbf.descargar', ['compras', 'periodo' => '202605']))->assertOk()->getContent())[0];
        $this->assertEquals([230.07, 3.446, 'US$'], [(float) $fila['TOTAL'], (float) $fila['TC'], trim($fila['MONEDA'])]);
    }

    private function xmlCompra(string $emisor, string $serie, string $numero, string $moneda, float $total): void
    {
        DB::table('compras_xml')->insert(['IdEmpresa' => $this->usuario->IdEmpresa, 'ruc_emisor' => $emisor, 'tipo' => '01', 'serie' => $serie,
            'numero' => $numero, 'fecha' => '2026-05-22', 'moneda' => $moneda, 'total' => $total, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_el_registro_de_ventas_con_miles_de_comprobantes_se_imprime_sin_acabar_la_memoria(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $filas = array_map(fn ($n) => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|03|B001|{$n}||1|45678912|JUAN PEREZ|0.00|100.00|0.00|18.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|118.00|PEN|1.000|||||||1",
            range(1, 1500));
        $this->propuesta(Sire::VENTAS, self::RVIE, $filas);

        $pdf = $this->get(route('sire.dbf.imprimir', ['ventas', 'periodo' => '202605']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('registro_ventas_202605.pdf', $pdf->headers->get('Content-Disposition'));
    }

    public function test_un_mes_con_muchas_ventas_se_ve_por_paginas_y_el_filtro_abarca_todo_el_mes(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        // 700 boletas; la 650 no cuadra (su total no es base + IGV)
        $filas = array_map(fn ($n) => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|03|B001|{$n}||1|45678912|JUAN PEREZ|0.00|100.00|0.00|18.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|"
            .($n === 650 ? '150.00' : '118.00').'|PEN|1.000|||||||1', range(1, 700));
        $this->propuesta(Sire::VENTAS, self::RVIE, $filas);

        $this->get(route('sire.ventas.detalle', ['periodo' => '202605']))->assertOk()
            ->assertSee('Página 1 de 3')->assertSee('B001-1<', false)->assertDontSee('B001-650<', false);
        $this->get(route('sire.ventas.detalle', ['periodo' => '202605', 'filtro' => 'descuadre']))->assertOk()
            ->assertSee('B001-650<', false)->assertDontSee('B001-1<', false)->assertDontSee('Página 1 de');
    }

    public function test_ventas_con_sus_cuentas_en_tienfact(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $venta = fn (string $tipo, string $serie, string $num, string $doc, string $cliente, string $exo, string $grav, string $igv, string $total, string $estado = '1', string $tipoDoc = '6') => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|{$tipo}|{$serie}|{$num}||{$tipoDoc}|{$doc}|{$cliente}|0.00|{$grav}|0.00|{$igv}|0.00|{$exo}|0.00|0.00|0.00|0.00|0.00|0.00|{$total}|PEN|1.000|||||||{$estado}";
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            $venta('01', 'F001', '8066', '20607721956', 'SANTA MARIA CAPITAL S.A.C.', '50.00', '0.00', '0.00', '50.00'),
            $venta('01', 'F001', '8067', '20100070970', 'CLIENTE LIMA SAC', '0.00', '100.00', '18.00', '118.00'),
            $venta('03', 'B001', '15', '45678912', 'JUAN PEREZ', '20.00', '0.00', '0.00', '20.00', '1', '1'),
        ]);
        $this->from(route('sire.dbf', ['libro' => 'ventas', 'periodo' => '202605']))
            ->post(route('sire.dbf.aplicar'), ['libro' => 'ventas', 'periodo' => '202605', 'ctacargo' => '1212', 'ctaabono' => '70001', 'ctacance' => '1011'])->assertSessionHas('success');

        // El registro para imprimir: solo la cabecera con montos y cuentas
        $pdf = $this->get(route('sire.dbf.imprimir', ['ventas', 'periodo' => '202605']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->from(route('sire.dbf', ['libro' => 'ventas', 'periodo' => '202604']))
            ->get(route('sire.dbf.imprimir', ['ventas', 'periodo' => '202604']))->assertSessionHas('error');

        [, $filas] = $this->dbf('ventas');
        $this->assertCount(3, $filas);
        // TIPO_2: tipo de documento del cliente (6 = RUC, 1 = DNI)
        $this->assertSame(['6', '6', '1'], array_column($filas, 'TIPO_2'));
        $f = $filas[0];
        $this->assertSame(['01F0018066', 5.0, '1', '01', 'F001', '000000008066', '20607721956', 'FACTURA', 'SANTA MARIA CAPITAL S.A.C.', 'SANTA MARI', 50.0, 50.0, 'S/', '1212', '70001'],
            [$f['CODMOV'], $f['NUM_MES'], $f['ID'], $f['COD_DOC'], $f['SERIEDOC'], $f['NUM_DOC'], $f['RUC'], $f['DES_DOC'], $f['NOTA'], $f['NOMBRE'], $f['EXONERADA'], $f['TOTAL'], $f['MONEDA'], $f['CTACARGO'], $f['CTAABONO']]);
        $this->assertSame('1011', $f['NUMERO'], 'En ventas la cuenta de cancelación va en el campo NUMERO.');
        $this->assertSame([100.0, 18.0, 118.0], [$filas[1]['GRAVADA'], $filas[1]['IGV'], $filas[1]['TOTAL']]);
        $this->assertSame(['01', 50.0], [$f['FPAGO'], $f['IMPOPAGO']], 'Al contado lo cobrado (IMPOPAGO) es el total.');
        $this->assertSame(['08', '2026-05-30', '1011'], [$f['MPAGO'], $f['FEPAGO'], $f['CTACANCE']], 'La cancelación va en los mismos campos que en compras.');

        // Al crédito: todavía no se cobró (IMPOPAGO en 0 y sin cuenta de cancelación)
        $this->from(route('sire.dbf', ['libro' => 'ventas', 'periodo' => '202605']))
            ->post(route('sire.dbf.aplicar'), ['libro' => 'ventas', 'periodo' => '202605', 'fpago' => '02'])->assertSessionHas('success');
        [, $filas] = $this->dbf('ventas');
        $this->assertSame(['02', 0.0, '', '', null, ''], [$filas[0]['FPAGO'], $filas[0]['IMPOPAGO'], $filas[0]['NUMERO'], $filas[0]['MPAGO'], $filas[0]['FEPAGO'], $filas[0]['CTACANCE']]);
    }

    public function test_una_venta_en_dolares_va_en_dolares_con_su_tc_aunque_sunat_la_traiga_en_soles(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        // SUNAT la trae ya en soles (S/ 792.82 = US$ 230.07 × 3.446) y su XML dice US$ 230.07
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|01|F001|9001||6|20100070970|CLIENTE LIMA SAC|0.00|671.90|0.00|120.92|0.00|0.00|0.00|0.00|0.00|0.00|0.00|0.00|792.82|USD|3.446|||||||1",
        ]);
        DB::table('ventas_xml')->insert(['IdEmpresa' => $ruc, 'doc_cliente' => '20100070970', 'tipo' => '01', 'serie' => 'F001', 'numero' => '9001',
            'fecha' => '2026-05-30', 'moneda' => 'USD', 'igv' => 35.09, 'total' => 230.07, 'created_at' => now(), 'updated_at' => now()]);

        [, $filas] = $this->dbf('ventas');
        $f = $filas[0];
        $this->assertEquals([194.98, 35.09, 230.07, 3.446, 'US$'], [(float) $f['GRAVADA'], (float) $f['IGV'], (float) $f['TOTAL'], (float) $f['TC'], trim($f['MONEDA'])]);
    }

    public function test_las_ventas_en_dolares_que_sunat_da_en_soles_salen_en_dolares_aunque_no_tengan_xml(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $fila = fn (string $tipo, string $num, string $grav, string $dscto, string $igv, string $dsctoIgv, string $total, string $tc, string $ref = '|||', string $moneda = 'USD') => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|{$tipo}|E001|{$num}||6|20100070970|CLIENTE LIMA SAC|0.00|{$grav}|{$dscto}|{$igv}|{$dsctoIgv}|0.00|0.00|0.00|0.00|0.00|0.00|0.00|{$total}|{$moneda}|{$tc}|{$ref}||1|1";
        // Como las da el RVIE de verdad: dice USD, pero los importes ya están en soles
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            $fila('01', '724', '622.87', '0', '112.13', '0', '735', '3.465'),
            $fila('01', '718', '1121.66', '0', '201.91', '0', '1323.56', '3.465'),
            $fila('08', '20', '141.97', '0', '25.55', '0', '167.53', '3.467', '30/04/2026|01|E001|688'),
            $fila('07', '45', '-345.4', '0', '-62.19', '0', '-407.59', '3.404', '15/05/2026|01|E001|703'),   // parcial, del mes
            $fila('07', '42', '0', '-647.69', '0', '-116.58', '-764.27', '3.467', '30/04/2026|01|E001|684'),   // de un mes anterior
            $fila('01', '800', '100', '0', '18', '0', '118', '1.000', '|||', 'PEN'),
        ]);

        $filas = collect($this->dbf('ventas')[1])->mapWithKeys(fn ($f) => [$f['COD_DOC'].'-'.(int) $f['NUM_DOC'] => [(float) $f['GRAVADA'], (float) $f['IGV'], (float) $f['TOTAL'], trim($f['MONEDA'])]]);

        $this->assertEquals([179.76, 32.36, 212.12, 'US$'], $filas['01-724']);
        $this->assertEquals([323.71, 58.27, 381.98, 'US$'], $filas['01-718']);
        $this->assertEquals([40.95, 7.37, 48.32, 'US$'], $filas['08-20']);
        $this->assertEquals([101.47, 18.27, 119.74, 'US$'], $filas['07-45'], 'La nota de crédito va en positivo: el sistema contable la resta por su tipo.');
        $this->assertEquals([186.81, 33.63, 220.44, 'US$'], $filas['07-42']);
        $this->assertEquals([100.0, 18.0, 118.0, 'S/'], $filas['01-800'], 'Las ventas en soles no se tocan.');

        // Pasarlas a dólares no hace que la auditoría diga que se cambiaron a mano
        $auditoria = SireAuditoria::calcular('ventas', SireDbf::delPeriodo($ruc, 'ventas', '202605')['comprobantes']);
        $this->assertStringNotContainsString('se cambiaron los montos a mano', json_encode($auditoria, JSON_UNESCAPED_UNICODE));
    }

    public function test_al_editar_una_venta_en_dolares_queda_en_dolares(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|01|E001|724||6|20100070970|CLIENTE LIMA SAC|0|622.87|0|112.13|0|0|0|0|0|0|0|0|735|USD|3.465|||||||1",
        ]);
        $guardar = fn (float $grav, float $igv, float $total) => $this->postJson(route('sire.dbf.guardar'), ['libro' => 'ventas', 'periodo' => '202605',
            'clave' => '20100070970|01|E001|724', 'montos' => ['gravada' => $grav, 'igv' => $igv, 'total' => $total]])->assertOk()->json('montos.total');

        $this->assertEquals(212.12, $guardar(179.76, 32.36, 212.12), 'Escrito en dólares: no se vuelve a convertir.');
        $this->assertEquals(236.0, $guardar(200, 36, 236));
        $this->assertEquals(212.12, $guardar(622.87, 112.13, 735), 'Escrito en soles: se pasa a dólares.');
    }

    public function test_ventas_con_detalle_editables_y_tienfact_como_lo_guarda_el_sistema_contable(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $venta = fn (string $num, string $doc, string $cliente, string $exo, string $grav, string $igv, string $total) => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|01|F001|{$num}||6|{$doc}|{$cliente}|0.00|{$grav}|0.00|{$igv}|0.00|{$exo}|0.00|0.00|0.00|0.00|0.00|0.00|{$total}|PEN|1.000|||||||1";
        $this->propuesta(Sire::VENTAS, self::RVIE, [
            $venta('8066', '20607721956', 'SANTA MARIA CAPITAL S.A.C.', '50.00', '0.00', '0.00', '50.00'),
            $venta('8067', '20100070970', 'CLIENTE LIMA SAC', '0.00', '100.00', '18.00', '118.00'),
        ]);

        // El XML de una venta propia se guarda; el de una compra (lo emitió otro) no
        $propia = str_replace(['20553510661', 'LLAMA PE SA'], [$ruc, 'MI EMPRESA'], CompraXmlTest::factura('20100070970', 'F001-00008067', 'SERVICIO DE INSTALACION'));
        $this->from(route('sire.ventas.detalle', ['periodo' => '202605']))->post(route('sire.ventas.detalle.subir'), ['archivos' => [
            UploadedFile::fake()->createWithContent('venta.xml', $propia), UploadedFile::fake()->createWithContent('compra.xml', CompraXmlTest::factura($ruc)),
        ]])->assertSessionHas('success', fn ($m) => str_contains($m, '1 venta(s)') && str_contains($m, '1 no los emitió'));
        $this->get(route('sire.ventas.detalle', ['periodo' => '202605']))->assertOk()
            ->assertSee('SERVICIO DE INSTALACION')->assertSee('CLIENTE LIMA SAC')->assertSee('⬇ tienfact.dbf')->assertSee('⬇ voucher.dbf')->assertSee('⬇ asiento5.dbf');
        $this->get(route('sire.ventas.pdf', DB::table('ventas_xml')->value('id')))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // Todas las ventas del mes con XML en un solo PDF (aquí, la única que lo tiene)
        $mes = $this->get(route('sire.ventas.pdf_mes', ['periodo' => '202605']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, preg_match_all('#/Type\s*/Page\b(?!s)#', $mes->getContent()));

        // Los montos de una venta se editan; el IGV tiene que ir con su base gravada
        $guardar = fn (array $montos) => $this->postJson(route('sire.dbf.guardar'), ['libro' => 'ventas', 'periodo' => '202605', 'clave' => '20100070970|01|F001|8067', 'montos' => $montos])->assertOk();
        $this->assertNotNull($guardar(['exonerada' => 100, 'igv' => 18, 'total' => 118])->json('alerta'));
        $this->assertNull($guardar(['gravada' => 100, 'igv' => 18, 'total' => 118])->json('alerta'));

        // Como lo guarda el sistema contable: los montos en cero (no vacíos), ANULADA 0 y TIPO_10 vacío
        [, $filas] = $this->dbf('ventas');
        [$exonerada, $gravada] = $filas;
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 50.0, 0.0, 50.0, 0.0, ''],
            [$exonerada['GRAVADA'], $exonerada['IGV'], $exonerada['TBRUTO'], $exonerada['TNETO'], $exonerada['EXONERADA'], $exonerada['IBOLSAS'], $exonerada['TOTAL'], $exonerada['ANULADA'], $exonerada['TIPO_10']]);
        $this->assertSame([100.0, 18.0, 0.0, 118.0], [$gravada['GRAVADA'], $gravada['IGV'], $gravada['EXONERADA'], $gravada['TOTAL']]);
    }

    public function test_lo_revisado_pasa_al_registro_de_compras_y_ventas_con_su_asiento(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('22/05/2026', '01', 'F001', '134277', '20553510661', 'LLAMA PE SA', ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177]),
            $this->compra('13/05/2026', '07', 'FC02', '152', '20601312710', 'CONSORCIO FLUVIAL DEL AMAZONAS', ['ng' => -160, 'total' => -160], ['22/04/2026', '01', 'FE02', '5907']),
            // Una factura de abril que el SIRE trae en mayo: se anota en mayo
            $this->compra('28/04/2026', '01', 'FX02', '3444', '20603067534', 'INVERSIONES FU YUAN S.A.C.', ['ng' => 42, 'total' => 42]),
        ]);
        $guardar = fn (string $clave, array $datos) => $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => $clave] + $datos)->assertOk();
        $guardar('20553510661|01|F001|134277', ['ctacargo' => '6365', 'ccosto' => '94']);
        $guardar('20603067534|01|FX02|3444', ['ctacargo' => '99999']);

        $this->from(route('sire.dbf', ['periodo' => '202605']))->post(route('sire.dbf.registrar', ['compras', 'periodo' => '202605']))->assertSessionHas('success');
        $reg = DB::table('conta_registros')->where('IdEmpresa', $ruc)->where('tipo', 'COMPRA')->get()->keyBy('numero');
        $this->assertCount(3, $reg);
        $this->assertSame(['6365', 150.0, 27.0, 177.0, '202605'], [$reg['134277']->cuenta, (float) $reg['134277']->base, (float) $reg['134277']->igv, (float) $reg['134277']->total, $reg['134277']->periodo]);
        $this->assertSame(['07', 160.0, 160.0], [$reg['152']->tdocod, (float) $reg['152']->no_gravado, (float) $reg['152']->total], 'La nota de crédito en positivo: el registro la asienta al revés.');
        $this->assertSame(['2026-04-28', '202605', '601111'], [substr($reg['3444']->fecha, 0, 10), $reg['3444']->periodo, $reg['3444']->cuenta],
            'Fecha del comprobante, anotada en el mes del SIRE; su cuenta no está en el plan: va la de compras.');

        // Cada comprobante con su asiento, que cuadra
        foreach ($reg as $r) {
            $asiento = DB::table('conta_asientos')->where('ref_tabla', 'conta_registros')->where('ref_id', $r->id)->where('subdiario', '11')->first();
            $this->assertNotNull($asiento);
            $sumas = DB::table('conta_asiento_detalle')->where('asiento_id', $asiento->id)->selectRaw('SUM(debe) d, SUM(haber) h')->first();
            $this->assertEquals((float) $sumas->d, (float) $sumas->h);
        }

        // Al contado (como viene del SIRE): también su pago, como en «Ver asiento»
        $this->assertSame('CONTADO', $reg['134277']->condicion);
        $this->assertTrue(DB::table('conta_asientos')->where('ref_tabla', 'conta_registros')->where('ref_id', $reg['134277']->id)->where('subdiario', '01')->exists());

        // Pasarlo otra vez no duplica nada
        $this->from(route('sire.dbf', ['periodo' => '202605']))->post(route('sire.dbf.registrar', ['compras', 'periodo' => '202605']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '3 ya estaban registrados'));
        $this->assertSame(3, DB::table('conta_registros')->where('IdEmpresa', $ruc)->where('tipo', 'COMPRA')->count());
    }

    public function test_las_ventas_del_sire_pasan_al_registro_de_ventas(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $venta = fn (string $num, string $exo, string $grav, string $igv, string $total, string $estado = '1') => "{$ruc}|WILCAT|202605|CAR|30/05/2026|30/05/2026|01|F001|{$num}||6|20607721956|SANTA MARIA CAPITAL S.A.C.|0.00|{$grav}|0.00|{$igv}|0.00|{$exo}|0.00|0.00|0.00|0.00|0.00|0.00|{$total}|PEN|1.000|||||||{$estado}";
        $this->propuesta(Sire::VENTAS, self::RVIE, [$venta('8066', '50.00', '0.00', '0.00', '50.00'), $venta('8067', '0.00', '100.00', '18.00', '118.00'),
            $venta('8068', '0.00', '0.00', '0.00', '0.00', '2')]);

        $this->from(route('sire.dbf', ['libro' => 'ventas', 'periodo' => '202605']))->post(route('sire.dbf.registrar', ['ventas', 'periodo' => '202605']))->assertSessionHas('success');
        $reg = DB::table('conta_registros')->where('IdEmpresa', $ruc)->where('tipo', 'VENTA')->get()->keyBy('numero');
        $this->assertCount(2, $reg, 'El anulado no se registra.');
        $this->assertSame([0.0, 50.0, '6', '20607721956'], [(float) $reg['8066']->base, (float) $reg['8066']->no_gravado, $reg['8066']->doc_tipo, $reg['8066']->doc_num]);
        $this->assertSame([100.0, 18.0, 118.0], [(float) $reg['8067']->base, (float) $reg['8067']->igv, (float) $reg['8067']->total]);
    }

    /** Una factura que SUNAT aún no tiene: se agrega a mano y va como las demás, sin repetirse nunca */
    public function test_agregar_a_mano_una_compra_que_sunat_aun_no_tiene(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::COMPRAS, self::RCE, [
            $this->compra('22/05/2026', '01', 'F001', '134277', '20553510661', 'LLAMA PE SA', ['base_dg' => 150, 'igv_dg' => 27, 'total' => 177]),
        ]);
        $factura = ['libro' => 'compras', 'periodo' => '202605', 'tipo' => '01', 'serie' => 'f005', 'numero' => '00099', 'fecha' => '2026-05-30',
            'ruc' => '20100070970', 'nombre' => 'supermercados peruanos', 'montos' => ['base_dg' => 100, 'igv_dg' => 18]];
        $agregar = fn (array $cambios = []) => $this->postJson(route('sire.dbf.agregar'), array_replace($factura, $cambios));

        $id = (int) $agregar()->assertOk()->json('id');
        $mayo = collect(SireDbf::delPeriodo($ruc, 'compras', '202605')['comprobantes'])->keyBy('clave');
        $manual = $mayo['20100070970|01|F005|99'];
        $this->assertSame([$id, 'SUPERMERCADOS PERUANOS', 118.0, false, 0.0, null], [$manual['manual'], $manual['nombre'], $manual['montos']['total'], $manual['excluido'], $manual['diferencia'], $manual['alerta']]);
        $this->get(route('sire.dbf', ['libro' => 'compras', 'periodo' => '202605']))->assertOk()->assertSee('MANUAL')->assertSee('SUPERMERCADOS PERUANOS');

        // Se le ponen cuentas como a cualquiera y va al .dbf y al CONCAR con detalle
        $this->postJson(route('sire.dbf.guardar'), ['libro' => 'compras', 'periodo' => '202605', 'clave' => $manual['clave'], 'ctacargo' => '6011'])->assertOk();
        [, $filas] = $this->dbf('compras');
        $fila = collect($filas)->firstWhere('SERIEDOC', 'F005');
        $this->assertSame(['000000000099', 100.0, 18.0, 118.0, '6011'], [$fila['NUMDOC'], $fila['OGYE'], $fila['IGV_1'], $fila['TOTAL'], $fila['CTACARGO']]);
        $this->assertArrayHasKey('20100070970|01|F005|99', collect(ComprasDetalle::conPropuesta($ruc, '202605')['comprobantes'])->keyBy(fn ($c) => "{$c['ruc']}|{$c['tipo']}|{$c['serie']}|{$c['numero']}"));

        // No se repite, no se agrega lo que ya está en la propuesta ni con fecha de un mes posterior, ni sin propuesta
        $agregar()->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'ya se agregó'));
        $agregar(['ruc' => '20553510661', 'serie' => 'F001', 'numero' => '134277'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'ya está en la propuesta'));
        $agregar(['numero' => '100', 'fecha' => '2026-06-01'])->assertStatus(422);
        $agregar(['numero' => '101', 'periodo' => '202604'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'propuesta'));
        $agregar(['numero' => '102', 'montos' => ['base_dg' => -5]])->assertStatus(422);

        // La nota de crédito se resta sola
        $agregar(['tipo' => '07', 'serie' => 'FC05', 'numero' => '7', 'montos' => ['no_gravado' => 20], 'ref_serie' => 'F005', 'ref_numero' => '99'])->assertOk();
        $nota = collect(SireDbf::delPeriodo($ruc, 'compras', '202605')['comprobantes'])->firstWhere('serie', 'FC05');
        $this->assertSame([-20.0, -20.0, 'F005'], [$nota['montos']['no_gravado'], $nota['montos']['total'], $nota['ref']['serie']]);

        // En junio SUNAT ya la trae: allí no se lleva (no entra dos veces)
        $this->propuesta(Sire::COMPRAS, self::RCE, [$this->compra('30/05/2026', '01', 'F005', '99', '20100070970', 'SUPERMERCADOS PERUANOS', ['base_dg' => 100, 'igv_dg' => 18, 'total' => 118])], '202606');
        $junio = collect(SireDbf::delPeriodo($ruc, 'compras', '202606')['comprobantes'])->firstWhere('serie', 'F005');
        $this->assertSame([true, '202605', null], [$junio['excluido'], $junio['yaManual'], $junio['manual']]);
        $this->get(route('sire.dbf', ['libro' => 'compras', 'periodo' => '202606']))->assertOk()->assertSee('Ya se agregó a mano en 05/2026');

        // Se borra con sus cuentas
        $this->postJson(route('sire.dbf.quitar_manual', $id))->assertOk();
        $this->assertNull(collect(SireDbf::delPeriodo($ruc, 'compras', '202605')['comprobantes'])->firstWhere('serie', 'F005'));
        $this->assertFalse(DB::table('sire_ajustes')->where('clave', '20100070970|01|F005|99')->where('periodo', '202605')->exists());
        $this->assertFalse(collect(SireDbf::delPeriodo($ruc, 'compras', '202606')['comprobantes'])->firstWhere('serie', 'F005')['excluido'], 'Borrado el manual, junio ya lo lleva.');
        $this->postJson(route('sire.dbf.quitar_manual', $id))->assertNotFound();
    }

    public function test_agregar_a_mano_una_venta_y_se_imprime(): void
    {
        Storage::fake();
        $ruc = $this->usuario->IdEmpresa;
        $this->propuesta(Sire::VENTAS, self::RVIE, []);
        $this->postJson(route('sire.dbf.agregar'), ['libro' => 'ventas', 'periodo' => '202605', 'tipo' => '03', 'serie' => 'B001', 'numero' => '45',
            'fecha' => '2026-05-10', 'ruc' => '0', 'nombre' => 'Clientes varios', 'montos' => ['gravada' => 50, 'igv' => 9]])->assertOk();
        $this->postJson(route('sire.dbf.agregar'), ['libro' => 'ventas', 'periodo' => '202605', 'tipo' => '12', 'serie' => 'T001', 'numero' => '1',
            'fecha' => '2026-05-10', 'ruc' => '0', 'nombre' => 'X', 'montos' => ['gravada' => 1]])->assertStatus(422);
        // La misma boleta otra vez, aunque con otro cliente: no se repite
        $this->postJson(route('sire.dbf.agregar'), ['libro' => 'ventas', 'periodo' => '202605', 'tipo' => '03', 'serie' => 'B001', 'numero' => '00045',
            'fecha' => '2026-05-10', 'ruc' => '45678912', 'nombre' => 'JUAN PEREZ', 'montos' => ['gravada' => 50, 'igv' => 9]])->assertStatus(422);

        [, $filas] = $this->dbf('ventas');
        $this->assertCount(1, $filas);
        $this->assertSame('03B00145', $filas[0]['CODMOV']);
        $this->assertSame(['B001', 50.0, 9.0, 59.0, false], [$filas[0]['SERIEDOC'], $filas[0]['GRAVADA'], $filas[0]['IGV'], $filas[0]['TOTAL'], (bool) $filas[0]['ANULADA']]);
        $this->get(route('sire.dbf.imprimir', ['ventas', 'periodo' => '202605']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('sire.ventas.detalle', ['periodo' => '202605']))->assertOk()->assertSee('MANUAL')->assertSee('Agregar comprobante');
    }

    public function test_ventas_avisa_los_correlativos_que_faltan(): void
    {
        $c = fn (string $tipo, string $serie, string $numero) => ['tipo' => $tipo, 'serie' => $serie, 'numero' => $numero];
        $faltan = SireDbf::correlativosFaltantes([$c('03', 'B001', '1'), $c('03', 'B001', '2'), $c('03', 'B001', '3'), $c('03', 'B001', '6'),
            $c('03', 'B001', '9'), $c('01', 'F001', '10'), $c('01', 'F001', '11'), $c('07', 'BC01', '5')]);

        $this->assertSame([['serie' => 'B001', 'tipo' => '03', 'faltan' => ['4–5', '7–8'], 'cantidad' => 4]], $faltan, 'Solo la serie con saltos; F001 y BC01 están completas.');
    }

    public function test_sin_permiso_del_registro_no_aparece_ni_se_puede(): void
    {
        $cajero = $this->usuario->replicate();
        $cajero->email = 'cajero'.uniqid().'@prueba.test';
        $cajero->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $cajero->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        $sire = DB::table('modulos')->where('mod_url', '/sire/compras')->value('mod_id');
        DB::table('modulos_usuario')->insert(['user_IdUsuario' => $cajero->IdUsuario, 'mod_id' => $sire]);
        DB::table('role_user')->where('user_IdUsuario', $cajero->IdUsuario)->update(['role_id' => 15]);

        $this->actingAs($cajero)->post(route('sire.dbf.registrar', ['compras', 'periodo' => '202605']))->assertForbidden();
    }
}

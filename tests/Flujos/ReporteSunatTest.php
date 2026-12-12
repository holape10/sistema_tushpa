<?php

namespace Tests\Flujos;

use App\Support\Contabilidad\RegistrosSunat;
use App\Support\Reportes;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Reporte SUNAT: código, serie y número por separado, ordenado así, y con los anulados (en 0) para que no falte ningún correlativo */
class ReporteSunatTest extends FlujoTestCase
{
    public function test_ordena_por_codigo_serie_y_numero_e_incluye_los_anulados_en_cero(): void
    {
        $juane = $this->producto('JUANE', 15, 50);
        $boleta1 = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '03'), 'PV');
        $factura = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 2]], '01', ['ccandi' => '20100070970', 'ccanom' => 'CLIENTE SAC']), 'PV');
        $anulada = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '03'), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $anulada)->update(['ccabaj' => now()]);
        $sucursal = (int) DB::table('cpe_cabecera')->where('IdCpe_cabecera', $boleta1)->value('id_empresa_negocio');

        $r = Reportes::generar('sunat', ['desde' => now()->toDateString(), 'hasta' => now()->toDateString(), 'sucursal' => $sucursal]);
        $numero = fn ($id) => str_pad((string) DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->value('numdoc'), 8, '0', STR_PAD_LEFT);

        $this->assertSame(['01', '03', '03'], array_column($r['filas'], 'codigo'));
        $this->assertSame([$numero($factura), $numero($boleta1), $numero($anulada)], array_column($r['filas'], 'numero'));
        $this->assertSame('ANULADO', $r['filas'][2]['sunat']);
        $this->assertEquals(0, $r['filas'][2]['total']);
        $this->assertEquals(45.0, array_sum(array_column($r['filas'], 'total')));
        $this->assertSame(['codigo', 'serie', 'numero'], array_slice(array_keys($r['columnas']), 2, 3));

        $soloAnulados = Reportes::generar('sunat', ['desde' => now()->toDateString(), 'hasta' => now()->toDateString(), 'sucursal' => $sucursal, 'estado_sunat' => 'ANULADO']);
        $this->assertSame([$numero($anulada)], array_column($soloAnulados['filas'], 'numero'));
    }

    public function test_registro_de_ventas_14_1_por_tipo_con_subtotales_anulados_y_sin_rechazados(): void
    {
        $juane = $this->producto('JUANE', 15, 50);
        $boleta = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '03'), 'PV');
        $factura = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 2]], '01'), 'PV');
        $anulada = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '03'), 'PV');
        $rechazada = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 3]], '03'), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $anulada)->update(['ccabaj' => now()]);
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $rechazada)->update(['est_sunat' => 'RECHAZADO']);
        VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '13'), 'PV');

        $r = RegistrosSunat::generar('ventas', (string) $this->usuario->IdEmpresa, now()->format('Y-m'));

        $this->assertSame(['TOTAL F', 'TOTAL BV'], array_column($r['bloques'], 'titulo'));
        $this->assertSame('PERIODO: OCTUBRE /2026', 'PERIODO: '.$r['periodo']);
        $this->assertSame(['100001', '100002', '100003'], array_column(array_merge(...array_column($r['bloques'], 'filas')), 'correl'));
        $boletas = $r['bloques'][1]['filas'];
        $this->assertSame(str_pad((string) $this->cabecera($boleta)->numdoc, 12, '0', STR_PAD_LEFT), $boletas[0]['numero']);
        $this->assertSame(['A N U L A D O', null], [$boletas[1]['nombre'], $boletas[1]['total']]);
        $this->assertEquals([30.0, 15.0, 45.0], [$r['bloques'][0]['totales']['total'], $r['bloques'][1]['totales']['total'], $r['totales']['total']]);

        $this->get(route('reportes.ver', ['registro-ventas', 'mes' => now()->format('Y-m')]))->assertOk()
            ->assertSee('FORMATO 14.1: REGISTRO DE VENTAS E INGRESOS')->assertSee('TOTAL BV')->assertSee('A N U L A D O')
            ->assertSee($this->cabecera($factura)->serdoc);
        $this->get(route('reportes.ver', ['registro-ventas', 'formato' => 'excel']))->assertOk()->assertDownload();
    }

    public function test_registro_de_compras_8_1_en_soles_y_en_la_columna_de_su_destino(): void
    {
        DB::table('compras_cabecera')->insert(['IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'tdocod' => '01',
            'com_doc_ser' => 'FFF1', 'com_doc_num' => '3677', 'prov_num' => '20100070970', 'com_fec' => now()->toDateString(), 'com_fec_ing' => now()->toDateString(),
            'mon_id' => 'USD', 'tip_cam' => 3.5, 'com_grav' => 100, 'igv_com' => 18, 'total_com' => 118, 'id_almacen' => $this->almacen,
            'est_compra' => 'Registrado', 'IdUsuario' => $this->usuario->IdUsuario]);
        $ruc = (string) $this->usuario->IdEmpresa;

        $fila = RegistrosSunat::generar('compras', $ruc, now()->format('Y-m'))['bloques'][0]['filas'][0];
        $this->assertEquals([350.0, 63.0, 413.0, null, '3.500'], [$fila['g1_bi'], $fila['g1_igv'], $fila['total'], $fila['g2_bi'], $fila['tc']]);
        $this->assertSame('000000003677', $fila['numero']);

        // Sucursal que vende exonerado (Amazonía): va en "destinadas a operaciones gravadas y a no gravadas"
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['tip_igv_pred' => '20']);
        $fila = RegistrosSunat::generar('compras', $ruc, now()->format('Y-m'))['bloques'][0]['filas'][0];
        $this->assertEquals([null, 350.0, 63.0], [$fila['g1_bi'], $fila['g2_bi'], $fila['g2_igv']]);

        $this->get(route('reportes.ver', 'registro-compras'))->assertOk()->assertSee('FORMATO 8.1: REGISTRO DE COMPRAS')->assertSee('Total Compra S/.');
    }

    public function test_registro_8_2_lleva_solo_las_compras_no_domiciliadas_y_sin_ellas_dice_sin_operaciones(): void
    {
        $ruc = (string) $this->usuario->IdEmpresa;
        $this->get(route('reportes.ver', 'registro-no-domiciliados'))->assertOk()->assertSee('FORMATO 8.2')->assertSee('SIN OPERACIONES')->assertSee('Total No Domiciliado S/.');
        $this->get(route('reportes.ver', ['registro-no-domiciliados', 'formato' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $proveedor = DB::table('proveedor')->insertGetId(['tdicod' => '0', 'prov_ruc' => 'US-998877', 'prov_raz' => 'ACME SUPPLY INC', 'prov_dir' => 'MIAMI, FLORIDA',
            'IdEmpresa' => $ruc, 'id_empresa_negocio' => $this->sucursal]);
        $compra = fn (string $tipo, string $num) => DB::table('compras_cabecera')->insert(['IdEmpresa' => $ruc, 'id_empresa_negocio' => $this->sucursal,
            'tdocod' => $tipo, 'com_doc_ser' => 'E001', 'com_doc_num' => $num, 'prov_id' => $proveedor, 'prov_num' => 'US-998877',
            'com_fec' => now()->toDateString(), 'com_fec_ing' => now()->toDateString(), 'mon_id' => 'USD', 'tip_cam' => 3.7, 'com_inaf' => 100, 'total_com' => 100,
            'id_almacen' => $this->almacen, 'est_compra' => 'Registrado', 'IdUsuario' => $this->usuario->IdUsuario]);
        $compra('91', '42');
        $compra('01', '43');

        $r = RegistrosSunat::generar('no_domiciliados', $ruc, now()->format('Y-m'));
        $fila = $r['bloques'][0]['filas'][0];
        $this->assertSame(1, $r['registros']);
        $this->assertEquals(['0', 'US-998877', 'ACME SUPPLY INC', 370.0, 370.0, 'USD', 'MIAMI, FLORIDA'],
            [$fila['doc_tipo'], $fila['doc'], $fila['nombre'], $fila['valor'], $fila['total'], $fila['moneda'], $fila['domicilio']]);
        // La no domiciliada no se repite en el 8.1
        $this->assertSame(['000000000043'], array_column(RegistrosSunat::generar('compras', $ruc, now()->format('Y-m'))['bloques'][0]['filas'], 'numero'));
    }
}

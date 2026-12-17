<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Support\Reportes;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Reportes «Ventas Detallado» (cada comprobante con sus productos) y «Ventas por Producto Detallado» (cada venta de cada producto) */
class ReportesDetalladosTest extends FlujoTestCase
{
    private function filtros(array $extra = []): array
    {
        return ['desde' => now()->toDateString(), 'hasta' => now()->toDateString(), 'sucursal' => $this->sucursal] + $extra;
    }

    public function test_cada_comprobante_lleva_sus_productos_y_los_anulados_no_salen(): void
    {
        $juane = $this->producto('JUANE', 15, 50);
        $cecina = $this->producto('CECINA', 20, 50);
        $primera = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 2], [$cecina, 1]], '03'), 'PV');
        VentaDirecta::registrar($this->usuario, $this->venta([[$cecina, 1]], '13'), 'PV');
        $anulada = VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 5]], '03'), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $anulada)->update(['ccabaj' => now()]);

        $r = Reportes::generar('ventas-detallado', $this->filtros());

        $grupos = array_values(array_filter($r['filas'], fn ($f) => isset($f['_grupo'])));
        $this->assertCount(2, $grupos);
        $serie = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $primera)->first(['serdoc', 'numdoc']);
        $this->assertStringContainsString('BOLETA '.$serie->serdoc.'-'.$serie->numdoc, $grupos[0]['_grupo']);
        $this->assertEquals(50.0, $grupos[0]['_grupo_total']);
        // Debajo de la boleta, sus 2 productos
        $this->assertSame(['JUANE', 'CECINA'], [$r['filas'][1]['producto'], $r['filas'][2]['producto']]);
        $this->assertEquals([2.0, 15.0, 30.0], [$r['filas'][1]['cantidad'], $r['filas'][1]['precio'], $r['filas'][1]['total']]);
        // Las cabeceras no se suman dos veces
        $this->assertEquals(70.0, $r['totales']['total']);
        $this->assertSame(['Comprobantes', 2], $r['resumen'][0]);

        $this->get(route('reportes.ver', ['ventas-detallado']))->assertOk()->assertSee('JUANE')->assertSee($serie->serdoc.'-'.$serie->numdoc);
        $this->get(route('reportes.ver', ['ventas-detallado', 'formato' => 'excel']))->assertOk()->assertDownload();
    }

    public function test_por_producto_detallado_busca_un_producto(): void
    {
        $juane = $this->producto('JUANE', 15, 50);
        $cecina = $this->producto('CECINA', 20, 50);
        VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 2], [$cecina, 1]], '03'), 'PV');
        VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 1]], '13'), 'PV');

        $r = Reportes::generar('ventas-producto-detalle', $this->filtros(['producto' => 'jua']));

        $this->assertSame(['JUANE', 'JUANE'], array_column($r['filas'], 'producto'));
        $this->assertSame(['BOLETA', 'N. VENTA'], array_column($r['filas'], 'tipo'));
        $this->assertEquals(45.0, $r['totales']['total']);
        $this->assertCount(3, Reportes::generar('ventas-producto-detalle', $this->filtros())['filas']);
    }

    /** Compra emitida un día e ingresada otro */
    private function compra(Producto $p, float $cantidad, string $emision, string $ingreso, float $factor = 1): void
    {
        $id = DB::table('compras_cabecera')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'tdocod' => '01',
            'com_doc_ser' => 'F001', 'com_doc_num' => (string) random_int(1, 99999), 'com_fec' => $emision, 'com_fec_ing' => $ingreso, 'mon_id' => 'PEN',
            'total_com' => 100, 'est_compra' => 'Registrado', 'id_almacen' => $this->almacen]);
        DB::table('compras_detalle')->insert(['com_cab_id' => $id, 'pro_id' => $p->IdProducto, 'cantidad' => $cantidad, 'factor' => $factor, 'total' => 100]);
    }

    public function test_ventas_por_ingreso_cuenta_lo_vendido_desde_que_llego_la_mercaderia(): void
    {
        $sandalia = $this->producto('SANDALIA', 15, 50);
        $bota = $this->producto('BOTA', 90, 5);
        $antes = VentaDirecta::registrar($this->usuario, $this->venta([[$sandalia, 7]]), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $antes)->update(['ccafem' => '2026-10-09']);
        VentaDirecta::registrar($this->usuario, $this->venta([[$sandalia, 10]]), 'PV');
        // Emitida en setiembre, llegó el 10 de octubre (2 cajas de 12); la otra se emitió en octubre y llegó antes
        $this->compra($sandalia, 2, '2026-09-20', '2026-10-10', 12);
        $this->compra($bota, 5, '2026-10-12', '2026-09-28');

        $r = Reportes::generar('ventas-ingreso', ['desde' => '2026-10-01', 'hasta' => '2026-10-30', 'sucursal' => $this->sucursal]);

        $this->assertCount(1, $r['filas']);
        $f = $r['filas'][0];
        $this->assertEquals(['2026-10-10', 'SANDALIA', 24.0, 10.0, 150.0, 33.0], [$f['ingreso'], $f['producto'], $f['entro'], $f['vendido'], $f['total'], $f['queda']]);
        foreach (['', 'excel', 'pdf'] as $formato) {
            $this->get(route('reportes.ver', ['ventas-ingreso', 'desde' => '2026-10-01', 'hasta' => '2026-10-30', 'formato' => $formato]))->assertOk();
        }
    }

    public function test_los_reportes_de_compras_se_pueden_ver_por_fecha_de_ingreso(): void
    {
        $sandalia = $this->producto('SANDALIA', 15, 50);
        $this->compra($sandalia, 2, '2026-09-20', '2026-10-10');
        $octubre = ['desde' => '2026-10-01', 'hasta' => '2026-10-30', 'sucursal' => $this->sucursal];

        foreach (['compras', 'compras-proveedor', 'compras-producto'] as $clave) {
            $this->assertCount(0, Reportes::generar($clave, $octubre)['filas'], $clave.' por emisión, como siempre');
            $this->assertCount(1, Reportes::generar($clave, $octubre + ['fecha_por' => 'ingreso'])['filas'], $clave.' por ingreso');
        }
    }
}

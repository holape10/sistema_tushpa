<?php

namespace Tests\Flujos;

use App\Support\Tenancy\CorreccionProductos;
use App\Support\Tenancy\VaciarProductos;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Corregir productos de una empresa con un Excel desde el panel: solo los que ya existen, por su código */
class CorreccionProductosTest extends FlujoTestCase
{
    private function csv(string $contenido): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'corr').'.csv';
        file_put_contents($ruta, $contenido);

        return $ruta;
    }

    public function test_revisa_y_luego_corrige_precio_nombre_costo_estado_y_stock(): void
    {
        $base = DB::getDatabaseName();
        $a = $this->producto('CASE A', 10);
        $b = $this->producto('CASE B', 20, 5);
        DB::table('productos')->where('IdProducto', $a->IdProducto)->update(['procod' => 'COD-A']);
        DB::table('productos')->where('IdProducto', $b->IdProducto)->update(['procod' => 'COD-B']);
        $leido = CorreccionProductos::leer($this->csv("Código,Nombre,Costo,Precio venta,Estado,Stock\n"
            ."cod-a,,,15,,\n"
            ."COD-B,CASE B ORIGINAL,3,,Inactivo,0\n"
            ."NO-EXISTE,,,9,,\n"
            ."COD-A,,,-1,,\n"), 'csv');

        $this->assertSame(['nombre', 'costo', 'precio', 'estado', 'stock'], $leido['columnas']);
        $this->assertCount(1, $leido['errores'], 'El precio negativo se omite.');
        // Revisar no cambia nada
        $rev = CorreccionProductos::revisar($base, $leido['filas']);
        $this->assertSame([2, 1, 1, 1, 1, 1], [$rev['resumen']['encontrados'], $rev['resumen']['precio'], $rev['resumen']['nombre'], $rev['resumen']['costo'],
            $rev['resumen']['estado'], $rev['resumen']['stock']]);
        $this->assertSame(['NO-EXISTE'], $rev['no_encontrados']);
        $this->assertEquals(10, DB::table('productos')->where('IdProducto', $a->IdProducto)->value('propun'));

        $total = DB::table('productos')->count();
        CorreccionProductos::aplicar($base, $leido['filas'], 'dueno@prueba.test', 'correccion.csv');

        $this->assertEquals(15, DB::table('productos')->where('IdProducto', $a->IdProducto)->value('propun'));
        $fb = DB::table('productos')->where('IdProducto', $b->IdProducto)->first();
        $this->assertSame(['CASE B ORIGINAL', 3.0, 20.0, 'Inactivo'], [$fb->pronom, (float) $fb->costo, (float) $fb->propun, $fb->proest], 'El precio vacío no se toca.');
        $this->assertEquals(0, DB::table('producto_stock')->where('IdProducto', $b->IdProducto)->sum('stock'), 'El stock se corrige con un inventario.');
        $this->assertSame('PANEL', DB::table('inventario_cabecera')->latest('inv_cab_id')->value('origen'));
        $this->assertSame($total, DB::table('productos')->count(), 'No crea productos.');
        $this->assertStringContainsString('PANEL TUSHPA', (string) DB::table('bitacora')->where('accion', 'producto.corregir_panel')->value('usuario'));
        // Aplicado, una segunda revisión ya no encuentra nada que cambiar
        $this->assertSame(0, array_sum(array_intersect_key(CorreccionProductos::revisar($base, $leido['filas'])['resumen'], array_flip(['precio', 'nombre', 'costo', 'estado', 'stock']))));
    }

    public function test_avisa_si_pondria_el_mismo_precio_a_muchos_y_exige_la_columna_codigo(): void
    {
        $csv = "Código,Precio venta\n";
        foreach (range(1, 60) as $n) {
            $p = $this->producto("MICA {$n}", 5 + $n);
            DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['procod' => "M{$n}"]);
            $csv .= "M{$n},352.36\n";
        }

        $rev = CorreccionProductos::revisar(DB::getDatabaseName(), CorreccionProductos::leer($this->csv($csv), 'csv')['filas']);

        $this->assertStringContainsString('mismo precio S/ 352.36 a 60 productos', (string) $rev['aviso']);
        $this->expectExceptionMessage('columna «Código»');
        CorreccionProductos::leer($this->csv("Nombre,Precio venta\nX,10\n"), 'csv');
    }

    public function test_borrar_todos_los_productos_deja_las_ventas_y_compras_y_saca_copia_antes(): void
    {
        $base = DB::getDatabaseName();
        $juane = $this->producto('JUANE', 15, 10);
        VentaDirecta::registrar($this->usuario, $this->venta([[$juane, 2]], '03'), 'PV');
        DB::table('compras_cabecera')->insert(['IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'tdocod' => '01',
            'com_doc_ser' => 'F001', 'com_doc_num' => '9', 'prov_num' => '20100070970', 'com_fec' => now()->toDateString(), 'com_fec_ing' => now()->toDateString(),
            'mon_id' => 'PEN', 'total_com' => 50, 'id_almacen' => $this->almacen, 'est_compra' => 'Registrado', 'IdUsuario' => $this->usuario->IdUsuario]);
        [$ventas, $detalle, $compras] = [DB::table('cpe_cabecera')->count(), DB::table('cpe_detalle')->count(), DB::table('compras_cabecera')->count()];
        $copias = [];
        VaciarProductos::$copiar = function ($b) use (&$copias) {
            $copias[] = $b;

            return 'copia.sql.gz';
        };

        try {
            $rev = VaciarProductos::revisar($base);
            $this->assertGreaterThan(0, $rev['borra']['productos']);
            $this->assertGreaterThan(0, $rev['borra']['movimientos_productos']);

            // Con una mesa abierta no se borra (sus líneas se quedarían sin producto)
            DB::table('pedidos')->insert(['id_empresa_negocio' => $this->sucursal, 'IdEmpresa' => $this->usuario->IdEmpresa, 'ped_est' => 'Aperturado', 'ped_tip' => 'SALON']);
            try {
                VaciarProductos::vaciar($base, 'dueno@prueba.test');
                $this->fail('Con pedidos abiertos no debe borrar.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('pedido(s) o mesa(s) abiertos', $e->getMessage());
            }
            $this->assertSame([], $copias);
            DB::table('pedidos')->update(['ped_est' => 'Cerrado']);

            $r = VaciarProductos::vaciar($base, 'dueno@prueba.test');
        } finally {
            VaciarProductos::$copiar = null;
        }

        $this->assertSame([$base], $copias, 'Saca la copia antes de borrar.');
        $this->assertSame('copia.sql.gz', $r['copia']);
        $this->assertSame([0, 0, 0], [DB::table('productos')->count(), DB::table('movimientos_productos')->count(), DB::table('producto_stock')->count()]);
        $this->assertSame([$ventas, $detalle, $compras], [DB::table('cpe_cabecera')->count(), DB::table('cpe_detalle')->count(), DB::table('compras_cabecera')->count()]);
        $this->assertSame('JUANE', DB::table('cpe_detalle')->latest('IdCpe_detalle')->value('cdedes'), 'La venta conserva el nombre del producto.');
        $this->assertTrue(DB::table('bitacora')->where('accion', 'producto.vaciar_panel')->exists());
    }
}

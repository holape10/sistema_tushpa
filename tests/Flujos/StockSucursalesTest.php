<?php

namespace Tests\Flujos;

use Illuminate\Support\Facades\DB;

/** Punto Venta: el vendedor ve en qué otra tienda de la empresa hay stock del producto */
class StockSucursalesTest extends FlujoTestCase
{
    /** Otra sucursal de la misma empresa con su almacén y un producto con ese stock */
    private function tienda(string $nombre, array $producto, float $stock): int
    {
        $sucursal = DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'nombre_comercial' => $nombre,
            'estado' => 'Activo', 'direccion' => 'JR. '.$nombre, 'telefono' => '965000111']);
        $almacen = DB::table('almacenes')->insertGetId(['descripcion' => 'ALMACEN '.$nombre, 'id_empresa_negocio' => $sucursal, 'predeterminado' => 1]);
        $cat = DB::table('categorias')->where('id_empresa_negocio', $this->sucursal)->first();
        $id = DB::table('productos')->insertGetId($producto + ['propun' => 4.5, 'proest' => 'Activo', 'promocion' => 0, 'umecod' => 'NIU',
            'cat_id' => $cat->cat_id, 'tip_pro_id' => $cat->tip_pro_id, 'subcat_id' => DB::table('subcategorias')->where('cat_id', $cat->cat_id)->value('subcat_id'),
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $sucursal]);
        DB::table('producto_stock')->insert(['IdProducto' => $id, 'id_almacen' => $almacen, 'id_empresa_negocio' => $sucursal, 'stock' => $stock, 'stock_inicial' => $stock]);

        return $sucursal;
    }

    private function soloEstaSucursal(): void
    {
        DB::table('empresa_negocios')->where('IdEmpresa', $this->usuario->IdEmpresa)->where('id_empresa_negocio', '<>', $this->sucursal)->update(['estado' => 'Inactivo']);
    }

    public function test_muestra_el_stock_en_las_otras_tiendas_por_codigo_o_por_nombre(): void
    {
        $this->soloEstaSucursal();
        $arroz = $this->producto('ARROZ COSTEÑO 5KG', 25, 0);
        $codigo = DB::table('productos')->where('IdProducto', $arroz->IdProducto)->value('procod');
        $this->tienda('BELEN', ['procod' => $codigo, 'pronom' => 'ARROZ COSTENO 5 KILOS'], 12);
        $this->tienda('PUNCHANA', ['procod' => 'OTRO-COD', 'pronom' => 'ARROZ COSTEÑO 5KG'], 3);
        $this->tienda('NAUTA', ['procod' => 'X1', 'pronom' => 'AZUCAR RUBIA'], 50);

        $r = $this->getJson(route('pv.stock_sucursales', $arroz->IdProducto))->assertOk();

        $this->assertSame(['BELEN', 'PUNCHANA'], array_column($r->json('sucursales'), 'sucursal'), 'Por código o por nombre exacto, la de más stock primero; la que no lo tiene no sale.');
        $this->assertEquals([12, 3], array_column($r->json('sucursales'), 'stock'));
        $this->assertSame('JR. BELEN', $r->json('sucursales.0.direccion'));
    }

    public function test_con_una_sola_sucursal_el_punto_venta_no_cambia(): void
    {
        $this->soloEstaSucursal();
        $this->get(route('pv.index'))->assertOk()->assertDontSee('stock-sucursales');

        $this->tienda('BELEN', ['procod' => 'A1', 'pronom' => 'AGUA'], 5);
        $this->get(route('pv.index'))->assertOk()->assertSee('stock-sucursales');
    }

    public function test_no_se_consulta_un_producto_de_otra_sucursal(): void
    {
        $this->soloEstaSucursal();
        $this->tienda('BELEN', ['procod' => 'A1', 'pronom' => 'AGUA'], 5);
        $ajeno = DB::table('productos')->where('pronom', 'AGUA')->where('id_empresa_negocio', '<>', $this->sucursal)->value('IdProducto');

        $this->getJson(route('pv.stock_sucursales', $ajeno))->assertNotFound();
    }

    public function test_si_vende_solo_con_stock_el_buscador_no_muestra_lo_agotado(): void
    {
        $hay = $this->producto('SANDALIA COVA 28', 15, 4);
        $agotado = $this->producto('SANDALIA COVA 37', 15, 0);
        $combo = $this->producto('SANDALIA COVA DUO', 28, 0);
        DB::table('productos')->where('IdProducto', $combo->IdProducto)->update(['promocion' => 6]);
        $buscar = fn (array $con) => array_column($this->getJson(route('pos.productos', $con))->assertOk()->json(), 'id');

        $this->assertCount(3, $buscar(['q' => 'sandalia']), 'Si vende sin stock se ve todo, como siempre.');

        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['control_stock' => 'productos']);
        $this->assertEqualsCanonicalizing([$hay->IdProducto, $combo->IdProducto], $buscar(['q' => 'sandalia']));
        $this->assertSame([$agotado->IdProducto], $buscar(['codigo' => $agotado->procod]), 'Con el lector llega, para avisar que no hay.');
        $this->get(route('pv.index'))->assertOk()->assertSee('soloConStock: true', false);
    }
}

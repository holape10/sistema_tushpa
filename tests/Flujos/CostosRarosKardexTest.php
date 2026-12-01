<?php

namespace Tests\Flujos;

use App\Support\KardexValorizado;
use Illuminate\Support\Facades\DB;

/** Costos absurdos en el kardex (un código de barras en el precio, datos de un sistema anterior) y el inventario valorizado */
class CostosRarosKardexTest extends FlujoTestCase
{
    private function movimiento(int $producto, string $tipo, float $cantidad, float $costo, string $fecha): int
    {
        return DB::table('movimientos_productos')->insertGetId(['IdProducto' => $producto, 'IdProducto_rel' => $producto, 'mov_tip' => $tipo,
            'cantidad' => $cantidad, 'costo' => $costo, 'id_empresa_negocio' => $this->sucursal, 'id_almacen' => $this->almacen,
            'fecha_mov' => $fecha, 'cod_tip_ope' => $tipo === 'I' ? '02' : '01', 'descripcion' => $tipo === 'I' ? 'COMPRA' : 'VENTA']);
    }

    private function costoPromedio(int $producto): float
    {
        return KardexValorizado::existencias($this->sucursal, $this->almacen, now()->toDateString())[$producto.'-'.$this->almacen]['costo'];
    }

    public function test_el_inventario_avisa_y_corrige_los_costos_absurdos_sin_tocar_los_normales(): void
    {
        $antena = $this->producto('ANTENA CONEJO', 6);
        $cable = $this->producto('CABLE HDMI', 10);
        DB::table('productos')->where('IdProducto', $antena->IdProducto)->update(['costo' => 99999999.99]);
        $absurdo = $this->movimiento($antena->IdProducto, 'I', 50, 99999999.99, '2026-01-10');
        $bueno = $this->movimiento($antena->IdProducto, 'I', 20, 2.5, '2026-01-11');
        $normal = $this->movimiento($cable->IdProducto, 'I', 10, 150, '2026-01-10');   // caro, pero no pasa 20 veces su precio

        $this->get(route('kardex.inventario'))->assertOk()->assertSee('con costos absurdos en el kardex')->assertSee('ANTENA CONEJO');

        $this->post(route('kardex.costos_raros'))->assertSessionHas('success');

        $this->assertEquals(2.5, (float) DB::table('movimientos_productos')->where('mov_pro_id', $absurdo)->value('costo'), 'Toma el último costo normal.');
        $this->assertEquals(2.5, (float) DB::table('movimientos_productos')->where('mov_pro_id', $bueno)->value('costo'));
        $this->assertEquals(150.0, (float) DB::table('movimientos_productos')->where('mov_pro_id', $normal)->value('costo'));
        $this->assertEquals(2.5, (float) DB::table('productos')->where('IdProducto', $antena->IdProducto)->value('costo'));
        $this->assertEquals(2.5, $this->costoPromedio($antena->IdProducto));
        $this->get(route('kardex.inventario'))->assertOk()->assertDontSee('con costos absurdos en el kardex');
    }

    public function test_la_compra_que_saca_el_stock_de_negativo_queda_a_su_costo(): void
    {
        $p = $this->producto('FOCO LED 9W', 6);
        $this->movimiento($p->IdProducto, 'E', 10, 40, '2026-01-10');   // vendido sin stock, con un costo viejo
        $this->movimiento($p->IdProducto, 'I', 12, 2, '2026-01-11');

        $this->assertEquals(2.0, $this->costoPromedio($p->IdProducto));
    }
}

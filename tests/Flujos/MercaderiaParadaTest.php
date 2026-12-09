<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Models\User;
use App\Support\TableroInicio;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Reporte "Mercadería parada": lo que tiene stock y no se vende hace tiempo, con la plata que tiene metida */
class MercaderiaParadaTest extends FlujoTestCase
{
    /** Producto con stock y costo, y sus movimientos del kardex: [['I'|'E', hace cuántos días, ¿con comprobante?], ...] */
    private function conKardex(string $nombre, float $stock, float $costo, array $movimientos): Producto
    {
        $p = $this->producto($nombre, $costo * 2, $stock);
        DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['costo' => $costo]);
        foreach ($movimientos as [$tipo, $hace, $venta]) {
            DB::table('movimientos_productos')->insert(['IdProducto' => $p->IdProducto, 'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->sucursal,
                'mov_tip' => $tipo, 'cantidad' => 1, 'fecha_mov' => now()->subDays($hace)->toDateString(), 'IdCpe_cabecera' => $venta ? 999999 : null]);
        }

        return $p;
    }

    public function test_muestra_lo_que_no_se_vende_hace_tiempo_con_la_plata_parada(): void
    {
        $this->conKardex('TALADRO VIEJO', 4, 100, [['I', 300, false], ['E', 100, true]]);
        $this->conKardex('CLAVOS 2 PULGADAS', 50, 2, [['I', 200, false], ['E', 5, true]]);
        $this->conKardex('PINTURA ROSADA', 10, 30, [['I', 120, false]]);
        $this->conKardex('CEMENTO NUEVO', 20, 25, [['I', 10, false]]);
        $this->conKardex('LIJA AGOTADA', 0, 1, [['I', 400, false]]);

        $r = $this->get(route('mercaderia_parada.index', ['dias' => 60]))->assertOk();
        $productos = $r->viewData('productos');

        $this->assertSame(['TALADRO VIEJO', 'PINTURA ROSADA'], $productos->pluck('pronom')->all(),
            'Sin vender 60 días: el que se vendió hace 100 y el que llegó hace 120 y nunca se vendió; ni lo vendido ayer, ni lo recién llegado, ni lo sin stock.');
        $this->assertEquals(700.0, $r->viewData('capital'), '4 × 100 + 10 × 30 al costo');
        $this->assertSame(100, $productos->first()->dias);
        $r->assertSee('Nunca se vendió');

        $this->assertSame([], $this->get(route('mercaderia_parada.index', ['dias' => 180]))->viewData('productos')->pluck('pronom')->all(),
            'Con 180 días ninguno llega');
    }

    public function test_inicio_avisa_la_plata_parada_a_quien_tiene_el_reporte(): void
    {
        $this->conKardex('TALADRO VIEJO', 4, 100, [['E', 120, true]]);
        DB::table('modulos_usuario')->where('user_IdUsuario', $this->usuario->IdUsuario)
            ->whereIn('mod_id', DB::table('modulos')->where('mod_url', '/reportes/mercaderia-parada')->pluck('mod_id'))->delete();

        $this->get(route('inicio'))->assertOk()->assertDontSee('en mercadería parada');

        $modulo = DB::table('modulos')->where('mod_url', '/reportes/mercaderia-parada')->value('mod_id');
        DB::table('modulos_usuario')->insert(['user_IdUsuario' => $this->usuario->IdUsuario, 'mod_id' => $modulo, 'created_at' => now(), 'updated_at' => now()]);
        Cache::forget(TableroInicio::claveMercaderiaParada($this->sucursal));

        $this->get(route('inicio'))->assertOk()->assertSee('S/ 400.00 en mercadería parada')->assertSee('1 producto(s) sin venderse hace 90 días o más');
    }

    public function test_se_descarga_en_excel(): void
    {
        $this->conKardex('TALADRO VIEJO', 4, 100, [['E', 100, true]]);

        $this->get(route('mercaderia_parada.excel'))->assertOk()->assertDownload('mercaderia_parada_20261030.xlsx');
    }

    public function test_el_cajero_sin_el_reporte_en_su_menu_no_lo_ve(): void
    {
        $cajero = $this->usuario->replicate();
        $cajero->email = 'cajero'.uniqid().'@prueba.test';
        $cajero->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $cajero->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        $this->actingAs(User::find($cajero->IdUsuario))->get(route('mercaderia_parada.index'))->assertForbidden();
    }
}

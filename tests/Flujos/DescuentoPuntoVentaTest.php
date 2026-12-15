<?php

namespace Tests\Flujos;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Descuento a la venta en el Punto de venta de comercios: hasta el máximo de la caja; más, con la clave del administrador */
class DescuentoPuntoVentaTest extends FlujoTestCase
{
    private function permitir(bool $si = true, float $maximo = 10): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['permite_descuentos' => $si, 'descuento_max_cajero' => $maximo]);
    }

    private function cajero(): User
    {
        $u = $this->usuario->replicate();
        $u->email = 'caja'.uniqid().'@prueba.test';
        $u->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $u->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        // La caja abierta de la prueba pasa a ser de este cajero (sin turno propio no puede vender)
        DB::table('turnos')->where('id_empresa_negocio', $this->sucursal)->whereNull('cierre')->update(['IdUsuario' => $u->IdUsuario]);

        return $u;
    }

    /** Venta de S/ 100 con descuento, pagada con lo que queda */
    private function conDescuento(string $tipo, float $valor, float $paga, array $extra = []): array
    {
        $datos = $this->venta([[$this->producto('TALADRO '.uniqid(), 100, 5), 1]]);

        return $extra + ['descuento_tipo' => $tipo, 'descuento_valor' => $valor, 'descuento_motivo' => 'CLIENTE FRECUENTE', 'mon_med_pag' => [$paga], 'paga' => $paga] + $datos;
    }

    public function test_la_caja_descuenta_hasta_su_maximo_y_el_comprobante_sale_con_el_descuento(): void
    {
        $this->permitir();
        $this->actingAs($this->cajero());

        $id = (int) $this->postJson(route('pv.registrar'), $this->conDescuento('P', 10, 90))->assertJson(['estado' => 'success'])->json('id');

        $this->assertEquals(90.0, (float) $this->cabecera($id)->ccaitv);
        $this->assertEquals(90.0, (float) DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->value('cdevve'), 'El descuento se reparte en la línea.');
        $this->assertTrue(DB::table('bitacora')->where('accion', 'venta.descuento')->exists());
    }

    public function test_mas_del_maximo_pide_la_clave_del_administrador(): void
    {
        $this->permitir();
        $this->actingAs($this->cajero());

        $this->postJson(route('pv.registrar'), $this->conDescuento('S', 25, 75))->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'clave de un administrador'));

        $id = (int) $this->postJson(route('pv.registrar'), $this->conDescuento('S', 25, 75, ['clave_admin' => 'clave-de-prueba']))
            ->assertJson(['estado' => 'success'])->json('id');
        $this->assertEquals(75.0, (float) $this->cabecera($id)->ccaitv);
    }

    public function test_sin_activar_no_se_descuenta_y_la_opcion_sale_para_comercios(): void
    {
        $this->permitir(false);
        $this->postJson(route('pv.registrar'), $this->conDescuento('S', 5, 95))->assertJsonPath('mensaje', 'Esta sucursal no tiene activados los descuentos.');

        $this->permitir();
        $this->get(route('pv.index'))->assertOk()->assertSee('descuentos: true', false)->assertSee('🏷️ Descuento');
        $this->get(route('sucursales.edit', $this->sucursal))->assertOk()->assertSee('Permitir descuentos a la venta');
    }

    public function test_el_maximo_de_la_caja_puede_ser_en_soles(): void
    {
        $this->permitir(true, 5);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_max_tipo' => 'S']);
        $this->actingAs($this->cajero());

        $this->postJson(route('pv.registrar'), $this->conDescuento('S', 5, 95))->assertJson(['estado' => 'success']);
        $this->postJson(route('pv.registrar'), $this->conDescuento('S', 6, 94))
            ->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'máximo para caja es S/ 5.00'));
    }

    public function test_el_codigo_interno_sale_en_el_ticket_solo_si_la_sucursal_lo_activa(): void
    {
        $id = (int) $this->postJson(route('pv.registrar'), $this->venta([[$this->producto('CARGADOR 45W', 30, 5), 1]]))->json('id');
        $codigo = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->value('procod');

        $this->get(route('cobros.voucher', $id))->assertOk()->assertDontSee('Cód: '.$codigo);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['ticket_codigo' => 1]);
        $this->get(route('cobros.voucher', $id))->assertOk()->assertSee('Cód: '.$codigo);
    }

    public function test_el_codigo_interno_sale_tambien_en_los_dos_disenos_a4(): void
    {
        $id = (int) $this->postJson(route('pv.registrar'), $this->venta([[$this->producto('CARGADOR 45W', 30, 5), 1]]))->json('id');
        $codigo = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->value('procod');
        $a4 = route('cobros.voucher', ['id' => $id, 'formato' => 'A4']);

        foreach (['MODERNO', 'SIMPLE'] as $diseno) {
            $sucursal = DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal);
            $sucursal->update(['diseno_a4' => $diseno, 'ticket_codigo' => 0]);
            $this->get($a4)->assertOk()->assertSee('CARGADOR 45W')->assertDontSee('Cód: '.$codigo);
            $sucursal->update(['ticket_codigo' => 1]);
            $this->get($a4)->assertOk()->assertSee('Cód: '.$codigo);
        }
    }

    public function test_en_el_punto_de_venta_del_restaurante_la_casilla_del_precio_es_solo_del_administrador(): void
    {
        $lomo = $this->producto('LOMO SALTADO', 28, 10);
        $venta = fn (float $precio) => ['items' => [['id' => $lomo->IdProducto, 'cantidad' => 1, 'precio' => $precio]],
            'mon_med_pag' => [$precio], 'paga' => $precio] + $this->venta([[$lomo, 1]]);

        $this->get(route('cobros.directa'))->assertOk()->assertSee('CAMBIA_PRECIO = true', false);
        $id = (int) $this->postJson(route('cobros.directa.registrar'), $venta(20))->assertJson(['estado' => 'success'])->json('id');
        $this->assertEqualsWithDelta(20, (float) DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->value('ccaitv'), 0.001);

        $this->actingAs($this->cajero());
        $this->get(route('cobros.directa'))->assertOk()->assertSee('CAMBIA_PRECIO = false', false);
    }

    /** Dos productos de S/ 100 y S/ 50; el primero con descuento propio */
    private function conDescuentoAProducto(float $descuento, float $paga, array $extra = []): array
    {
        $datos = $this->venta([[$this->producto('TALADRO '.uniqid(), 100, 5), 1], [$this->producto('BROCA '.uniqid(), 50, 5), 1]]);
        $datos['items'][0]['descuento'] = $descuento;

        return $extra + ['mon_med_pag' => [$paga], 'paga' => $paga] + $datos;
    }

    public function test_el_descuento_por_producto_baja_solo_esa_linea_hasta_el_maximo_por_producto(): void
    {
        $this->permitir();
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_item_max' => 5, 'descuento_item_tipo' => 'S']);
        $this->actingAs($this->cajero());

        $id = (int) $this->postJson(route('pv.registrar'), $this->conDescuentoAProducto(5, 145))->assertJson(['estado' => 'success'])->json('id');

        $this->assertEquals(145.0, (float) $this->cabecera($id)->ccaitv);
        $this->assertEquals(5.0, (float) $this->cabecera($id)->descuento, 'Queda en el reporte de descuentos.');
        $lineas = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->orderBy('IdCpe_detalle')->get();
        $this->assertSame([[95.0, 100.0, 5.0], [50.0, null, 0.0]], $lineas->map(fn ($l) => [(float) $l->cdevve, $l->precio_lista !== null ? (float) $l->precio_lista : null, (float) $l->descuento])->all());

        // S/ 6 pasa el máximo de S/ 5 por producto: pide la clave; con la clave pasa
        $this->postJson(route('pv.registrar'), $this->conDescuentoAProducto(6, 144))->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'por producto'));
        $this->postJson(route('pv.registrar'), $this->conDescuentoAProducto(6, 144, ['clave_admin' => 'clave-de-prueba']))->assertJson(['estado' => 'success']);
    }

    public function test_el_descuento_por_producto_y_el_de_la_venta_se_suman(): void
    {
        $this->permitir();

        // Admin: S/ 10 al taladro y luego 10% a la venta (S/ 140 → S/ 126)
        $id = (int) $this->postJson(route('pv.registrar'), $this->conDescuentoAProducto(10, 126, ['descuento_tipo' => 'P', 'descuento_valor' => 10]))
            ->assertJson(['estado' => 'success'])->json('id');

        $this->assertEquals(126.0, (float) $this->cabecera($id)->ccaitv);
        $this->assertEquals(24.0, (float) $this->cabecera($id)->descuento);
    }
}

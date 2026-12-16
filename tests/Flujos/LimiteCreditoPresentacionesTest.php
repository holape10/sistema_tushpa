<?php

namespace Tests\Flujos;

use App\Models\Turno;
use App\Models\User;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Límite de crédito por cliente y Precio x Mayor / Especial / costo de las presentaciones */
class LimiteCreditoPresentacionesTest extends FlujoTestCase
{
    private function cliente(float $limite): void
    {
        $this->post(route('contactos.guardar', 'clientes'), ['tdicod' => '1', 'doc' => '45678912', 'nombre' => 'PLASTICOS DOÑA ROSA',
            'limite_credito' => $limite, 'activo' => true])->assertOk();
    }

    private function alCredito(float $precio, array $extra = []): array
    {
        $datos = $extra + $this->venta([[$this->producto('BOLSA PLASTICA '.uniqid(), $precio), 1]], '03', [
            'clinum' => '45678912', 'tdicod' => '1', 'clinom' => 'PLASTICOS DOÑA ROSA', 'estadopago' => $this->credito,
            'fecVen' => now()->addDays(30)->toDateString(), 'cuotas' => [['fecha' => now()->addDays(30)->toDateString(), 'monto' => $precio]]]);
        unset($datos['id_med_pag'], $datos['mon_med_pag'], $datos['paga']);

        return $datos;
    }

    private function cajero(): User
    {
        $u = $this->usuario->replicate();
        $u->email = 'cajero'.uniqid().'@prueba.test';
        $u->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $u->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        Turno::create(['turno' => 2, 'IdUsuario' => $u->IdUsuario, 'apertura' => now(), 'IdEmpresa' => $u->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'estado' => 'ABIERTO', 'monto' => 0]);

        return $u;
    }

    public function test_el_cajero_no_pasa_el_limite_de_credito_del_cliente(): void
    {
        $this->cliente(500);
        $cajero = $this->cajero();

        $this->actingAs($cajero)->postJson(route('pv.registrar'), $this->alCredito(300))->assertJson(['estado' => 'success']);
        $r = $this->actingAs($cajero)->postJson(route('pv.registrar'), $this->alCredito(250, ['forzar_credito' => true]))->assertJson(['estado' => 'error'])->json();

        $this->assertStringContainsString('su límite es S/ 500.00', $r['mensaje']);
        $this->assertArrayNotHasKey('credito_excedido', $r, 'Solo el administrador puede venderle igual.');
        $this->getJson(route('cobros.cliente', '45678912'))->assertOk()
            ->assertJsonPath('credito.deuda', 300)->assertJsonPath('credito.disponible', 200);
    }

    public function test_con_deuda_vencida_el_administrador_confirma_y_vende_igual(): void
    {
        $this->cliente(5000);
        $id = (int) $this->postJson(route('pv.registrar'), $this->alCredito(100))->assertJson(['estado' => 'success'])->json('id');
        DB::table('cuentas_cobrar')->where('IdCpe_cabecera', $id)->update(['fec_ven' => now()->subDay()->toDateString()]);

        $this->postJson(route('pv.registrar'), $this->alCredito(50))->assertJson(['estado' => 'error', 'credito_excedido' => true]);
        $this->postJson(route('pv.registrar'), $this->alCredito(50, ['forzar_credito' => true]))->assertJson(['estado' => 'success']);
    }

    public function test_sin_limite_y_al_contado_se_vende_como_siempre(): void
    {
        $this->postJson(route('pv.registrar'), $this->alCredito(9000))->assertJson(['estado' => 'success']);

        DB::table('cliente')->where('clinum', '45678912')->update(['limite_credito' => 100]);
        $contado = $this->venta([[$this->producto('BALDE 20L', 900), 1]], '03', ['clinum' => '45678912', 'tdicod' => '1', 'clinom' => 'PLASTICOS DOÑA ROSA']);
        $this->postJson(route('pv.registrar'), $contado)->assertJson(['estado' => 'success']);
    }

    public function test_la_presentacion_guarda_su_precio_x_mayor_especial_y_costo(): void
    {
        $vaso = $this->producto('VASO DESCARTABLE 7OZ', 0.15);

        $this->from(route('productos.edit', $vaso->IdProducto))->put(route('productos.update', $vaso->IdProducto), [
            'promocion' => '0', 'pronom' => 'VASO DESCARTABLE 7OZ', 'umecod' => 'NIU', 'propun' => '0.15', 'costo' => '0.08', 'proest' => 'Activo',
            'presentaciones' => [['umecod' => 'BX', 'nombre' => 'PAQUETE X 50', 'factor' => '50', 'precio' => '6', 'precio2' => '5.20', 'precio3' => '', 'costo' => '3.9']],
        ])->assertSessionHasNoErrors();

        $pres = DB::table('producto_presentacion')->where('IdProducto', $vaso->IdProducto)->first();
        $this->assertEquals([5.2, null, 3.9], [(float) $pres->precio2, $pres->precio3, (float) $pres->costo]);
        $this->getJson(route('pos.productos', ['q' => 'vaso descartable']))->assertOk()
            ->assertJsonPath('0.presentaciones.0.precio2', 5.2)->assertJsonMissingPath('0.presentaciones.0.costo');
        // La caja y la compra muestran la unidad de medida de la presentación (Caja, Docena…), no la del producto
        $caja = DB::table('unidad_medida')->where('umecod', 'BX')->value('umenom');
        $this->getJson(route('pos.productos', ['q' => 'vaso descartable']))->assertJsonPath('0.presentaciones.0.unidad', $caja);
        $this->getJson(route('compras.productos', ['q' => 'vaso descartable']))->assertOk()->assertJsonPath('0.presentaciones.0.costo', 3.9)
            ->assertJsonPath('0.presentaciones.0.unidad', $caja);

        $linea = ['IdProducto' => $vaso->IdProducto, 'presentacion' => $pres->id_presentacion, 'descripcion' => 'VASO', 'cantidad' => 1];
        $this->assertSame([], VentaDirecta::preciosDistintos([$linea + ['precio' => 5.2]]), 'Su Precio x Mayor es de lista.');
        $this->assertCount(1, VentaDirecta::preciosDistintos([$linea + ['precio' => 5]]));
    }

    public function test_con_limite_cero_el_cliente_no_tiene_credito_pero_compra_al_contado(): void
    {
        $this->cliente(0);
        $this->get(route('contactos.index', 'clientes'))->assertOk()->assertSee('SIN CRÉDITO');
        $this->getJson(route('cobros.cliente', '45678912'))->assertOk()->assertJsonPath('credito.sin_credito', true);

        $this->postJson(route('pv.registrar'), $this->alCredito(10))->assertJson(['estado' => 'error', 'credito_excedido' => true]);
        $this->postJson(route('pv.registrar'), $this->alCredito(10, ['forzar_credito' => true]))->assertJson(['estado' => 'success']);

        $this->actingAs($this->cajero());
        $r = $this->postJson(route('pv.registrar'), $this->alCredito(10, ['forzar_credito' => true]))->assertJson(['estado' => 'error'])->json();
        $this->assertStringContainsString('SIN CRÉDITO', $r['mensaje']);
        $contado = $this->venta([[$this->producto('BALDE 20L', 15), 1]], '03', ['clinum' => '45678912', 'tdicod' => '1', 'clinom' => 'PLASTICOS DOÑA ROSA']);
        $this->postJson(route('pv.registrar'), $contado)->assertJson(['estado' => 'success']);
    }
}

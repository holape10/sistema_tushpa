<?php

namespace Tests\Flujos;

use App\Models\Producto;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** El cliente pide delivery o recojo desde la carta de su celular y caja lo confirma antes de que vaya a cocina */
class PedidoCartaTest extends FlujoTestCase
{
    private Producto $lomo;

    private function carta(array $negocio = []): void
    {
        $categoria = DB::table('categorias')->insertGetId(['cat_nom' => 'FONDOS', 'id_empresa_negocio' => $this->sucursal]);
        $this->lomo = $this->producto('LOMO SALTADO', 30, 10);
        DB::table('productos')->where('IdProducto', $this->lomo->IdProducto)->update(['cat_id' => $categoria]);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)
            ->update($negocio + ['carta_activa' => 1, 'carta_delivery' => 1, 'carta_recojo' => 1, 'estado' => 'Activo']);
    }

    /** El pedido lo manda el cliente, sin sesión */
    private function pedir(array $datos = [])
    {
        Auth::logout();
        $r = $this->postJson(route('carta.pedir', $this->sucursal), $datos + ['tipo' => 'DELIVERY', 'items' => [['id' => $this->lomo->IdProducto, 'cantidad' => 2]],
            'cliente' => 'Juan Perez', 'telefono' => '987654321', 'direccion' => 'Jr. Lima 123', 'pago' => 'EFECTIVO', 'paga_con' => 100]);
        $this->actingAs($this->usuario);

        return $r;
    }

    public function test_el_delivery_espera_a_caja_y_recien_al_confirmarlo_va_a_cocina(): void
    {
        $this->carta();
        $token = $this->pedir()->assertOk()->json('token');
        $this->assertSame(0, DB::table('pedidos')->count(), 'Sin confirmar no hay pedido ni comanda.');
        $this->assertSame(0, DB::table('cocina_tickets')->count());

        $s = $this->getJson(route('comandas.solicitudes', ['web' => 1]))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.nombre', 'JUAN PEREZ')->assertJsonPath('0.datos.telefono', '987654321')->assertJsonPath('0.datos.direccion', 'JR. LIMA 123')->json('0.id');
        // Caja baja un plato y pone el envío
        $this->postJson(route('comandas.solicitudes.aceptar', $s), ['cantidades' => [1], 'envio' => 5])->assertJson(['ok' => true]);

        $pedido = DB::table('pedidos')->first();
        $this->assertSame(['Delivery', 'JUAN PEREZ', 'CARTA', 35.0], [$pedido->ped_tip, $pedido->ped_cli_nom, $pedido->entrega_origen, (float) $pedido->ped_tot]);
        $this->assertSame(1, DB::table('cocina_tickets')->where('ped_id', $pedido->ped_id)->count());
        $this->getJson(route('carta.solicitud', [$this->sucursal, $token]))->assertOk()->assertJson(['estado' => 'ACEPTADA', 'total' => 35, 'numero' => $pedido->ped_id])
            ->assertJsonPath('seguimiento', route('pedido.seguimiento', $pedido->entrega_token));
        $this->get(route('pedido.seguimiento', $pedido->entrega_token))->assertOk();
        $this->getJson(route('comandas.activos_llevar_delivery'))->assertJsonCount(1, 'pedidos');

        $this->postJson(route('comandas.solicitudes.aceptar', $s))->assertJson(['ok' => false]);
        $this->assertSame(1, DB::table('pedidos')->count(), 'No se confirma dos veces.');
    }

    public function test_para_recoger_no_pide_direccion_y_entra_como_para_llevar(): void
    {
        $this->carta();
        $this->pedir(['direccion' => ''])->assertStatus(422);
        $this->pedir(['tipo' => 'RECOJO', 'direccion' => null, 'hora' => '20:30'])->assertOk()->assertJson(['total' => 60]);

        $s = DB::table('carta_solicitudes')->value('id');
        $this->postJson(route('comandas.solicitudes.aceptar', $s))->assertJson(['ok' => true]);

        $pedido = DB::table('pedidos')->first();
        $this->assertSame(['Llevar', 'RECOGE EN EL LOCAL 20:30', '987654321', 60.0], [$pedido->ped_tip, $pedido->ped_obs, $pedido->ped_tel, (float) $pedido->ped_tot]);
        $this->get(route('cobros.cobrar', $pedido->ped_id))->assertOk();
    }

    public function test_si_caja_lo_rechaza_el_cliente_ve_el_motivo_y_no_hay_pedido(): void
    {
        $this->carta();
        $token = $this->pedir()->json('token');
        $this->postJson(route('comandas.solicitudes.rechazar', DB::table('carta_solicitudes')->value('id')), ['motivo' => 'Se acabó'])->assertJson(['ok' => true]);

        $this->getJson(route('carta.solicitud', [$this->sucursal, $token]))->assertJson(['estado' => 'RECHAZADA', 'motivo' => 'SE ACABÓ']);
        $this->assertSame(0, DB::table('pedidos')->count());
    }

    public function test_el_mozo_no_ve_ni_confirma_los_pedidos_de_fuera(): void
    {
        $this->carta();
        $this->pedir()->assertOk();
        DB::table('role_user')->where('user_IdUsuario', $this->usuario->IdUsuario)->update(['role_id' => 5]);
        $this->actingAs($this->usuario->fresh());

        $this->getJson(route('comandas.solicitudes'))->assertOk()->assertJsonCount(0);
        $this->getJson(route('comandas.solicitudes', ['web' => 1]))->assertForbidden();
        $id = DB::table('carta_solicitudes')->value('id');
        $this->postJson(route('comandas.solicitudes.aceptar', $id))->assertJson(['ok' => false]);
        $this->postJson(route('comandas.solicitudes.rechazar', $id))->assertJson(['ok' => false]);
        $this->assertSame('PENDIENTE', DB::table('carta_solicitudes')->value('estado'));
    }

    public function test_fuera_del_horario_no_recibe_pedidos(): void
    {
        $this->carta();
        // 2026-10-30 es viernes (5): atiende de 18:00 a 02:00 del sábado, y los domingos desde las 12:00
        $horario = [5 => ['si' => 1, 'abre' => '18:00', 'cierra' => '02:00'], 7 => ['si' => 1, 'abre' => '12:00', 'cierra' => '20:00']];
        $this->post(route('carta.guardar'), ['carta_activa' => 1, 'carta_delivery' => 1, 'carta_recojo' => 1, 'con_horario' => 1, 'horario' => $horario])->assertSessionHasNoErrors();
        $this->post(route('carta.guardar'), ['con_horario' => 1])->assertSessionHasErrors('horario');

        $this->assertSame('Ahora estamos cerrados. Atendemos hoy desde las 6:00 p. m.', $this->pedir()->assertStatus(422)->json('message'));
        $this->get(route('carta.ver', $this->sucursal))->assertOk()->assertSee('Ahora estamos cerrados');
        foreach (['2026-10-30 18:00' => 200, '2026-10-31 01:59' => 200, '2026-10-31 02:00' => 422, '2026-10-31 19:00' => 422] as $hora => $estado) {
            Carbon::setTestNow($hora);
            $this->assertSame($estado, $this->pedir()->status(), $hora);
        }
    }

    public function test_solo_se_pide_lo_que_la_sucursal_ofrece_y_lo_que_hay(): void
    {
        $this->carta(['carta_recojo' => 0]);
        $this->pedir(['tipo' => 'RECOJO'])->assertStatus(422);
        $this->pedir(['items' => [['id' => 999999999, 'cantidad' => 1]]])->assertStatus(422);
        $this->assertSame(0, DB::table('carta_solicitudes')->count());

        $this->get(route('delivery.index'))->assertOk()->assertSee('solicitudes_web');
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['carta_delivery' => 0]);
        $this->get(route('delivery.index'))->assertOk()->assertDontSee('solicitudes_web');
    }
}

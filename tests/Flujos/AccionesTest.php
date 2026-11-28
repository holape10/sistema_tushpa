<?php

namespace Tests\Flujos;

use App\Models\Turno;
use App\Models\User;
use App\Support\VentaDirecta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Permisos especiales: el administrador le apaga a cada persona lo delicado; lo no apagado sigue permitido */
class AccionesTest extends FlujoTestCase
{
    /** Un cajero con su turno abierto y, si se pide, acciones apagadas */
    /** Un cajero: $bloqueadas = lo que se le apagó; $permitidas = lo que solo tiene si se lo dan (anular, editar…) */
    private function cajero(array $bloqueadas = [], array $permitidas = []): User
    {
        $u = $this->usuario->replicate();
        $u->email = 'cajero'.uniqid().'@prueba.test';
        $u->apeusu = 'CAJERO DE PRUEBA';
        $u->acciones_bloqueadas = $bloqueadas ? json_encode($bloqueadas) : null;
        $u->acciones_permitidas = $permitidas ? json_encode($permitidas) : null;
        $u->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $u->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        Turno::create(['turno' => 2, 'IdUsuario' => $u->IdUsuario, 'apertura' => now(), 'IdEmpresa' => $u->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'estado' => 'ABIERTO', 'monto' => 0]);

        return $u;
    }

    public function test_sin_el_permiso_el_cajero_no_anula_ventas(): void
    {
        $cajero = $this->cajero(['anular_ventas']);
        $plato = $this->producto('JUANE', 15, 10);
        $id = VentaDirecta::registrar($cajero, $this->venta([[$plato, 1]], '13'), 'PV');

        $this->actingAs($cajero)->postJson(route('ventas.anular', $id), ['motivo' => 'ERROR DEL CAJERO'])
            ->assertJson(['success' => false, 'message' => 'No tienes permiso para anular ventas. Pídeselo al administrador.']);

        $this->assertNull($this->cabecera($id)->ccabaj);
    }

    public function test_anular_y_editar_son_solo_del_administrador_salvo_que_se_los_den(): void
    {
        $plato = $this->producto('JUANE', 15, 10);
        // Un cajero cualquiera: no anula ni edita (ni ve esos botones)
        $cajero = $this->cajero();
        $id = VentaDirecta::registrar($cajero, $this->venta([[$plato, 1]], '13'), 'PV');
        $this->actingAs($cajero)->postJson(route('ventas.anular', $id), ['motivo' => 'ERROR DEL CAJERO'])
            ->assertJson(['success' => false, 'message' => 'No tienes permiso para anular ventas. Pídeselo al administrador.']);
        $this->get(route('ventas.editar', $id))->assertForbidden();
        $this->postJson(route('ventas.editar.guardar', $id), $this->venta([[$plato, 2]], '13'))
            ->assertJson(['estado' => 'error', 'mensaje' => 'No tienes permiso para editar ventas. Pídeselo al administrador.']);
        $this->get(route('ventas.index'))->assertOk()->assertDontSee('title="Anular"', false)->assertDontSee('title="Editar venta', false);
        $this->assertFalse($cajero->puede('notas_credito'));
        $this->assertTrue($cajero->puede('medio_pago'), 'Lo demás sigue permitido.');

        // Con el permiso dado, sí
        $conPermiso = $this->cajero(['cambiar_precio'], ['anular_ventas', 'editar_ventas']);
        $otra = VentaDirecta::registrar($conPermiso, $this->venta([[$plato, 1]], '13'), 'PV');
        $this->actingAs($conPermiso)->get(route('ventas.index'))->assertOk()->assertSee('title="Anular"', false);
        $this->get(route('ventas.editar', $otra))->assertRedirect();
        $this->postJson(route('ventas.anular', $otra), ['motivo' => 'ERROR DEL CAJERO'])->assertJson(['success' => true]);
    }

    public function test_sin_el_permiso_no_se_cobra_mas_barato_pero_si_al_de_lista_o_mas_caro(): void
    {
        $cajero = $this->cajero(['cambiar_precio']);
        $plato = $this->producto('JUANE', 15, 10);

        try {
            VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, 10]], '13'), 'PV');
            $this->fail('Vendió más barato sin permiso.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No tienes permiso para bajar el precio de lista. Pídeselo al administrador. JUANE se vende a S/ 15.00.', $e->getMessage());
        }
        $this->assertSame(0, DB::table('cpe_cabecera')->where('IdUsuario', $cajero->IdUsuario)->count());

        $this->assertGreaterThan(0, VentaDirecta::registrar($cajero, $this->venta([[$plato, 1]], '13'), 'PV'));
        // En la pantalla el precio se puede tocar (para subirlo), pero sin permiso para bajarlo
        $this->actingAs($cajero)->get(route('pv.index'))->assertOk()->assertSee('editarPrecio: true', false)->assertSee('puedeBajar: false', false)->assertSee('puedeSubir: true', false);
        // Subir el precio se puede mientras no le quiten «Subir el precio de lista» (por ejemplo, un plato con algo extra)
        $mas = VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, 18]], '13'), 'PV');
        $this->assertSame(18.0, (float) DB::table('cpe_detalle')->where('IdCpe_cabecera', $mas)->value('cdepuni'));
    }

    public function test_sin_ninguno_de_los_dos_permisos_el_precio_no_se_cambia(): void
    {
        $cajero = $this->cajero(['cambiar_precio', 'subir_precio']);
        $plato = $this->producto('JUANE', 15, 10);

        foreach ([10 => 'bajar', 18 => 'subir'] as $precio => $verbo) {
            try {
                VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, $precio]], '13'), 'PV');
                $this->fail("Pudo {$verbo} el precio sin permiso.");
            } catch (\RuntimeException $e) {
                $this->assertSame("No tienes permiso para {$verbo} el precio de lista. Pídeselo al administrador. JUANE se vende a S/ 15.00.", $e->getMessage());
            }
        }
        // Al precio de lista sí vende, y en la pantalla el precio queda fijo
        $this->assertGreaterThan(0, VentaDirecta::registrar($cajero, $this->venta([[$plato, 1]], '13'), 'PV'));
        $this->actingAs($cajero)->get(route('pv.index'))->assertOk()->assertSee('editarPrecio: false', false);

        // Solo sin «Subir»: bajar sí puede, subir no
        $soloBaja = $this->cajero(['subir_precio']);
        $this->assertGreaterThan(0, VentaDirecta::registrar($soloBaja, $this->venta([[$plato, 1, 12]], '13'), 'PV'));
        $this->expectExceptionMessage('No tienes permiso para subir el precio de lista.');
        VentaDirecta::registrar($soloBaja, $this->venta([[$plato, 1, 20]], '13'), 'PV');
    }

    public function test_con_permiso_para_bajar_el_precio_solo_baja_hasta_el_tope_de_la_sucursal(): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_item_max' => 2, 'descuento_item_tipo' => 'S']);
        $cajero = $this->cajero();
        $plato = $this->producto('JUANE', 15, 10);

        // Hasta S/ 2 menos por unidad, sí
        $this->assertGreaterThan(0, VentaDirecta::registrar($cajero, $this->venta([[$plato, 3, 13]], '13'), 'PV'));
        // Más que eso, no
        try {
            VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, 12.90]], '13'), 'PV');
            $this->fail('Debió frenar la baja de precio que pasa el tope.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('solo puedes bajarlo hasta S/ 2.00 (mínimo S/ 13.00)', $e->getMessage());
        }

        // En %: 10% de 15 = hasta S/ 13.50
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_item_max' => 10, 'descuento_item_tipo' => 'P']);
        $this->assertGreaterThan(0, VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, 13.50]], '13'), 'PV'));
        $this->expectExceptionMessage('mínimo S/ 13.50');
        VentaDirecta::registrar($cajero, $this->venta([[$plato, 1, 13]], '13'), 'PV');
    }

    public function test_el_administrador_baja_el_precio_sin_tope_y_sin_tope_configurado_no_hay_limite(): void
    {
        $plato = $this->producto('JUANE', 15, 10);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_item_max' => 0]);
        $this->assertGreaterThan(0, VentaDirecta::registrar($this->cajero(), $this->venta([[$plato, 1, 5]], '13'), 'PV'));

        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['descuento_item_max' => 2, 'descuento_item_tipo' => 'S']);
        $this->assertGreaterThan(0, VentaDirecta::registrar($this->usuario, $this->venta([[$plato, 1, 5]], '13'), 'PV'));
    }

    public function test_el_administrador_siempre_puede_aunque_tenga_algo_apagado(): void
    {
        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['acciones_bloqueadas' => json_encode(['cambiar_precio'])]);
        $plato = $this->producto('JUANE', 15, 10);

        $this->assertGreaterThan(0, VentaDirecta::registrar($this->usuario->fresh(), $this->venta([[$plato, 1, 10]], '13'), 'PV'));
    }

    public function test_sin_el_permiso_no_anula_compras_ni_movimientos_de_caja(): void
    {
        $cajero = $this->cajero(['compras_editar', 'caja_anular']);
        $compra = DB::table('compras_cabecera')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'tdocod' => '01',
            'com_doc_ser' => 'F001', 'com_doc_num' => '9', 'prov_num' => '20100070970', 'com_fec' => now()->toDateString(), 'com_fec_ing' => now()->toDateString(),
            'mon_id' => 'PEN', 'total_com' => 50, 'id_almacen' => $this->almacen, 'est_compra' => 'Registrado', 'IdUsuario' => $this->usuario->IdUsuario]);

        $this->actingAs($cajero)->post(route('compras.anular', $compra))->assertSessionHas('error', 'No tienes permiso para editar y anular compras. Pídeselo al administrador.');
        $this->assertSame('Registrado', DB::table('compras_cabecera')->where('com_cab_id', $compra)->value('est_compra'));

        $this->actingAs($cajero)->post(route('turnos.anular_movimiento', 1))->assertSessionHas('error');
    }

    public function test_el_administrador_apaga_permisos_desde_la_ficha_y_queda_en_la_bitacora(): void
    {
        $cajero = $this->cajero();
        $datos = ['id_empresa_negocio' => $this->sucursal, 'tdicod' => '1', 'nombre_completo' => 'CAJERO DE PRUEBA', 'estusu' => '1', 'asistencia' => '0',
            'email' => $cajero->email, 'role_id' => '4', 'acciones_enviadas' => '1', 'acciones' => ['notas_credito', 'medio_pago', 'compras_editar', 'caja_anular']];

        $this->put(route('usuarios.update', $cajero->IdUsuario), $datos)->assertRedirect(route('usuarios.index'));

        $cajero->refresh();
        $this->assertFalse($cajero->puede('anular_ventas'));
        $this->assertFalse($cajero->puede('editar_ventas'));
        $this->assertFalse($cajero->puede('cambiar_precio'));
        $this->assertTrue($cajero->puede('notas_credito'));
        $cambio = json_decode(DB::table('bitacora')->where('accion', 'usuario.editar')->value('cambios'), true)['acciones'];
        $this->assertSame(['Bajar el precio de lista', 'Subir el precio de lista'], $cambio['quito']);

        // Si se le pone de administrador, no se le guarda nada (puede todo)
        $this->put(route('usuarios.update', $cajero->IdUsuario), ['role_id' => '2'] + $datos);
        $this->assertNull($cajero->fresh()->acciones_bloqueadas);
        $this->assertNull($cajero->fresh()->acciones_permitidas);
    }

    public function test_sin_permiso_la_pantalla_recibe_el_motivo_real_y_al_abrir_la_pagina_no_cambia(): void
    {
        // Un vendedor (no cobra) intenta vender desde la pantalla de pasajes
        $vendedor = $this->usuario->replicate();
        $vendedor->email = 'vendedor'.uniqid().'@prueba.test';
        $vendedor->save();
        DB::table('role_user')->insert(['role_id' => 5, 'user_IdUsuario' => $vendedor->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        $this->actingAs($vendedor);

        // Como lo pide la pantalla (fetch): el motivo real en JSON, aunque no pida JSON
        $this->post(route('transportes.vender', 1), [], ['Sec-Fetch-Mode' => 'cors'])
            ->assertForbidden()->assertExactJson(['message' => 'Solo Administrador o Caja venden pasajes.', 'mensaje' => 'Solo Administrador o Caja venden pasajes.', 'ok' => false]);
        // Pidiendo JSON, igual
        $this->post(route('transportes.vender', 1), [], ['Sec-Fetch-Mode' => 'cors', 'Accept' => 'application/json'])->assertForbidden()->assertJsonPath('ok', false);
        // Al abrir la página en el navegador sigue siendo la página de error
        $this->get(route('transportes.index'), ['Sec-Fetch-Mode' => 'navigate'])->assertForbidden()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    public function test_si_sunat_no_responde_se_avisa_claro_y_no_sale_el_error_tecnico(): void
    {
        Route::middleware('web')->get('/prueba-sunat-caida', fn () => throw new ConnectionException('cURL error 28: Connection timed out after 10004 milliseconds'));

        $mensaje = 'SUNAT (o el servicio externo) no respondió a tiempo. Intenta de nuevo en unos minutos.';
        $this->getJson('/prueba-sunat-caida')->assertStatus(503)->assertJson(['mensaje' => $mensaje]);
        $this->from(route('inicio'))->get('/prueba-sunat-caida', ['Sec-Fetch-Mode' => 'navigate'])->assertRedirect(route('inicio'))->assertSessionHas('error', $mensaje);
        $this->assertSame(0, DB::connection('central')->table('errores_sistema')->where('mensaje', 'like', '%cURL error 28: Connection timed out after 10004%')->count(),
            'Una caída de SUNAT no es una falla del sistema: no se avisa');
    }
}

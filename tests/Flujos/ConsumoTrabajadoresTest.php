<?php

namespace Tests\Flujos;

use App\Support\ArqueoDiario;
use App\Support\Creditos;
use Illuminate\Support\Facades\DB;

/** El trabajador consume al crédito hasta su límite y se le descuenta de su pago (a mano o con la planilla) */
class ConsumoTrabajadoresTest extends FlujoTestCase
{
    private const DNI = '47664500';

    private function trabajador(float $limite = 100, float $sueldo = 1500): int
    {
        $emp = DB::table('empleado')->insertGetId(['emp_nom' => 'XIMENA TANGOA', 'emp_num_doc' => self::DNI, 'tdicod' => '1', 'est_cod' => '1',
            'id_empresa_negocio' => $this->sucursal, 'asistencia' => 0]);
        DB::table('cliente')->insert(['rucemp' => $this->usuario->IdEmpresa, 'clinum' => self::DNI, 'tdicod' => '1', 'clinom' => 'XIMENA TANGOA', 'clidir' => '--',
            'cliest' => 'Activo', 'limite_credito' => $limite]);
        DB::table('planilla_trabajadores')->insert(['emp_id' => $emp, 'IdEmpresa' => $this->usuario->IdEmpresa, 'sueldo' => $sueldo, 'activo' => 1, 'sistema_pension' => 'NINGUNO']);

        return $emp;
    }

    /** @return array respuesta de la caja */
    private function consumir(float $precio, array $extra = []): array
    {
        $datos = $this->venta([[$this->producto('ALMUERZO '.uniqid(), $precio), 1]], '13', $extra + ['estadopago' => $this->credito,
            'fecVen' => now()->addDay()->toDateString(), 'tdicod' => '1', 'clinum' => self::DNI, 'clinom' => 'XIMENA TANGOA']);
        unset($datos['id_med_pag'], $datos['mon_med_pag'], $datos['paga']);

        return $this->postJson(route('pv.registrar'), $datos)->assertOk()->json();
    }

    private function debe(): float
    {
        return Creditos::estado((string) $this->usuario->IdEmpresa, self::DNI)['deuda'];
    }

    public function test_el_limite_se_pone_en_el_usuario_y_lo_crea_como_cliente(): void
    {
        $datos = ['id_empresa_negocio' => $this->sucursal, 'tdicod' => '1', 'emp_num_doc' => self::DNI, 'nombre_completo' => 'Ximena Tangoa', 'estusu' => '1',
            'asistencia' => '0', 'email' => 'ximena'.uniqid(), 'role_id' => 4, 'password' => 'clave1234', 'password_confirmation' => 'clave1234', 'limite_credito' => '200'];

        $this->post(route('usuarios.store'), $datos)->assertSessionHasNoErrors();
        $this->getJson(route('cobros.clientes', ['q' => 'ximena']))->assertOk()->assertJsonPath('0.num', self::DNI);
        $this->getJson(route('cobros.cliente', self::DNI))->assertOk()->assertJsonPath('credito.limite', 200)->assertJsonPath('credito.trabajador', true);

        $usuario = DB::table('users')->where('email', $datos['email'])->value('IdUsuario');
        $this->get(route('usuarios.edit', $usuario))->assertOk()->assertSee('name="limite_credito" value="200"', false);
        // 0 = sin crédito; vacío = sin límite
        foreach (['0' => [true, 'value="0"'], '' => [false, 'value=""']] as $limite => [$sinCredito, $casilla]) {
            $this->put(route('usuarios.update', $usuario), ['limite_credito' => (string) $limite] + $datos)->assertSessionHasNoErrors();
            $this->getJson(route('cobros.cliente', self::DNI))->assertOk()->assertJsonPath('credito.sin_credito', $sinCredito);
            $this->get(route('usuarios.edit', $usuario))->assertOk()->assertSee('name="limite_credito" '.$casilla, false);
        }

        $this->post(route('usuarios.store'), ['emp_num_doc' => '', 'email' => 'otro'.uniqid()] + $datos)->assertSessionHasErrors('limite_credito');
    }

    public function test_consume_hasta_su_limite_y_no_se_bloquea_por_vencimiento(): void
    {
        $this->trabajador(100);
        $this->assertSame('success', $this->consumir(60)['estado']);
        DB::table('cuentas_cobrar')->update(['fec_ven' => now()->subDays(10)->toDateString()]);

        $this->assertSame('success', $this->consumir(30)['estado'], 'Al trabajador no se le vence: se le descuenta de su pago.');
        $this->assertStringContainsString('su límite es S/ 100.00', $this->consumir(20)['mensaje']);
        $this->assertSame(90.0, $this->debe());
    }

    public function test_en_mesas_tambien_controla_el_limite_y_el_administrador_puede_autorizar(): void
    {
        $this->trabajador(20);
        $datos = ['tdocod' => '13', 'estadopago' => $this->credito, 'fecEmi' => now()->toDateString(), 'fecVen' => now()->addDay()->toDateString(),
            'tdicod' => '1', 'clinum' => self::DNI, 'clinom' => 'XIMENA TANGOA'];
        $piso = DB::table('pisos')->insertGetId(['pis_nom' => 'SALON', 'id_empresa_negocio' => $this->sucursal]);
        $mesa = DB::table('mesas')->insertGetId(['mes_nom' => 'MESA 01', 'pis_id' => $piso, 'mes_est' => 'Libre', 'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal]);
        $this->postJson(route('comandas.set_servicio'), ['order_type' => 'salon', 'mesa_id' => $mesa, 'mesa_nombre' => 'MESA'])->assertOk();
        $this->postJson(route('comandas.add_to_cart'), ['id' => $this->producto('LOMO', 30, 10)->IdProducto])->assertOk();
        $this->postJson(route('comandas.enviar'))->assertOk();
        $datos['ped_id'] = (int) DB::table('pedidos')->where('mes_id', $mesa)->value('ped_id');
        $this->get(route('cobros.cobrar', $datos['ped_id']))->assertOk()->assertSee('credito_cliente');

        $this->postJson(route('cobros.registrar'), $datos)->assertOk()->assertJson(['estado' => 'error', 'credito_excedido' => true]);
        $this->postJson(route('cobros.registrar'), $datos + ['forzar_credito' => 1])->assertOk()->assertJson(['estado' => 'success']);
        $this->assertSame(30.0, $this->debe());
    }

    public function test_descontar_paga_lo_mas_antiguo_sin_mover_la_caja_y_se_puede_anular(): void
    {
        $emp = $this->trabajador(500);
        $this->consumir(40);
        $this->consumir(25);
        $caja = DB::table('movimientoscaja')->count();
        $this->get(route('usuarios.consumos'))->assertOk()->assertSee('XIMENA TANGOA')->assertSee('S/ 65.00');
        $this->get(route('usuarios.consumos.detalle', $emp))->assertOk()->assertSee('ALMUERZO')->assertSee('S/ 65.00');

        $hoy = now()->toDateString();
        $this->post(route('usuarios.consumos.descontar', $emp), ['monto' => 70, 'fecha' => $hoy, 'hasta' => $hoy])->assertSessionHasErrors('monto');
        $this->post(route('usuarios.consumos.descontar', $emp), ['monto' => 50, 'fecha' => $hoy, 'hasta' => $hoy])->assertSessionHasNoErrors();

        $this->assertSame(15.0, $this->debe());
        $this->assertSame(['PAGADO', 'PARCIAL'], DB::table('cuentas_cobrar')->orderBy('cue_cob_id')->pluck('estado_cob')->all());
        $this->assertSame($caja, DB::table('movimientoscaja')->count(), 'No entró dinero a la caja.');
        $this->assertCount(0, ArqueoDiario::datos($this->sucursal, $hoy)['cobranzas']);

        // Por Cuentas por cobrar no se anula suelto: se anula el descuento entero
        $pago = DB::table('cuentas_cobrar_detalle')->value('cue_cob_det_id');
        $this->post(route('cuentas.anular_pago', ['cobrar', $pago]), ['motivo' => 'prueba']);
        $this->assertSame(15.0, $this->debe());
        $this->post(route('usuarios.consumos.anular', DB::table('descuentos_trabajador')->value('id')))->assertSessionHasNoErrors();
        $this->assertSame(65.0, $this->debe());
    }

    public function test_la_planilla_lo_descuenta_al_cerrar_y_lo_devuelve_al_reabrir(): void
    {
        $this->trabajador(500, 1500);
        $this->consumir(80);
        $this->post(route('planilla.generar'), ['periodo' => '202610'])->assertSessionHasNoErrors();
        $planilla = DB::table('planillas')->value('id');
        $fila = DB::table('planilla_detalle')->first();
        $this->assertEquals([80, 1420], [(float) $fila->consumos, (float) $fila->neto]);

        // Consumió después de generarla: se vuelve a traer
        $this->consumir(20);
        $this->post(route('planilla.consumos', $planilla))->assertSessionHasNoErrors();
        $this->assertEquals(1400, (float) DB::table('planilla_detalle')->value('neto'));
        $this->get(route('planilla.index', ['periodo' => '202610']))->assertOk()->assertSee('Traer consumos');

        $editar = ['dias' => 30, 'faltas' => 0, 'tardanza_min' => 0, 'he25' => 0, 'he35' => 0, 'bonos' => 0, 'adelantos' => 0, 'otros_descuentos' => 0];
        $this->postJson(route('planilla.fila', $fila->id), $editar + ['consumos' => 150])->assertJson(['success' => false]);
        $this->postJson(route('planilla.fila', $fila->id), $editar + ['consumos' => 70])->assertJson(['success' => true]);

        $this->post(route('planilla.cerrar', $planilla), ['fecha_pago' => '2026-10-31'])->assertSessionHasNoErrors();
        $this->assertSame(30.0, $this->debe(), 'Se descontaron 70 de 100.');
        $this->get(route('planilla.boletas', $planilla))->assertOk()->assertSee('Consumos al crédito');
        $this->post(route('usuarios.consumos.anular', DB::table('descuentos_trabajador')->value('id')))->assertSessionHasErrors('monto');

        $this->post(route('planilla.reabrir', $planilla))->assertSessionHasNoErrors();
        $this->assertSame(100.0, $this->debe());
    }

    public function test_el_descuento_no_deja_su_pago_en_negativo(): void
    {
        $this->trabajador(5000, 300);
        $this->consumir(450);
        $this->post(route('planilla.generar'), ['periodo' => '202610'])->assertSessionHasNoErrors();

        $fila = DB::table('planilla_detalle')->first();
        $this->assertEquals([300, 0], [(float) $fila->consumos, (float) $fila->neto], 'Lo que falta queda para el otro mes.');
    }
}

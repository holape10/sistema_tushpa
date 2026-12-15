<?php

namespace Tests\Flujos;

use App\Http\Controllers\TurnoController;
use App\Models\Central\Cliente;
use App\Support\AgenciaViajes;
use App\Support\AnulacionVenta;
use App\Support\Bancos;
use Illuminate\Support\Facades\DB;

/** Agencia de viajes: varios pasajeros por venta (menores a mano), comisión de la empresa y las tres formas de facturar */
class AgenciaViajesTest extends FlujoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->instance('tenancy.cliente', new Cliente(['rubro' => 'AGENCIA']));
    }

    private function empresa(string $comision = 'PORCENTAJE', float $valor = 5): int
    {
        $this->post(route('agencia.proveedores.guardar'), ['nombre' => 'Aerolinea Prueba', 'tipo' => 'AEREO', 'emision' => 'CONSOLIDADOR',
            'comision_tipo' => $comision, 'comision_valor' => $valor])->assertSessionHasNoErrors();

        return (int) DB::table('agv_proveedores')->where('id_empresa_negocio', $this->sucursal)->latest('id')->value('id');
    }

    /** Papá con DNI y un bebé sin documento, ida y vuelta Lima - Cusco */
    private function vender(int $empresa, array $extra = [])
    {
        return $this->post(route('agencia.vender'), $extra + [
            'proveedor_id' => $empresa, 'origen' => 'Lima', 'destino' => 'Cusco', 'salida' => '2026-12-20 08:30', 'numero' => 'LA2021',
            'regreso' => '2026-12-27 18:00', 'reserva' => 'abc123', 'tdocod' => '03', 'id_med_pag' => $this->efectivo,
            'pasajeros' => [
                ['tdicod' => '1', 'doc' => '45678901', 'nombre' => 'Juan Perez', 'tarifa' => 300, 'tasas' => 50, 'cargo' => 20, 'boleto' => '0452100001'],
                ['tdicod' => '0', 'doc' => '', 'nombre' => 'Bebe Perez', 'fecha_nac' => '2025-06-01', 'tarifa' => 30, 'tasas' => 0, 'cargo' => 0],
            ],
        ]);
    }

    private function ultimaVenta(): object
    {
        return DB::table('agv_ventas')->where('id_empresa_negocio', $this->sucursal)->latest('id')->first();
    }

    public function test_vende_varios_pasajeros_en_un_comprobante_con_la_comision_de_la_empresa(): void
    {
        $this->vender($this->empresa('PORCENTAJE', 5))->assertSessionHasNoErrors()->assertRedirect();
        $venta = $this->ultimaVenta();
        $pasajeros = DB::table('agv_pasajeros')->where('venta_id', $venta->id)->orderBy('id')->get();

        $this->assertSame(['ADULTO', 'INFANTE'], $pasajeros->pluck('tipo')->all(), 'Por su fecha de nacimiento, el bebé es infante');
        $this->assertNull($pasajeros[1]->doc, 'El menor viaja sin documento');
        $this->assertEquals([15.0, 1.5], $pasajeros->pluck('comision')->map(fn ($c) => (float) $c)->all(), '5 % de la tarifa (sin las tasas)');
        $this->assertEquals([400.0, 20.0, 16.5, 'ABC123'], [(float) $venta->total, (float) $venta->total_cargos, (float) $venta->total_comision, $venta->reserva]);

        $cab = $this->cabecera($venta->IdCpe_cabecera);
        $lineas = DB::table('cpe_detalle')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->orderBy('IdCpe_detalle')->get();
        $this->assertEquals(400.0, (float) $cab->ccaitv);
        $this->assertSame('45678901', $cab->ccandi, 'Paga el primer pasajero con documento');
        $this->assertCount(2, $lineas, 'Una línea por pasajero');
        $this->assertStringContainsString('JUAN PEREZ 45678901', $lineas[0]->cdedes);
        $this->assertStringContainsString('LIMA → CUSCO', $lineas[0]->cdedes);
        $this->assertEquals([370.0, 30.0], $lineas->map(fn ($l) => (float) $l->cdevve)->all(), 'Tarifa + tasas + cargo');

        // Las pantallas con el menú completo (el cliente falso de la prueba no tiene contrato para el aviso de pago)
        app()->forgetInstance('tenancy.cliente');
        $this->get(route('agencia.ver', $venta->id))->assertOk()->assertSee('BEBE PEREZ')->assertSee('wa.me', false);
        $this->get(route('agencia.index'))->assertOk()->assertSee('LIMA');
        $this->get(route('agencia.reporte'))->assertOk()->assertSee('AEROLINEA PRUEBA');
        $this->get(route('agencia.proveedores'))->assertOk();
        $this->get(route('agencia.configuracion'))->assertOk();
    }

    public function test_detallado_separa_el_cargo_y_servicio_factura_solo_el_cargo(): void
    {
        $empresa = $this->empresa('MONTO', 10);

        $this->post(route('agencia.configuracion.guardar'), ['modo_factura' => 'DETALLADO', 'cargo_defecto' => 20])->assertSessionHasNoErrors();
        $this->vender($empresa)->assertSessionHasNoErrors();
        $lineas = DB::table('cpe_detalle')->where('IdCpe_cabecera', $this->ultimaVenta()->IdCpe_cabecera)->orderBy('IdCpe_detalle')->pluck('cdedes');
        $this->assertCount(3, $lineas, 'Dos pasajes y el cargo aparte');
        $this->assertStringStartsWith('CARGO POR SERVICIO', $lineas[2]);
        $this->assertEquals(20.0, (float) $this->ultimaVenta()->total_comision, 'S/ 10 por cada pasajero');

        $this->post(route('agencia.configuracion.guardar'), ['modo_factura' => 'SERVICIO'])->assertSessionHasNoErrors();
        $this->vender($empresa)->assertSessionHasNoErrors();
        $venta = $this->ultimaVenta();
        $this->assertEquals(20.0, (float) $this->cabecera($venta->IdCpe_cabecera)->ccaitv, 'El comprobante solo lleva el cargo');
        $this->assertEquals(400.0, (float) $venta->total, 'El cliente igual paga el pasaje');

        $this->vender($empresa, ['pasajeros' => [['tdicod' => '1', 'doc' => '45678901', 'nombre' => 'Juan Perez', 'tarifa' => 300, 'cargo' => 0]]])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->ultimaVenta()->IdCpe_cabecera, 'Sin cargo no hay nada que facturar');
    }

    public function test_un_adulto_sin_documento_o_un_dni_mal_escrito_no_se_vende(): void
    {
        $empresa = $this->empresa();

        $this->vender($empresa, ['pasajeros' => [['tdicod' => '0', 'nombre' => 'Sin Doc', 'tarifa' => 100]]])->assertSessionHas('error');
        $this->vender($empresa, ['pasajeros' => [['tdicod' => '1', 'doc' => '4567', 'nombre' => 'Corto', 'tarifa' => 100]]])->assertSessionHas('error');

        $this->assertSame(0, DB::table('agv_ventas')->where('id_empresa_negocio', $this->sucursal)->count());
        $this->assertSame(0, DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->count());
    }

    public function test_lo_que_se_debe_a_la_empresa_descuenta_la_comision_y_no_cuenta_lo_anulado(): void
    {
        $empresa = $this->empresa('PORCENTAJE', 5);
        $this->vender($empresa);
        $anulada = $this->ultimaVenta();
        $this->vender($empresa);

        AnulacionVenta::anular((int) $anulada->IdCpe_cabecera, 'ERROR', $this->usuario->IdUsuario);
        $this->assertTrue(AgenciaViajes::venta($this->sucursal, $anulada->id)->anulada, 'Se anula con su comprobante');

        $deuda = AgenciaViajes::deudas($this->sucursal)->first();
        $this->assertEquals([1, 363.5], [(int) $deuda->ventas, (float) $deuda->deuda], '380 de pasajes menos 16.50 de comisión');

        // Pagado con la caja: sale del turno; una venta que no se vio en pantalla no entra en el pago
        $antes = $this->efectivoEnCaja();
        $this->vender($empresa);
        $conLaNueva = $this->efectivoEnCaja();
        $this->pagar($empresa, $deuda->ultima, $this->efectivo)->assertSessionHas('success');
        $this->assertEquals([400.0, -363.5], [round($conLaNueva - $antes, 2), round($this->efectivoEnCaja() - $conLaNueva, 2)]);
        $this->assertEquals(363.5, (float) AgenciaViajes::deudas($this->sucursal)->first()->deuda, 'La venta nueva sigue debiéndose');

        // Anular el pago devuelve la deuda y el efectivo
        $pago = DB::table('agv_movimientos')->where('tipo', 'PAGO')->latest('id')->value('id');
        $this->post(route('agencia.pagos.anular', $pago))->assertSessionHas('success');
        $this->assertEquals(727.0, (float) AgenciaViajes::deudas($this->sucursal)->first()->deuda);
        $this->assertEquals($conLaNueva, $this->efectivoEnCaja());

        // Ya pagado por fuera: se cancela la deuda sin mover la caja
        $this->pagar($empresa, AgenciaViajes::deudas($this->sucursal)->first()->ultima, null)->assertSessionHas('success');
        $this->assertCount(0, AgenciaViajes::deudas($this->sucursal));
        $this->assertEquals($conLaNueva, $this->efectivoEnCaja());
    }

    private function pagar(int $empresa, int $ultima, ?int $medio)
    {
        return $this->post(route('agencia.pagar'), ['proveedor_id' => $empresa, 'hasta' => now()->toDateString(), 'ultima' => $ultima, 'id_med_pag' => $medio]);
    }

    private function efectivoEnCaja(): float
    {
        return TurnoController::resumen($this->turno)['efectivoEsperado'];
    }

    private function soloElCargo(): void
    {
        AgenciaViajes::guardarConfig($this->sucursal, 'SERVICIO', 20);
    }

    public function test_si_solo_factura_el_cargo_la_caja_recibe_tambien_el_pasaje_y_al_anular_lo_devuelve(): void
    {
        $this->soloElCargo();
        $antes = $this->efectivoEnCaja();

        $this->vender($this->empresa())->assertSessionHasNoErrors();
        $this->assertEquals(400.0, round($this->efectivoEnCaja() - $antes, 2), '20 de la boleta y 380 del pasaje');

        AnulacionVenta::anular((int) $this->ultimaVenta()->IdCpe_cabecera, 'ERROR', $this->usuario->IdUsuario);
        $this->assertEquals($antes, $this->efectivoEnCaja());
    }

    public function test_si_paga_una_parte_se_cubre_el_cargo_y_lo_que_falta_del_pasaje_se_cobra_despues(): void
    {
        $this->soloElCargo();
        $antes = $this->efectivoEnCaja();
        $this->vender($this->empresa(), ['a_cuenta' => 100])->assertSessionHasNoErrors();
        $venta = $this->ultimaVenta();

        $this->assertEquals([100.0, 300.0], [round($this->efectivoEnCaja() - $antes, 2), (float) $venta->saldo_pasaje]);
        $this->assertSame('CONTADO', $this->cabecera($venta->IdCpe_cabecera)->estadopago, 'La boleta del cargo queda pagada');

        $cobrar = fn (float $monto) => $this->post(route('agencia.cobrar', $venta->id), ['monto' => $monto, 'id_med_pag' => $this->efectivo]);
        $cobrar(300.01)->assertSessionHas('error');
        $cobrar(300)->assertSessionHas('success');
        $this->assertEquals([400.0, 0.0], [round($this->efectivoEnCaja() - $antes, 2), (float) $this->ultimaVenta()->saldo_pasaje]);

        // Menos que el cargo: lo que falta de la boleta va a cuentas por cobrar y el pasaje se debe entero
        $this->vender($this->empresa(), ['a_cuenta' => 5])->assertSessionMissing('error');
        $venta = $this->ultimaVenta();
        $this->assertEquals([380.0, 15.0], [(float) $venta->saldo_pasaje,
            (float) DB::table('cuentas_cobrar')->where('IdCpe_cabecera', $venta->IdCpe_cabecera)->value('saldo')]);
    }

    public function test_en_un_solo_comprobante_tambien_se_paga_una_parte_y_el_resto_vence_el_dia_del_viaje(): void
    {
        $empresa = $this->empresa();
        foreach ([['tdocod' => '03'], ['tdocod' => '01', 'clinum' => '20100070970', 'clinom' => 'EMPRESA SAC']] as $comprobante) {
            $antes = $this->efectivoEnCaja();
            $this->vender($empresa, $comprobante + ['a_cuenta' => 150])->assertSessionMissing('error');
            $venta = $this->ultimaVenta();
            $cuenta = DB::table('cuentas_cobrar')->where('IdCpe_cabecera', $venta->IdCpe_cabecera)->first();

            $this->assertEquals([250.0, 150.0, 0.0], [(float) $cuenta->saldo, round($this->efectivoEnCaja() - $antes, 2), (float) $venta->saldo_pasaje]);
            $this->assertSame('2026-12-20', substr((string) $cuenta->fec_ven, 0, 10));
        }
    }

    public function test_el_pasaje_de_una_caja_cerrada_no_se_toca_al_anular(): void
    {
        $this->soloElCargo();
        $this->vender($this->empresa());
        $venta = $this->ultimaVenta();
        DB::table('turnos')->where('id_turno', $this->turno->id_turno)->update(['estado' => 'CERRADO']);

        AnulacionVenta::anular((int) $venta->IdCpe_cabecera, 'ERROR', $this->usuario->IdUsuario);

        $this->assertSame('ACTIVO', DB::table('movimientoscaja')->where('mov_num_doc', $venta->codigo)->value('estado'));
        $this->assertEquals(380.0, AgenciaViajes::venta($this->sucursal, $venta->id)->cobrado_pasaje, 'Queda avisado que hay que devolverlo');
    }

    public function test_con_transferencia_va_al_libro_del_banco_y_no_a_la_caja(): void
    {
        $this->soloElCargo();
        $banco = DB::table('bancos_cuentas')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'banco' => 'BCP', 'numero' => '191-1', 'cuenta_contable' => '1041',
            'saldo_inicial' => 0, 'fecha_inicio' => '2026-01-01']);
        $medio = DB::table('medios_pagos')->insertGetId(['nom_med_pag' => 'TRANSFERENCIA BCP', 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'cuenta_bancaria_id' => $banco]);
        $empresa = $this->empresa();
        $antes = $this->efectivoEnCaja();
        $saldo = fn () => Bancos::saldoLibros(Bancos::cuenta((string) $this->usuario->IdEmpresa, $banco), now()->toDateString());

        $this->vender($empresa, ['id_med_pag' => $medio])->assertSessionHasNoErrors();
        $this->assertEquals(400.0, $saldo());
        $this->pagar($empresa, $this->ultimaVenta()->id, $medio)->assertSessionHas('success');

        $this->assertEquals([36.5, $antes], [$saldo(), $this->efectivoEnCaja()], 'Quedan el cargo (20) y la comisión (16.50)');
    }

    public function test_el_reporte_suma_todas_las_ventas_aunque_pasen_de_las_que_muestra_la_lista(): void
    {
        $this->vender($this->empresa());
        $venta = (array) $this->ultimaVenta();
        unset($venta['id']);
        $filas = array_map(fn ($i) => ['codigo' => 'REP'.$i, 'IdCpe_cabecera' => null] + $venta, range(1, AgenciaViajes::LISTA + 20));
        DB::table('agv_ventas')->insert($filas);

        $total = AgenciaViajes::resumen($this->sucursal, now()->toDateString(), now()->toDateString())->first();

        $this->assertEquals([521, 521 * 400, 521 * 36.5, 2], [$total->ventas, (float) $total->total, (float) $total->ganancia, $total->pasajeros]);
        $this->assertCount(AgenciaViajes::LISTA, AgenciaViajes::ventas($this->sucursal, now()->toDateString(), now()->toDateString()));
    }

    public function test_el_igv_es_el_configurado_en_la_sucursal(): void
    {
        $empresa = $this->empresa();
        $this->vender($empresa);
        $this->assertEquals(61.02, (float) $this->cabecera($this->ultimaVenta()->IdCpe_cabecera)->ccaigv, 'Gravado: 400 con IGV incluido');

        $this->afectacion('20');
        $this->vender($empresa);
        $cab = $this->cabecera($this->ultimaVenta()->IdCpe_cabecera);
        $this->assertEquals([0.0, 400.0], [(float) $cab->ccaigv, (float) $cab->ccatexo], 'Exonerado');
    }

    public function test_sin_caja_abierta_avisa_antes_de_llenar_la_venta(): void
    {
        $this->empresa();
        app()->forgetInstance('tenancy.cliente');

        $this->get(route('agencia.index'))->assertOk()->assertDontSee('Abre tu caja antes de vender');
        DB::table('turnos')->where('id_turno', $this->turno->id_turno)->update(['estado' => 'CERRADO']);
        $this->get(route('agencia.index'))->assertOk()->assertSee('Abre tu caja antes de vender');
    }

    public function test_solo_la_agencia_de_viajes_tiene_el_modulo(): void
    {
        app()->instance('tenancy.cliente', new Cliente(['rubro' => 'GENERAL']));

        $this->get(route('agencia.index'))->assertNotFound();
    }
}

<?php

namespace Tests\Flujos;

use App\Models\Central\Cliente;
use App\Support\AgenciaViajes;
use App\Support\AnulacionVenta;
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

        $this->post(route('agencia.pagar'), ['proveedor_id' => $empresa, 'hasta' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertCount(0, AgenciaViajes::deudas($this->sucursal));
    }

    public function test_solo_la_agencia_de_viajes_tiene_el_modulo(): void
    {
        app()->instance('tenancy.cliente', new Cliente(['rubro' => 'GENERAL']));

        $this->get(route('agencia.index'))->assertNotFound();
    }
}

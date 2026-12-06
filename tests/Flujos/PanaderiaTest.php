<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Support\Panaderia;
use App\Support\PanaderiaPagos;
use App\Support\PanaderiaReparto;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Panadería: receta por bolsa, producción (saca insumos y suma panes), anulación y cuadre del día */
class PanaderiaTest extends FlujoTestCase
{
    private Producto $pan;

    private Producto $harina;

    private Producto $manteca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pan = $this->producto('PAN FRANCES', 0.20);
        $this->harina = $this->insumo('HARINA', 'KGM', 4.00, 100);
        $this->manteca = $this->insumo('MANTECA', 'KGM', 10.00, 10);

        // Una bolsa: 50 kg de harina y 1500 g de manteca; salen 1000 panes
        $this->post(route('panaderia.recetas.guardar'), ['IdProducto' => $this->pan->IdProducto, 'rendimiento' => 1000, 'tanda' => 'BOLSA', 'lineas' => [
            ['insumo' => $this->harina->IdProducto, 'cantidad' => 50, 'umecod' => 'KGM'],
            ['insumo' => $this->manteca->IdProducto, 'cantidad' => 1500, 'umecod' => 'GRM'],
        ]])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function insumo(string $nombre, string $ume, float $costo, float $stock): Producto
    {
        $p = $this->producto($nombre, 0, $stock);
        DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['promocion' => 4, 'umecod' => $ume, 'costo' => $costo]);

        return $p->fresh();
    }

    public function test_la_receta_da_el_costo_por_bolsa_y_por_pan(): void
    {
        // 50 × 4.00 + 1.5 × 10.00 = 215 por bolsa; ÷ 1000 panes = 0.215
        $this->get(route('panaderia.recetas'))->assertOk()->assertSee('S/ 215.00')->assertSee('S/ 0.2150');
    }

    public function test_producir_saca_los_insumos_suma_los_panes_y_anular_lo_devuelve(): void
    {
        $this->post(route('panaderia.producir'), ['IdProducto' => $this->pan->IdProducto, 'fecha' => '2026-10-30', 'turno' => 'MADRUGADA',
            'tandas' => 2, 'producido' => 1950])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEqualsWithDelta(0, $this->stock($this->harina), 0.001);
        $this->assertEqualsWithDelta(7, $this->stock($this->manteca), 0.001);
        $this->assertEqualsWithDelta(1950, $this->stock($this->pan), 0.001);
        $p = DB::table('pan_producciones')->first();
        $this->assertEqualsWithDelta(2000, (float) $p->esperado, 0.001);
        $this->assertEqualsWithDelta(430, (float) $p->costo_insumos, 0.001);
        // El costo por pan sale de los panes que de verdad salieron
        $this->assertEqualsWithDelta(430 / 1950, (float) $this->pan->fresh()->costo, 0.005);
        $this->get(route('panaderia.produccion', ['fecha' => '2026-10-30']))->assertOk()->assertSee('PAN FRANCES')->assertSee('de 2,000');
        $this->assertSame(1, DB::table('movimientos_productos')->where('IdProducto', $this->pan->IdProducto)->where('cod_tip_ope', '19')->count());

        $this->post(route('panaderia.anular', $p->id))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(100, $this->stock($this->harina), 0.001);
        $this->assertEqualsWithDelta(10, $this->stock($this->manteca), 0.001);
        $this->assertEqualsWithDelta(0, $this->stock($this->pan), 0.001);
        $this->post(route('panaderia.anular', $p->id))->assertSessionHas('error');
        $this->assertEqualsWithDelta(0, $this->stock($this->pan), 0.001);
    }

    public function test_un_pan_sin_receta_no_se_produce(): void
    {
        $otro = $this->producto('PAN DE YEMA', 0.30);
        $this->post(route('panaderia.producir'), ['IdProducto' => $otro->IdProducto, 'fecha' => '2026-10-30', 'turno' => 'TARDE', 'tandas' => 1])
            ->assertSessionHas('error', 'Ese pan no tiene receta.');
        $this->assertSame(0, DB::table('pan_producciones')->count());
    }

    public function test_el_cuadre_compara_lo_producido_con_lo_vendido_y_lo_dado_de_baja(): void
    {
        $this->post(route('panaderia.producir'), ['IdProducto' => $this->pan->IdProducto, 'fecha' => '2026-10-30', 'turno' => 'MADRUGADA', 'tandas' => 1]);
        VentaDirecta::registrar($this->usuario, $this->venta([[$this->pan, 800]]), 'PV');
        $this->post(route('panaderia.baja'), ['IdProducto' => $this->pan->IdProducto, 'cantidad' => 50, 'motivo' => 'MALOGRADO'])->assertSessionHasNoErrors();

        $fila = Panaderia::cuadre($this->sucursal, '2026-10-30')->firstWhere('IdProducto', $this->pan->IdProducto);
        $this->assertEqualsWithDelta(1000, $fila->producido, 0.001);
        $this->assertEqualsWithDelta(800, $fila->vendido, 0.001);
        $this->assertEqualsWithDelta(50, $fila->baja, 0.001);
        $this->assertEqualsWithDelta(150, $fila->sobra, 0.001);
        $this->assertEqualsWithDelta(150, $fila->stock, 0.001);
        $this->get(route('panaderia.cuadre', ['fecha' => '2026-10-30']))->assertOk()->assertSee('PAN FRANCES');
    }

    private function panadero(string $forma, float $tarifa): int
    {
        $this->post(route('panaderia.panaderos.guardar'), ['nombre' => 'Juan '.$forma, 'cargo' => 'MAESTRO', 'forma_pago' => $forma, 'tarifa' => $tarifa])
            ->assertSessionHasNoErrors();

        return (int) DB::table('pan_panaderos')->where('forma_pago', $forma)->value('id');
    }

    private function producir(array $panaderos, float $bolsas = 1, string $turno = 'MADRUGADA', string $fecha = '2026-10-30'): void
    {
        $this->post(route('panaderia.producir'), ['IdProducto' => $this->pan->IdProducto, 'fecha' => $fecha, 'turno' => $turno, 'tandas' => $bolsas,
            'panaderos' => $panaderos])->assertSessionHasNoErrors();
    }

    public function test_al_panadero_por_bolsa_se_le_paga_lo_trabajado_menos_el_adelanto_y_no_dos_veces(): void
    {
        $juan = $this->panadero('BOLSA', 25);
        $this->producir([$juan], 2);
        $this->post(route('panaderia.panaderos.movimiento', $juan), ['tipo' => 'ADELANTO', 'monto' => 10, 'fecha' => '2026-10-30', 'id_med_pag' => $this->efectivo])
            ->assertSessionHasNoErrors();
        // El adelanto en efectivo sale de la caja como gasto
        $this->assertSame(1, DB::table('movimientoscaja')->where('id_turno', $this->turno->id_turno)->where('tip_caj_id', '003')->where('importe', 10)->count());

        $this->get(route('panaderia.panaderos'))->assertOk()->assertSee('JUAN BOLSA')->assertSee('S/ 40.00');
        $this->get(route('panaderia.panaderos.pagar', [$juan, 'desde' => '2026-10-01', 'hasta' => '2026-10-30']))->assertOk()->assertSee('Pagar S/ 40.00');
        $this->get(route('panaderia.produccion', ['fecha' => '2026-10-30']))->assertOk()->assertSee('JUAN BOLSA');
        $this->post(route('panaderia.panaderos.pagar.guardar', $juan), ['desde' => '2026-10-01', 'hasta' => '2026-10-30', 'id_med_pag' => $this->efectivo])
            ->assertSessionHasNoErrors()->assertRedirect();
        $pago = DB::table('pan_pagos')->first();
        $this->get(route('panaderia.pagos.ver', $pago->id))->assertOk()->assertSee('PAGO A PANADERO');
        // Ya pagada, la producción no se anula sin anular antes el pago
        $this->post(route('panaderia.anular', DB::table('pan_producciones')->value('id')))->assertSessionHas('error');
        $this->assertEqualsWithDelta(50, (float) $pago->ganado, 0.001);
        $this->assertEqualsWithDelta(40, (float) $pago->total, 0.001);
        $this->assertEqualsWithDelta(40, (float) DB::table('gastos')->where('id', $pago->gasto_id)->value('total'), 0.001);

        $this->post(route('panaderia.panaderos.pagar.guardar', $juan), ['desde' => '2026-10-01', 'hasta' => '2026-10-30', 'id_med_pag' => $this->efectivo])
            ->assertSessionHas('error', 'No hay nada que pagar en esas fechas.');

        // Anulado, lo trabajado vuelve a quedar por pagar y el gasto se anula
        $this->post(route('panaderia.pagos.anular', $pago->id))->assertSessionHasNoErrors();
        $this->assertSame('Anulado', DB::table('gastos')->where('id', $pago->gasto_id)->value('estado'));
        $panadero = DB::table('pan_panaderos')->find($juan);
        $this->assertEqualsWithDelta(40, PanaderiaPagos::calcular($panadero, '2026-10-01', '2026-10-30')['total'], 0.001);
    }

    public function test_cada_forma_de_pago_cuenta_lo_suyo(): void
    {
        $ciento = $this->panadero('CIENTO', 3);
        $turno = $this->panadero('TURNO', 40);
        $dia = $this->panadero('DIA', 60);
        $mes = $this->panadero('MES', 1500);
        $todos = [$ciento, $turno, $dia, $mes];
        $this->producir($todos, 1, 'MADRUGADA');
        $this->producir($todos, 1, 'TARDE');
        $this->producir($todos, 1, 'MADRUGADA', '2026-10-29');

        $calc = fn (int $id) => PanaderiaPagos::calcular(DB::table('pan_panaderos')->find($id), '2026-10-16', '2026-10-30');
        $this->assertEqualsWithDelta(90, $calc($ciento)['ganado'], 0.001);   // 3000 panes ÷ 100 × 3
        $this->assertEqualsWithDelta(120, $calc($turno)['ganado'], 0.001);   // 3 turnos × 40
        $this->assertEqualsWithDelta(120, $calc($dia)['ganado'], 0.001);     // 2 días × 60
        $this->assertEqualsWithDelta(750, $calc($mes)['ganado'], 0.001);     // 15 días de 1500 al mes
    }

    public function test_el_reparto_saca_el_pan_lo_devuelto_vuelve_y_lo_no_pagado_queda_en_el_saldo(): void
    {
        $this->producir([]);
        $bodega = DB::table('cliente')->insertGetId(['clinom' => 'BODEGA ROSITA', 'clinum' => '', 'rucemp' => $this->usuario->IdEmpresa, 'cliest' => 'Activo']);

        $this->post(route('panaderia.reparto.salida'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA', 'clicod' => $bodega, 'repartidor' => 'pedro',
            'lineas' => [['IdProducto' => $this->pan->IdProducto, 'llevado' => 300, 'precio' => 0.18]]])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(700, $this->stock($this->pan), 0.001);
        $reparto = DB::table('pan_repartos')->first();
        $det = DB::table('pan_reparto_detalle')->first();
        $this->get(route('panaderia.reparto.nota', $reparto->id))->assertOk()->assertSee('BODEGA ROSITA');

        $this->post(route('panaderia.reparto.liquidar', $reparto->id), ['lineas' => [$det->id => ['devuelto' => 20, 'malogrado' => 10]],
            'cobrado' => 30, 'id_med_pag' => $this->efectivo])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(720, $this->stock($this->pan), 0.001);
        $this->assertEqualsWithDelta(48.6, (float) DB::table('pan_repartos')->value('importe'), 0.001);
        $this->assertSame(1, DB::table('movimientoscaja')->where('id_turno', $this->turno->id_turno)->where('tip_caj_id', '007')->where('importe', 30)->count());
        $this->get(route('panaderia.reparto', ['fecha' => '2026-10-30']))->assertOk()->assertSee('BODEGA ROSITA');
        $this->get(route('panaderia.reparto.ver', $reparto->id))->assertOk()->assertSee('S/ 48.60');
        $this->get(route('panaderia.reparto.bodegas'))->assertOk()->assertSee('S/ 18.60');
        $this->get(route('panaderia.reparto.cuenta', $bodega))->assertOk()->assertSee('S/ 18.60');
        $this->get(route('panaderia.cuadre', ['fecha' => '2026-10-30']))->assertOk();
        $this->assertEqualsWithDelta(18.6, PanaderiaReparto::saldos($this->sucursal)->firstWhere('clicod', $bodega)->saldo, 0.001);
        // La próxima vez la bodega sale con su precio
        $this->getJson(route('panaderia.reparto.precios', $bodega))->assertJson([$this->pan->IdProducto => 0.18]);

        $fila = Panaderia::cuadre($this->sucursal, '2026-10-30')->firstWhere('IdProducto', $this->pan->IdProducto);
        $this->assertEqualsWithDelta(270, $fila->reparto, 0.001);
        $this->assertEqualsWithDelta(10, $fila->baja, 0.001);
        $this->assertEqualsWithDelta(720, $fila->sobra, 0.001);

        // Anulado, todo el pan vuelve como si no hubiera salido
        $this->post(route('panaderia.reparto.anular', $reparto->id))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1000, $this->stock($this->pan), 0.001);
        $this->assertSame('ANULADA', DB::table('mermas')->where('merma_id', $det->merma_id ?? DB::table('pan_reparto_detalle')->value('merma_id'))->value('estado'));
    }
}

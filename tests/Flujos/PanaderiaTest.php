<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Support\DemoDatos;
use App\Support\Panaderia;
use App\Support\PanaderiaPagos;
use App\Support\PanaderiaReparto;
use App\Support\VentaDirecta;
use Illuminate\Support\Carbon;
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
        $this->post(route('panaderia.producir'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA',
            'lineas' => [$this->pan->IdProducto => ['tandas' => 2, 'producido' => 1950]]])->assertSessionHasNoErrors()->assertRedirect();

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

    public function test_varios_panes_se_registran_de_una_vez_y_si_uno_falla_no_se_guarda_ninguno(): void
    {
        $yema = $this->producto('PAN DE YEMA', 0.30);
        $this->post(route('panaderia.recetas.guardar'), ['IdProducto' => $yema->IdProducto, 'rendimiento' => 500, 'tanda' => 'BOLSA', 'lineas' => [
            ['insumo' => $this->harina->IdProducto, 'cantidad' => 25, 'umecod' => 'KGM'],
        ]])->assertSessionHasNoErrors();

        // Uno sin bolsas: no se guarda nada
        $this->post(route('panaderia.producir'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA',
            'lineas' => [$this->pan->IdProducto => ['tandas' => 1], $yema->IdProducto => ['tandas' => '', 'producido' => 300]]])
            ->assertSessionHas('error', 'Pon cuántas bolsas de PAN DE YEMA.');
        $this->assertSame(0, DB::table('pan_producciones')->count());

        $this->post(route('panaderia.producir'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA',
            'lineas' => [$this->pan->IdProducto => ['tandas' => 1, 'producido' => ''], $yema->IdProducto => ['tandas' => 0.5, 'producido' => 240]]])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Producción registrada: 1,240 panes.');
        $this->assertEqualsWithDelta(1000, $this->stock($this->pan), 0.001);
        $this->assertEqualsWithDelta(240, $this->stock($yema), 0.001);
        $this->assertEqualsWithDelta(37.5, $this->stock($this->harina), 0.001);
    }

    public function test_un_pan_sin_receta_no_se_produce(): void
    {
        $otro = $this->producto('PAN DE YEMA', 0.30);
        $this->post(route('panaderia.producir'), ['fecha' => '2026-10-30', 'turno' => 'TARDE', 'lineas' => [$otro->IdProducto => ['tandas' => 1]]])
            ->assertSessionHas('error', 'Ese pan no tiene receta.');
        $this->assertSame(0, DB::table('pan_producciones')->count());
    }

    public function test_el_cuadre_compara_lo_producido_con_lo_vendido_y_lo_dado_de_baja(): void
    {
        $this->post(route('panaderia.producir'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA', 'lineas' => [$this->pan->IdProducto => ['tandas' => 1]]]);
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
        $this->post(route('panaderia.producir'), ['fecha' => $fecha, 'turno' => $turno, 'lineas' => [$this->pan->IdProducto => ['tandas' => $bolsas]],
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

    private function bodega(string $nombre = 'BODEGA ROSITA'): int
    {
        return DB::table('cliente')->insertGetId(['clinom' => $nombre, 'clinum' => '', 'rucemp' => $this->usuario->IdEmpresa, 'cliest' => 'Activo']);
    }

    public function test_el_reparto_pasa_a_boleta_al_credito_y_sale_del_saldo_de_la_bodega(): void
    {
        $this->producir([]);
        $bodega = $this->bodega();
        $this->post(route('panaderia.reparto.salida'), ['fecha' => '2026-10-30', 'turno' => 'MADRUGADA', 'clicod' => $bodega,
            'lineas' => [['IdProducto' => $this->pan->IdProducto, 'llevado' => 300, 'precio' => 0.18]]])->assertSessionHasNoErrors();
        $reparto = DB::table('pan_repartos')->first();
        $this->post(route('panaderia.reparto.liquidar', $reparto->id), ['lineas' => []])->assertSessionHasNoErrors();
        $this->get(route('panaderia.reparto.ver', $reparto->id))->assertOk()->assertSee('Emitir boleta o factura');

        $this->post(route('panaderia.reparto.comprobante', $reparto->id), ['tdocod' => '03', 'clinum' => '12345678', 'clinom' => 'BODEGA ROSITA', 'forma' => 'CREDITO'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $cpe = (int) DB::table('pan_repartos')->value('cpe_id');
        $this->assertEqualsWithDelta(54, (float) DB::table('cuentas_cobrar')->where('IdCpe_cabecera', $cpe)->value('saldo'), 0.001);
        // El pan no sale dos veces y la deuda ya no está en el saldo de la bodega sino en Cuentas por cobrar
        $this->assertEqualsWithDelta(700, $this->stock($this->pan), 0.001);
        $this->assertEqualsWithDelta(0, PanaderiaReparto::saldos($this->sucursal)->firstWhere('clicod', $bodega)?->saldo ?? 0, 0.001);
        $this->assertSame('12345678', DB::table('cliente')->where('clicod', $bodega)->value('clinum'));
        $fila = Panaderia::cuadre($this->sucursal, '2026-10-30')->firstWhere('IdProducto', $this->pan->IdProducto);
        $this->assertEqualsWithDelta(300, $fila->vendido, 0.001);
        $this->assertEqualsWithDelta(0, $fila->reparto, 0.001);

        $this->post(route('panaderia.reparto.comprobante', $reparto->id), ['tdocod' => '03', 'clinum' => '12345678', 'clinom' => 'X', 'forma' => 'CREDITO'])
            ->assertSessionHas('error', 'Ese reparto ya tiene su comprobante.');
    }

    public function test_los_pedidos_fijos_se_cargan_una_vez_por_dia_con_el_precio_de_la_bodega(): void
    {
        $bodega = $this->bodega();
        DB::table('pan_precios_cliente')->insert(['clicod' => $bodega, 'IdProducto' => $this->pan->IdProducto, 'precio' => 0.17, 'id_empresa_negocio' => $this->sucursal]);
        // 2026-10-30 es viernes (5): el pedido de lunes a viernes entra; el de solo domingo no
        $this->post(route('panaderia.reparto.fijos.guardar'), ['clicod' => $bodega, 'turno' => 'MADRUGADA', 'dias' => [1, 2, 3, 4, 5],
            'lineas' => [['IdProducto' => $this->pan->IdProducto, 'cantidad' => 100]]])->assertSessionHasNoErrors();
        $this->post(route('panaderia.reparto.fijos.guardar'), ['clicod' => $this->bodega('BODEGA DOMINGO'), 'turno' => 'MADRUGADA', 'dias' => [7],
            'lineas' => [['IdProducto' => $this->pan->IdProducto, 'cantidad' => 50]]])->assertSessionHasNoErrors();
        $this->get(route('panaderia.reparto', ['fecha' => '2026-10-30']))->assertOk()->assertSee('pedido(s) fijo(s) por cargar', false);
        $this->get(route('panaderia.reparto.fijos'))->assertOk()->assertSee('BODEGA ROSITA');

        $this->post(route('panaderia.reparto.fijos.cargar'), ['fecha' => '2026-10-30'])->assertSessionHas('success', 'Se cargaron 1 repartos de pedidos fijos.');
        $this->post(route('panaderia.reparto.fijos.cargar'), ['fecha' => '2026-10-30'])->assertSessionHas('success', 'No había pedidos fijos por cargar.');
        $this->assertSame(1, DB::table('pan_repartos')->count());
        $this->assertEqualsWithDelta(17, (float) DB::table('pan_repartos')->value('importe'), 0.001);
    }

    public function test_el_encargo_sale_con_adelanto_y_no_se_entrega_debiendo(): void
    {
        $torta = $this->producto('TORTA DE CHOCOLATE', 50);
        $this->post(route('panaderia.encargos.crear'), ['tdocod' => '03', 'clinum' => '45678912', 'clinom' => 'Maria Lopez', 'telefono' => '987654321',
            'IdProducto' => $torta->IdProducto, 'cantidad' => 1, 'precio' => 50, 'detalle' => 'Feliz cumple Ana', 'fecha_entrega' => '2026-10-31',
            'adelanto' => 20, 'id_med_pag' => $this->efectivo])->assertSessionHasNoErrors()->assertSessionHas('success');
        $e = DB::table('pan_encargos')->first();
        $this->assertEqualsWithDelta(30, (float) DB::table('cuentas_cobrar')->where('IdCpe_cabecera', $e->IdCpe_cabecera)->value('saldo'), 0.001);
        $this->get(route('panaderia.encargos'))->assertOk()->assertSee('Feliz cumple Ana')->assertSee('Debe S/ 30.00');
        $this->get(route('panaderia.produccion', ['fecha' => '2026-10-31']))->assertOk()->assertSee('Encargos para este día');

        $this->post(route('panaderia.encargos.estado', $e->id), ['estado' => 'ENTREGADO'])->assertSessionHas('error', 'Falta cobrar S/ 30.00. Cóbralo antes de entregar.');
        $this->post(route('panaderia.encargos.cobrar', $e->id), ['monto' => 30, 'id_med_pag' => $this->efectivo])->assertSessionHasNoErrors();
        $this->post(route('panaderia.encargos.estado', $e->id), ['estado' => 'ENTREGADO'])->assertSessionHasNoErrors();
        $this->assertSame('ENTREGADO', DB::table('pan_encargos')->value('estado'));
        $this->get(route('panaderia.encargos.whatsapp', $e->id))->assertRedirect()->assertRedirectContains('wa.me/51987654321');
    }

    public function test_sugiere_cuanto_hornear_con_lo_que_salio_el_mismo_dia_las_semanas_pasadas(): void
    {
        // Hace una semana (también viernes) se vendieron 800 panes: promedio de 4 semanas = 200 → media bolsa de 1000
        $this->producir([], 1, 'MADRUGADA', '2026-10-23');
        Carbon::setTestNow('2026-10-23 10:00:00');
        VentaDirecta::registrar($this->usuario, $this->venta([[$this->pan, 800]]), 'PV');
        Carbon::setTestNow('2026-10-30 12:00:00');

        $s = Panaderia::sugerencia($this->sucursal, '2026-10-30')->firstWhere('id', $this->pan->IdProducto);
        $this->assertEqualsWithDelta(200, $s['panes'], 0.001);
        $this->assertEqualsWithDelta(0.5, $s['bolsas'], 0.001);
        $this->get(route('inicio'))->assertOk()->assertSee('Para hornear hoy');

        $r = Panaderia::reporte($this->sucursal, '2026-10-01', '2026-10-30');
        $this->assertEqualsWithDelta(1000, $r['totales']['producido'], 0.001);
        $this->assertEqualsWithDelta(800, $r['totales']['vendido'], 0.001);
        $this->get(route('panaderia.reportes', ['desde' => '2026-10-01', 'hasta' => '2026-10-30']))->assertOk()->assertSee('Ganancia estimada');
    }

    public function test_la_demo_de_panaderia_carga_tres_semanas_sin_duplicar(): void
    {
        (new DemoDatos($this->usuario))->cargar(['panaderia']);
        (new DemoDatos($this->usuario))->cargar(['panaderia']);

        $this->assertSame(63, DB::table('pan_producciones')->where('id_empresa_negocio', $this->sucursal)->count());
        $this->assertSame(5, DB::table('pan_fijos')->where('id_empresa_negocio', $this->sucursal)->count());
        // Hoy: el reparto de los pedidos fijos en ruta; los días pasados, liquidados y sin sobrante
        $this->assertSame(5, DB::table('pan_repartos')->where('fecha', '2026-10-30')->where('estado', 'RUTA')->count());
        $this->assertSame(100, DB::table('pan_repartos')->where('estado', 'LIQUIDADO')->count());
        $ayer = Panaderia::cuadre($this->sucursal, '2026-10-29');
        $this->assertGreaterThan(0, $ayer->sum('reparto'));
        $this->assertEqualsWithDelta(0, $ayer->sum('sobra'), 0.001);
        $this->assertSame(4, DB::table('pan_pagos')->where('estado', 'ACTIVO')->count());
        $this->assertNotEmpty(Panaderia::sugerencia($this->sucursal, '2026-10-30'));
    }
}

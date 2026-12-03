<?php

namespace Tests\Flujos;

use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Support\Sunat\SunatService;
use Illuminate\Support\Facades\DB;

/** Detracciones (SPOT): la factura sujeta lleva su código, porcentaje, monto y la cuenta del Banco de la Nación */
class DetraccionesTest extends FlujoTestCase
{
    private function empresa(bool $auto = false, ?string $cuenta = '00-123-456789'): void
    {
        Empresa::where('IdEmpresa', $this->usuario->IdEmpresa)->update(['detraccion_cuenta' => $cuenta, 'detraccion_codigo' => '022', 'detraccion_auto' => $auto]);
    }

    private function factura(float $precio, array $extra = []): array
    {
        return $extra + $this->venta([[$this->producto('ASESORIA CONTABLE '.uniqid(), $precio), 1]], '01');
    }

    private function xml(int $id): object
    {
        $sunat = new SunatService(Empresa::findOrFail($this->usuario->IdEmpresa), EmpresaNegocio::findOrFail($this->sucursal));

        return (new \ReflectionMethod($sunat, 'construirComprobante'))->invoke($sunat, $this->cabecera($id));
    }

    public function test_la_factura_con_detraccion_va_con_su_monto_cuenta_y_operacion_1001(): void
    {
        $this->empresa();
        $id = (int) $this->postJson(route('pv.registrar'), $this->factura(1180, ['detraccion_codigo' => '022']))->assertJson(['estado' => 'success'])->json('id');

        $c = $this->cabecera($id);
        $this->assertSame(['022', 12.0, 142.0, '1001'], [$c->detraccion_codigo, (float) $c->detraccion_porcentaje, (float) $c->detraccion_monto, $c->topcod],
            '12% de S/ 1,180 = 141.60: se redondea sin decimales.');
        $doc = $this->xml($id);
        $this->assertSame(['1001', '022', 12.0, 142.0, '00-123-456789', '001'], [$doc->getTipoOperacion(), $doc->getDetraccion()->getCodBienDetraccion(),
            $doc->getDetraccion()->getPercent(), $doc->getDetraccion()->getMount(), $doc->getDetraccion()->getCtaBanco(), $doc->getDetraccion()->getCodMedioPago()]);
        $this->assertContains('2006', array_map(fn ($l) => $l->getCode(), $doc->getLegends()));
        $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertSee('Sistema de Pago de Obligaciones Tributarias')
            ->assertSee('00-123-456789');
    }

    public function test_al_credito_la_cuota_es_el_neto_sin_la_detraccion(): void
    {
        $this->empresa();
        $datos = $this->factura(2000, ['detraccion_codigo' => '022', 'estadopago' => $this->credito, 'fecVen' => now()->addDays(30)->toDateString(),
            'cuotas' => [['fecha' => now()->addDays(15)->toDateString(), 'monto' => 1000], ['fecha' => now()->addDays(30)->toDateString(), 'monto' => 1000]]]);
        unset($datos['id_med_pag'], $datos['mon_med_pag'], $datos['paga']);

        $id = (int) $this->postJson(route('pv.registrar'), $datos)->assertJson(['estado' => 'success'])->json('id');

        // 12% de 2,000 = 240: a la última cuota se le descuenta
        $this->assertEquals([1000.0, 760.0], DB::table('cpe_cuotas')->where('IdCpe_cabecera', $id)->orderBy('numero')->pluck('monto')->map(fn ($m) => (float) $m)->all());
        $this->assertEquals(1760.0, $this->xml($id)->getFormaPago()->getMonto(), 'SUNAT: neto pendiente de pago = total − detracción.');
    }

    public function test_automatica_solo_en_facturas_desde_700_y_nunca_en_boletas(): void
    {
        $this->empresa(auto: true);

        $grande = (int) $this->postJson(route('pv.registrar'), $this->factura(800))->assertJson(['estado' => 'success'])->json('id');
        $chica = (int) $this->postJson(route('pv.registrar'), $this->factura(500))->assertJson(['estado' => 'success'])->json('id');
        $boleta = (int) $this->postJson(route('pv.registrar'), $this->venta([[$this->producto('ASESORIA '.uniqid(), 900), 1]], '03'))->json('id');
        // El cajero la quitó en esa factura
        $quitada = (int) $this->postJson(route('pv.registrar'), $this->factura(900, ['detraccion_codigo' => '']))->json('id');

        $this->assertSame(['022', null, null, null], [$this->cabecera($grande)->detraccion_codigo, $this->cabecera($chica)->detraccion_codigo,
            $this->cabecera($boleta)->detraccion_codigo, $this->cabecera($quitada)->detraccion_codigo]);
    }

    public function test_sin_cuenta_del_banco_de_la_nacion_no_deja_emitirla(): void
    {
        $this->empresa(cuenta: null);

        $this->postJson(route('pv.registrar'), $this->factura(1000, ['detraccion_codigo' => '022']))
            ->assertJsonFragment(['mensaje' => 'Para la detracción falta la cuenta del Banco de la Nación: ponla en Mantenimiento › Empresas.']);
    }
}

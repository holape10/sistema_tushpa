<?php

namespace Tests\Flujos;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** QR de cobro de un medio de pago (Yape, Plin…): se sube en Medios de pago y el Punto Venta lo muestra al cobrar */
class QrMedioPagoTest extends FlujoTestCase
{
    /** @var list<string> imágenes creadas en la prueba (se borran al final) */
    private array $creadas = [];

    protected function tearDown(): void
    {
        foreach ($this->creadas as $ruta) {
            @unlink(public_path($ruta));
        }
        parent::tearDown();
    }

    public function test_el_qr_se_sube_se_muestra_en_el_punto_venta_y_se_quita(): void
    {
        $yape = DB::table('medios_pagos')->insertGetId(['nom_med_pag' => 'YAPE', 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'predeterminado' => '0']);

        $this->get(route('mediospagos.edit', $yape))->assertOk()->assertSee('QR de cobro');
        $this->put(route('mediospagos.update', $yape), ['nom_med_pag' => 'YAPE', 'qr' => UploadedFile::fake()->image('mi-qr.png', 300, 300)])
            ->assertRedirect(route('mediospagos.index'));
        $qr = (string) DB::table('medios_pagos')->where('id_med_pag', $yape)->value('qr');
        $this->creadas[] = $qr;
        $this->assertStringStartsWith('imagenes/qr/', $qr);
        $this->assertFileExists(public_path($qr));

        // El Punto Venta lo trae con su medio y muestra el aviso de cobro con QR
        $this->get(route('pv.index'))->assertOk()->assertSee(str_replace('/', '\\/', asset($qr)), false)->assertSee('Ya pagó: cobrar e imprimir');

        // Un archivo que no es imagen no se acepta
        $this->put(route('mediospagos.update', $yape), ['nom_med_pag' => 'YAPE', 'qr' => UploadedFile::fake()->create('virus.php', 10)])->assertSessionHasErrors('qr');

        $this->put(route('mediospagos.update', $yape), ['nom_med_pag' => 'YAPE', 'quitar_qr' => 1]);
        $this->assertNull(DB::table('medios_pagos')->where('id_med_pag', $yape)->value('qr'));
        $this->assertFileDoesNotExist(public_path($qr), 'La imagen anterior se borra.');
    }

    public function test_la_comision_se_configura_y_se_suma_al_cobrar_en_la_pc_y_en_el_celular(): void
    {
        $this->post(route('mediospagos.store'), ['nom_med_pag' => 'TARJETA', 'comision' => 4])->assertRedirect(route('mediospagos.index'));
        $tarjeta = DB::table('medios_pagos')->where('id_empresa_negocio', $this->sucursal)->where('nom_med_pag', 'TARJETA')->value('id_med_pag');
        $this->get(route('mediospagos.index'))->assertOk()->assertSee('4%');
        $this->put(route('mediospagos.update', $tarjeta), ['nom_med_pag' => 'TARJETA', 'comision' => 90])->assertSessionHasErrors('comision');

        $llave = $this->producto('LLAVE TERMICA', 45, 10);
        foreach (['pv.registrar', 'pos.registrar'] as $ruta) {
            $id = $this->postJson(route($ruta), $this->venta([[$llave, 1]], '03', ['id_med_pag' => [$tarjeta], 'mon_med_pag' => [45]]))->assertJson(['estado' => 'success'])->json('id');

            $this->assertEquals(46.80, (float) $this->cabecera($id)->ccaitv, $ruta);
            $this->assertEquals(46.80, (float) DB::table('venta_medio_pago')->where('IdCpe_cabecera', $id)->value('monto'));
            $this->assertSame('RECARGO PAGO CON TARJETA (4%)', DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->whereNull('IdProducto')->value('cdedes'));
        }

        // Con efectivo no hay recargo, y al borrarle el porcentaje a la tarjeta tampoco
        $id = $this->postJson(route('pos.registrar'), $this->venta([[$llave, 1]]))->json('id');
        $this->assertEquals(45.0, (float) $this->cabecera($id)->ccaitv);
        $this->put(route('mediospagos.update', $tarjeta), ['nom_med_pag' => 'TARJETA', 'comision' => '']);
        $this->assertNull(DB::table('medios_pagos')->where('id_med_pag', $tarjeta)->value('comision'));
    }
}

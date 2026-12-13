<?php

namespace Tests\Flujos;

use App\Models\Empresa;
use App\Support\Impresion\ComprobantePdf;
use App\Support\QrPago;
use App\Support\VentaDirecta;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Cuentas bancarias de la empresa: se configuran en Empresa y salen solo en el comprobante A4 */
class CuentasBancariasA4Test extends FlujoTestCase
{
    public function test_se_guardan_solo_las_cuentas_completas(): void
    {
        $empresa = Empresa::find($this->usuario->IdEmpresa);

        $this->patch(route('empresas.update', $empresa->IdEmpresa), ['nomEmpresa' => $empresa->NomEmpresa, 'dirEmpresa' => $empresa->DirEmpresa,
            'produccion' => $empresa->produccion, 'txtWsUsuario' => 'MODDATOS', 'envio' => 0, 'icbper' => 0.5, 'tip_env_fac' => '01', 'cuentas' => [
                ['banco' => 'bcp', 'moneda' => 'PEN', 'numero' => '191-1234567-0-12', 'cci' => '00219100123456701255'],
                ['banco' => 'interbank', 'moneda' => 'USD', 'numero' => '', 'cci' => '00389801234567890143'],
                ['banco' => '', 'moneda' => 'PEN', 'numero' => '999', 'cci' => ''],
            ]])->assertSessionHasNoErrors();

        $this->assertSame([
            ['banco' => 'BCP', 'moneda' => 'PEN', 'numero' => '191-1234567-0-12', 'cci' => '00219100123456701255'],
            ['banco' => 'INTERBANK', 'moneda' => 'USD', 'numero' => '', 'cci' => '00389801234567890143'],
        ], $empresa->fresh()->cuentas_bancarias);
    }

    public function test_salen_en_el_a4_y_no_en_el_ticket(): void
    {
        Empresa::where('IdEmpresa', $this->usuario->IdEmpresa)->update(['cuentas_bancarias' => json_encode([
            ['banco' => 'BCP', 'moneda' => 'PEN', 'numero' => '191-1234567-0-12', 'cci' => '00219100123456701255']])]);
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CEMENTO', 30, 10), 1]], '01'), 'PV');

        $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()
            ->assertSee('CUENTAS BANCARIAS')->assertSee('191-1234567-0-12')->assertSee('00219100123456701255');
        $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'TICKET']))->assertOk()->assertDontSee('00219100123456701255');
        $this->assertStringStartsWith('%PDF', ComprobantePdf::generar($id)[1]);

        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['diseno_a4' => 'SIMPLE']);
        $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertSee('00219100123456701255');
    }

    public function test_el_a4_muestra_con_que_medio_se_pago_en_los_dos_disenos(): void
    {
        $yape = DB::table('medios_pagos')->insertGetId(['nom_med_pag' => 'YAPE', 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'predeterminado' => '0']);
        $soloYape = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CEMENTO', 30, 10), 1]], '01', ['id_med_pag' => [$yape], 'mon_med_pag' => [30]]), 'PV');
        $mixto = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('FIERRO', 50, 10), 1]], '01',
            ['id_med_pag' => [$yape, $this->efectivo], 'mon_med_pag' => [20, 30]]), 'PV');

        foreach (['MODERNO', 'SIMPLE'] as $diseno) {
            DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['diseno_a4' => $diseno]);
            $this->get(route('cobros.voucher', ['id' => $soloYape, 'formato' => 'A4']))->assertOk()->assertSee('YAPE')->assertDontSee('YAPE S/');
            $this->get(route('cobros.voucher', ['id' => $mixto, 'formato' => 'A4']))->assertOk()->assertSee('YAPE S/ 20.00');
        }
    }

    public function test_el_a4_simple_lleva_el_giro_y_no_repite_la_direccion_ya_escrita(): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['diseno_a4' => 'SIMPLE', 'direccion' => 'AV. ALMIRANTE GRAU 1656',
            'cabecera_a4' => 'PRINCIPAL: AV. ALMIRANTE GRAU 1656 - SUCURSAL: CAL. LOS TRIUNFADORES', 'giro_a4' => 'VENTA DE ARENA BLANCA Y AMARILLA',
            'telefono' => '917 872369 - 933 902802 - 991 409574 - 965 936588']);
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('ARENA', 500, 10), 1]], '01'), 'PV');

        $html = $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()
            ->assertSee('VENTA DE ARENA BLANCA Y AMARILLA')->assertSee('CELULAR: 917 872369 - 933 902802 - 991 409574 - 965 936588')
            ->assertSee('CANCELADO')->getContent();
        $this->assertSame(1, substr_count($html, 'AV. ALMIRANTE GRAU 1656'), 'La dirección ya está en las líneas extra: no se repite.');
    }

    public function test_la_leyenda_de_la_amazonia_solo_sale_en_sucursales_exoneradas(): void
    {
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CEMENTO', 30, 10), 1]], '01'), 'PV');
        $leyenda = 'TRANSFERIDOS EN LA AMAZON';

        foreach (['MODERNO', 'SIMPLE'] as $diseno) {
            DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['tip_igv_pred' => '10', 'diseno_a4' => $diseno]);
            $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertDontSee($leyenda);
            DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['tip_igv_pred' => '20']);
            $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertSee($leyenda);
        }
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['tip_igv_pred' => '10']);
        $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'TICKET']))->assertOk()->assertDontSee($leyenda);
    }

    public function test_el_qr_de_pago_se_sube_en_empresa_sale_en_el_a4_y_se_puede_quitar(): void
    {
        $empresa = Empresa::find($this->usuario->IdEmpresa);
        $form = ['nomEmpresa' => $empresa->NomEmpresa, 'dirEmpresa' => $empresa->DirEmpresa, 'produccion' => $empresa->produccion,
            'txtWsUsuario' => $empresa->wsusuario, 'envio' => 0, 'icbper' => 0.5, 'tip_env_fac' => '01'];
        $ruta = public_path(QrPago::ruta($empresa->IdEmpresa));
        $rutaPrecuenta = public_path(QrPago::ruta($empresa->IdEmpresa, QrPago::PRECUENTA));
        try {
            $this->patch(route('empresas.update', $empresa->IdEmpresa), $form + ['qr_pago' => UploadedFile::fake()->image('qr.jpg', 700, 940),
                'qr_precuenta' => UploadedFile::fake()->image('solo-qr.png', 300, 300)])->assertSessionHasNoErrors();
            $this->assertFileExists($ruta);
            $this->assertFileExists($rutaPrecuenta);
            $this->assertSame(IMAGETYPE_PNG, getimagesize($ruta)[2]);

            $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CEMENTO', 30, 10), 1]], '13'), 'PV');
            foreach (['MODERNO', 'SIMPLE'] as $diseno) {
                DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['diseno_a4' => $diseno]);
                $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertSee(QrPago::ruta($empresa->IdEmpresa))
                    ->assertDontSee('qr-precuenta-');
            }

            $this->patch(route('empresas.update', $empresa->IdEmpresa), $form + ['quitar_qr_pago' => 1])->assertSessionHasNoErrors();
            $this->assertFileDoesNotExist($ruta);
            $this->assertFileExists($rutaPrecuenta, 'Quitar el del A4 no toca el de la precuenta.');
            $this->get(route('cobros.voucher', ['id' => $id, 'formato' => 'A4']))->assertOk()->assertDontSee('qr-pago-');
        } finally {
            @unlink($ruta);
            @unlink($rutaPrecuenta);
        }
    }
}

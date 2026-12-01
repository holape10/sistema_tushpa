<?php

namespace Tests\Flujos;

use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Promotores de discoteca: su comisión es un % de lo que consumen sus mesas, y de noche cuenta la noche que se atendió */
class ComisionPromotoresTest extends FlujoTestCase
{
    private function promotor(): int
    {
        $p = $this->usuario->replicate();
        $p->email = 'promotor'.uniqid().'@prueba.test';
        $p->apeusu = 'JUNIOR NOA';
        $p->save();
        DB::table('role_user')->insert(['role_id' => 13, 'user_IdUsuario' => $p->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        return (int) $p->IdUsuario;
    }

    public function test_la_comision_sale_del_porcentaje_de_cada_promotor(): void
    {
        $promotor = $this->promotor();
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CARTAVIO SELECTO', 150), 2]]), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['promotor_id' => $promotor]);

        $this->postJson(route('promotores.comision', $promotor), ['porcentaje' => 10])->assertOk();
        $this->postJson(route('promotores.comision', $promotor), ['porcentaje' => 150])->assertStatus(422);

        $r = $this->get(route('promotores.index'))->assertOk()->assertSee('Comisión de cada promotor');
        $fila = $r->viewData('ranking')->firstWhere('id', $promotor);
        $this->assertSame([300.0, 10.0, 30.0], [$fila->total, $fila->porcentaje, $fila->comision]);
        $this->assertSame(30.0, $r->viewData('comision'));
    }

    public function test_de_noche_la_madrugada_cuenta_en_la_noche_anterior(): void
    {
        $promotor = $this->promotor();
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['atiende_de_noche' => true]);
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('BUCKET CORONA', 80), 1]]), 'PV');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['promotor_id' => $promotor, 'fecha_hora' => '2026-10-31 02:00:00']);

        $r = $this->get(route('promotores.index', ['desde' => '2026-10-30', 'hasta' => '2026-10-30']))->assertOk()->assertSee('Esta noche');
        $this->assertSame(80.0, $r->viewData('total'), 'Lo del sábado 2 am va en la noche del viernes.');
    }
}

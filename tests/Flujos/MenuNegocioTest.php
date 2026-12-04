<?php

namespace Tests\Flujos;

use App\Models\Central\Cliente;
use App\Support\MenuNegocio;
use App\Support\Rubros;
use Illuminate\Support\Facades\DB;

/** Cada negocio ve solo las opciones del menú que le sirven (no se borra nada: solo se oculta) */
class MenuNegocioTest extends FlujoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MenuNegocio::olvidar();
    }

    protected function tearDown(): void
    {
        MenuNegocio::olvidar();
        parent::tearDown();
    }

    private function rubro(string $rubro): void
    {
        app()->instance('tenancy.cliente', new Cliente(['rubro' => $rubro]));
    }

    /** @return array<int, string> las direcciones que quedan en el menú */
    private function menu(array $urls): array
    {
        MenuNegocio::olvidar();

        return Rubros::filtrarMenu(collect($urls)->map(fn ($u) => (object) ['mod_url' => $u]))->pluck('mod_url')->all();
    }

    private function empresa(array $datos): void
    {
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update($datos);
    }

    public function test_un_restaurante_no_ve_el_modo_discoteca_y_una_discoteca_no_ve_la_cocina(): void
    {
        $this->rubro('RESTOBAR');
        $urls = ['/comandas', '/discoteca', '/dedicatorias', '/promotores', '/cocina', '/delivery'];

        $this->assertSame(['/comandas', '/cocina', '/delivery'], $this->menu($urls), 'Sin elegir y sin usar nada de discoteca: restaurante.');

        $this->empresa(['tipo_local' => 'DISCOTECA']);
        $this->assertSame(['/comandas', '/discoteca', '/dedicatorias', '/promotores'], $this->menu($urls));

        $this->empresa(['tipo_local' => 'AMBOS']);
        $this->assertSame($urls, $this->menu($urls));
    }

    public function test_si_ya_usa_la_discoteca_sin_haber_elegido_ve_ambos(): void
    {
        $this->rubro('RESTOBAR');
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)
            ->update(['discoteca' => json_encode(['bolsa' => true])]);

        $this->assertContains('/discoteca', $this->menu(['/discoteca', '/cocina']));
        $this->assertContains('/cocina', $this->menu(['/discoteca', '/cocina']));
    }

    public function test_tomar_pedido_solo_si_alguna_sucursal_trabaja_con_pedidos(): void
    {
        $this->rubro('GENERAL');
        DB::table('empresa_negocios')->where('IdEmpresa', $this->usuario->IdEmpresa)->update(['trabaja_pedidos' => false]);
        $this->assertNotContains('/pedidos', $this->menu(['/pedidos', '/punto-venta']));

        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['trabaja_pedidos' => true]);
        $this->assertContains('/pedidos', $this->menu(['/pedidos', '/punto-venta']));
    }

    public function test_lo_de_otro_rubro_se_oculta_salvo_que_ya_lo_haya_usado(): void
    {
        $this->rubro('FARMACIA');
        $urls = ['/pv-farmacia', '/pv-grifo', '/hotel', '/proformas'];

        $this->assertSame(['/pv-farmacia', '/proformas'], $this->menu($urls));

        DB::table('menu_uso')->insert(['IdUsuario' => $this->usuario->IdUsuario, 'ruta' => '/hotel/reporte', 'veces' => 3, 'ultimo' => now()]);
        $this->assertSame(['/pv-farmacia', '/hotel', '/proformas'], $this->menu($urls));
    }

    public function test_ver_todas_las_opciones_apaga_lo_oculto_salvo_el_tipo_de_local(): void
    {
        $this->rubro('RESTOBAR');
        $this->empresa(['tipo_local' => 'RESTAURANTE', 'menu_completo' => true]);

        $this->assertSame(['/pedidos', '/pv-grifo', '/cocina'], $this->menu(['/pedidos', '/pv-grifo', '/discoteca', '/cocina']));
    }

    public function test_se_guarda_desde_editar_empresa(): void
    {
        $this->rubro('RESTOBAR');

        $this->patch(route('empresas.update', $this->usuario->IdEmpresa), ['nomEmpresa' => 'RESTAURANTE DE PRUEBA SAC', 'dirEmpresa' => 'JR. PRUEBA 123',
            'envio' => 1, 'txtWsUsuario' => 'USUARIO1', 'tipo_local' => 'DISCOTECA', 'menu_completo' => '1'])->assertRedirect()->assertSessionHasNoErrors();

        $empresa = DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->first();
        $this->assertSame('DISCOTECA', $empresa->tipo_local);
        $this->assertTrue((bool) $empresa->menu_completo);
    }
}

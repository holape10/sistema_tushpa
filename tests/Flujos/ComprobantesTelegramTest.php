<?php

namespace Tests\Flujos;

use App\Models\Central\Cliente;
use App\Support\ComprobantesTelegram;
use App\Support\VentaDirecta;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** La empresa dueña del sistema le emite a una empresa que usa el sistema: el PDF le llega por Telegram a sus administradores */
class ComprobantesTelegramTest extends FlujoTestCase
{
    private const CLIENTE = '20100070970';

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('central')->beginTransaction();
        config(['services.telegram.citas_token' => 'token-de-prueba', 'services.telegram.emisores' => '']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        // La empresa cliente usa el sistema (su base es la de esta prueba) y su administrador activó Telegram
        Cliente::create(['ruc' => self::CLIENTE, 'base_datos' => DB::connection()->getDatabaseName(), 'razon_social' => 'CLIENTE LIMA SAC', 'estado' => 'ACTIVO']);
        $admin = $this->usuario->replicate();
        $admin->email = 'admin'.uniqid().'@prueba.test';
        $admin->IdEmpresa = self::CLIENTE;
        $admin->telegram_chat_id = '555111';
        $admin->estusu = 1;
        $admin->save();
        DB::table('role_user')->insert(['role_id' => 2, 'user_IdUsuario' => $admin->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
    }

    protected function tearDown(): void
    {
        DB::connection('central')->rollBack();
        parent::tearDown();
    }

    private function emitir(): int
    {
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('SOPORTE MENSUAL', 200, 10), 1]], '01',
            ['tdicod' => '6', 'clinum' => self::CLIENTE, 'clinom' => 'CLIENTE LIMA SAC', 'clidir' => 'JR. PRUEBA 1']), 'PV');
        ComprobantesTelegram::enviarPendientes();

        return $id;
    }

    private function prender(bool $propia): void
    {
        config(['services.telegram.emisores' => $propia ? (string) $this->usuario->IdEmpresa : '']);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['telegram_comprobantes' => 1]);
    }

    public function test_la_empresa_propia_le_manda_el_pdf_por_telegram_al_cliente_que_usa_el_sistema(): void
    {
        $this->prender(true);

        $id = $this->emitir();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/sendDocument') && str_contains($r->body(), '555111') && str_contains($r->body(), '%PDF'));
        $this->assertSame(1, (int) DB::table('envios_telegram')->where('IdCpe_cabecera', $id)->value('enviados'));
        $this->assertSame([$id => 1], ComprobantesTelegram::enviados([$id]));
    }

    public function test_una_empresa_cualquiera_no_puede_mandar_por_el_bot(): void
    {
        $this->prender(false);

        $this->emitir();

        Http::assertNothingSent();
    }

    public function test_desde_el_panel_de_ventas_se_vuelve_a_mandar_de_un_clic(): void
    {
        $this->prender(true);
        $id = $this->emitir();

        $this->get(route('ventas.index'))->assertOk()->assertSee('TushpaTelegram.abrir('.$id, false);
        $this->postJson(route('ventas.telegram', $id))->assertOk()->assertJson(['ok' => true, 'bot' => true, 'enviados' => 1]);
        Http::assertSentCount(2);
    }

    public function test_sin_bot_el_panel_abre_el_telegram_del_que_vende(): void
    {
        $this->prender(false);
        $id = $this->emitir();

        $this->postJson(route('ventas.telegram', $id))->assertOk()->assertJson(['ok' => true, 'bot' => false]);
        Http::assertNothingSent();
    }

    public function test_apagado_en_la_sucursal_no_se_manda(): void
    {
        config(['services.telegram.emisores' => (string) $this->usuario->IdEmpresa]);

        $this->emitir();

        Http::assertNothingSent();
    }
}

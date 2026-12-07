<?php

namespace Tests\Flujos;

use App\Http\Controllers\Admin\MarcaController;
use App\Models\Central\Marca;
use App\Models\Central\Superadmin;
use App\Support\TelegramCitas;
use Illuminate\Http\Client\Request as Peticion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

/** Bot de Telegram por marca: los clientes de WILCAT se vinculan con ALERTAS WS y sus avisos salen por ese bot */
class TelegramMarcaTest extends FlujoTestCase
{
    private const TOKEN_MARCA = '7000001:AAmarcaMarcaMarcaMarcaMarcaMarca12345';

    private Marca $marca;

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('central')->beginTransaction();
        config(['services.telegram.citas_token' => '6000001:AAtushpaTushpaTushpaTushpaTushpa1234', 'cache.default' => 'array']);
        $this->marca = Marca::create(['nombre' => 'WILCAT', 'dominio' => 'wilcat'.uniqid().'.test', 'prefijo_bd' => 'bd_t'.substr(uniqid(), -6).'_',
            'telegram_token' => self::TOKEN_MARCA]);
        DB::connection('central')->table('clientes')->where('base_datos', DB::connection()->getDatabaseName())->delete();
        DB::connection('central')->table('clientes')->insert(['ruc' => '20999999990', 'razon_social' => 'EMPRESA DE LA MARCA',
            'base_datos' => DB::connection()->getDatabaseName(), 'marca_id' => $this->marca->id]);

        // Telegram de mentira: cada bot dice su nombre y solo el de la marca recibió el /start del cliente
        Http::fake(function (Peticion $p) {
            $deLaMarca = str_contains($p->url(), 'bot'.self::TOKEN_MARCA.'/');
            if (str_contains($p->url(), 'bot9999999:')) {
                return Http::response(['ok' => false, 'description' => 'Unauthorized'], 401);
            }
            if (str_ends_with($p->url(), '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['username' => $deLaMarca ? 'AlertasWsBot' : 'AlertasTushpaBot']]);
            }
            if (str_contains($p->url(), '/getUpdates')) {
                $codigo = DB::connection('central')->table('telegram_vinculos')->whereNull('chat_id')->value('codigo');

                return Http::response(['ok' => true, 'result' => $deLaMarca && $codigo ? [['update_id' => 1, 'message' => ['text' => "/start {$codigo}",
                    'chat' => ['id' => 9001], 'from' => ['first_name' => 'Wilder']]]] : []]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });
    }

    protected function tearDown(): void
    {
        DB::connection('central')->rollBack();
        parent::tearDown();
    }

    private function porBot(string $token, string $chat): \Closure
    {
        return fn (Peticion $p) => str_contains($p->url(), 'bot'.$token.'/sendMessage') && $p['chat_id'] === $chat;
    }

    public function test_el_cliente_de_la_marca_se_vincula_con_su_bot_y_sus_avisos_salen_por_ahi(): void
    {
        $enlace = $this->postJson(route('avisos_telegram.enlace', $this->usuario->IdUsuario))->assertJson(['ok' => true])->json('enlace');
        $this->assertStringStartsWith('https://t.me/AlertasWsBot?start=', $enlace);

        $this->assertSame(1, TelegramCitas::recibir());
        $this->assertEquals($this->marca->id, DB::connection('central')->table('telegram_vinculos')->where('chat_id', '9001')->value('marca_id'));
        Http::assertSent($this->porBot(self::TOKEN_MARCA, '9001'));

        TelegramCitas::enviar('9001', 'Anularon una venta');
        Http::assertSent(fn (Peticion $p) => str_contains($p->url(), 'bot'.self::TOKEN_MARCA.'/sendMessage') && $p['text'] === 'Anularon una venta');
    }

    public function test_quien_se_vinculo_antes_con_el_bot_de_tushpa_sigue_recibiendo_por_ese(): void
    {
        DB::connection('central')->table('telegram_vinculos')->insert(['codigo' => uniqid(), 'base' => DB::connection()->getDatabaseName(),
            'IdUsuario' => $this->usuario->IdUsuario, 'chat_id' => '555', 'created_at' => now(), 'vinculado_at' => now()]);

        TelegramCitas::enviar('555', 'Resumen del día');
        TelegramCitas::enviar('556', 'Sin vínculo');

        Http::assertSent($this->porBot(config('services.telegram.citas_token'), '555'));
        Http::assertSent($this->porBot(config('services.telegram.citas_token'), '556'));
        Http::assertNotSent(fn (Peticion $p) => str_contains($p->url(), self::TOKEN_MARCA));
    }

    /** Guarda la marca desde el panel, como el dueño del sistema */
    private function guardarMarca(array $datos): mixed
    {
        URL::defaults(['panelDominio' => 'tushpa.test']);
        Auth::guard('superadmin')->login(Superadmin::create(['nombre' => 'DUEÑO', 'email' => 'dueno'.uniqid().'@prueba.test', 'password' => 'clave-de-prueba', 'es_dueno' => true]));
        $request = Request::create('/marcas', 'POST', $datos + ['nombre' => 'WILCAT', 'dominio' => $this->marca->dominio, 'prefijo_bd' => $this->marca->prefijo_bd]);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        return app(MarcaController::class)->guardar($request, $this->marca->id);
    }

    public function test_el_token_del_bot_se_revisa_con_telegram_y_vacio_deja_el_que_tenia(): void
    {
        $this->guardarMarca(['telegram_token' => '9999999:AAnoexisteNoexisteNoexisteNoexiste12']);
        $this->assertSame(self::TOKEN_MARCA, $this->marca->fresh()->telegram_token);
        $this->assertSame('Telegram no reconoce ese token. Cópialo otra vez de @BotFather.', session('error'));

        $this->guardarMarca(['telegram_token' => '']);
        $this->assertSame(self::TOKEN_MARCA, $this->marca->fresh()->telegram_token);

        $this->guardarMarca(['telegram_token' => '', 'quitar_telegram' => '1']);
        $this->assertNull($this->marca->fresh()->telegram_token);
    }
}

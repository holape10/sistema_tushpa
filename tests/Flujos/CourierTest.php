<?php

namespace Tests\Flujos;

use App\Support\Colas;
use App\Support\Courier;
use Illuminate\Http\Client\Request as Peticion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Courier: el envío se registra, viaja en su manifiesto, llega, se entrega solo con la clave y el cliente lo sigue */
class CourierTest extends FlujoTestCase
{
    private int $origen;

    private int $destino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->origen = (int) Courier::agenciasPropias($this->usuario)->first()->age_id;
        // Agencia de un aliado (sin sucursal): la maneja la sucursal de origen
        $this->destino = DB::table('cou_agencias')->insertGetId(['nombre' => 'AGENCIA CENTRO', 'ciudad' => 'CUSCO', 'direccion' => 'AV. SOL 100', 'activo' => 1,
            'IdEmpresa' => $this->usuario->IdEmpresa]);
        DB::table('cou_tarifas')->insert(['origen_id' => $this->origen, 'destino_id' => $this->destino, 'base' => 15, 'kg_incluidos' => 1, 'por_kg' => 3,
            'sobre' => 8, 'domicilio' => 6, 'dias' => 2, 'IdEmpresa' => $this->usuario->IdEmpresa]);
    }

    /** Envío de 3 kg que paga quien recoge: 15 de base + 2 kg adicionales a 3 = 21 */
    private function registrar(): object
    {
        $id = $this->postJson(route('courier.guardar'), ['origen_id' => $this->origen, 'destino_id' => $this->destino,
            'rem_doc' => '70000101', 'rem_nombre' => 'María Ríos', 'rem_telefono' => '987000111',
            'des_doc' => '45100301', 'des_nombre' => 'Carlos Ríos', 'des_telefono' => '987000222',
            'entrega' => 'AGENCIA', 'pago' => 'DESTINO', 'paquetes' => [['tipo' => 'PAQUETE', 'cantidad' => 1, 'peso' => 3]]])
            ->assertJson(['ok' => true])->json('id');

        return DB::table('cou_envios')->where('env_id', $id)->first();
    }

    private function estado(object $e): string
    {
        return (string) DB::table('cou_envios')->where('env_id', $e->env_id)->value('estado');
    }

    public function test_viaja_en_su_manifiesto_llega_y_se_entrega_solo_con_la_clave_cobrando_al_recoger(): void
    {
        $e = $this->registrar();
        $this->assertSame([21.0, 'REGISTRADO'], [(float) $e->total, $e->estado]);

        $man = $this->postJson(route('courier.manifiestos.crear'), ['origen_id' => $this->origen, 'destino_id' => $this->destino, 'medio' => 'TERRESTRE'])
            ->assertJson(['ok' => true])->json('url');
        $manId = (int) basename($man);
        $this->postJson(route('courier.manifiestos.cargar', $manId), ['leido' => Courier::urlRastreo($e->codigo).'?b=1'])->assertJson(['ok' => true]);
        $this->postJson(route('courier.manifiestos.despachar', $manId))->assertJson(['ok' => true]);
        $this->assertSame('EN_TRANSITO', $this->estado($e));

        $this->postJson(route('courier.manifiestos.recibir', $manId), ['sin_escanear' => true])->assertJson(['ok' => true]);
        $this->assertSame('EN_DESTINO', $this->estado($e));

        // Sin la clave no se entrega; con ella se entrega y se emite el comprobante de lo que paga al recoger
        $this->postJson(route('courier.entregar', $e->env_id), ['clave' => $e->clave === '0000' ? '1111' : '0000'])
            ->assertJson(['ok' => false]);
        $this->assertSame('EN_DESTINO', $this->estado($e));
        $this->postJson(route('courier.entregar', $e->env_id), ['clave' => $e->clave, 'cobro' => ['tdocod' => '03', 'id_med_pag' => $this->efectivo]])
            ->assertJson(['ok' => true]);

        $entregado = DB::table('cou_envios')->where('env_id', $e->env_id)->first();
        $this->assertSame(['ENTREGADO', 'CARLOS RÍOS'], [$entregado->estado, $entregado->entregado_a]);
        $this->assertEquals(21, DB::table('cpe_cabecera')->where('IdCpe_cabecera', $entregado->IdCpe_cabecera)->value('ccaitv'));
        $this->get(route('rastreo.ver', $e->codigo))->assertOk()->assertSee('Entregado a CARLOS R.')->assertDontSee($e->clave.'</', false);
    }

    public function test_al_avanzar_ofrece_avisar_por_whatsapp_al_destinatario_y_al_remitente_con_su_clave(): void
    {
        $e = $this->registrar();
        $this->postJson(route('courier.avanzar'), ['ids' => [$e->env_id], 'estado' => 'EN_TRANSITO'])->assertJson(['ok' => true, 'avisar' => true]);

        $this->get(route('courier.ver', $e->env_id).'?avisar=1')->assertOk()->assertSee('avísale al cliente')
            ->assertSee('Al remitente')->assertSee(rawurlencode('Clave de recojo: '.$e->clave), false);
    }

    public function test_quien_sigue_la_guia_por_telegram_recibe_cada_paso_hasta_la_entrega(): void
    {
        DB::connection('central')->beginTransaction();
        config(['services.telegram.citas_token' => '6000001:AAtushpaTushpaTushpaTushpaTushpa1234', 'cache.default' => 'array']);
        Colas::$fingir = false;
        Http::fake(function (Peticion $p) {
            if (str_ends_with($p->url(), '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['username' => 'TushpaBot']]);
            }
            if (str_contains($p->url(), '/getUpdates')) {
                $codigo = DB::connection('central')->table('telegram_seguimientos')->whereNull('chat_id')->value('codigo');

                return Http::response(['ok' => true, 'result' => $codigo ? [['update_id' => 1, 'message' => ['text' => "/start {$codigo}",
                    'chat' => ['id' => 5005], 'from' => ['first_name' => 'Carlos']]]] : []]);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        });
        try {
            $e = $this->registrar();
            $this->get(route('rastreo.ver', $e->codigo))->assertOk()->assertSee('Avisarme por Telegram');
            $enlace = $this->postJson(route('rastreo.telegram', $e->codigo))->assertJson(['ok' => true])->json('enlace');
            $this->assertStringStartsWith('https://t.me/TushpaBot?start=', $enlace);
            $this->getJson(route('rastreo.telegram.listo', $e->codigo))->assertJson(['siguiendo' => true]);

            $this->postJson(route('courier.avanzar'), ['ids' => [$e->env_id], 'estado' => 'EN_TRANSITO'])->assertJson(['ok' => true]);
            $this->postJson(route('courier.avanzar'), ['ids' => [$e->env_id], 'estado' => 'EN_DESTINO'])->assertJson(['ok' => true]);
            $this->postJson(route('courier.entregar', $e->env_id), ['clave' => $e->clave, 'cobro' => ['tdocod' => '03', 'id_med_pag' => $this->efectivo]])
                ->assertJson(['ok' => true]);

            $mensajes = Http::recorded(fn (Peticion $p) => str_contains($p->url(), '/sendMessage') && $p['chat_id'] == 5005)
                ->map(fn ($par) => $par[0]['text'])->values()->all();
            $this->assertCount(4, $mensajes, 'Bienvenida, en camino, llegó y entregado');
            $this->assertStringContainsString('Ahora: Recibido en agencia', $mensajes[0]);
            $this->assertStringContainsString("Envío {$e->codigo}: Salió de la agencia de origen", $mensajes[1]);
            $this->assertStringContainsString('listo para recoger', $mensajes[2]);
            $this->assertStringContainsString('Entregado a CARLOS R.', $mensajes[3]);
            // Entregado: ya no se sigue
            $this->assertFalse(DB::connection('central')->table('telegram_seguimientos')->where('referencia', $e->codigo)->exists());
        } finally {
            Colas::$fingir = null;
            DB::connection('central')->rollBack();
        }
    }

    public function test_un_envio_entregado_ya_no_se_puede_seguir_por_telegram(): void
    {
        config(['services.telegram.citas_token' => '6000001:AAtushpaTushpaTushpaTushpaTushpa1234']);
        $e = $this->registrar();
        DB::table('cou_envios')->where('env_id', $e->env_id)->update(['estado' => 'ENTREGADO', 'entregado' => now()]);

        $this->get(route('rastreo.ver', $e->codigo))->assertOk()->assertDontSee('Avisarme por Telegram');
        $this->postJson(route('rastreo.telegram', $e->codigo))->assertNotFound();
    }

    public function test_sin_bot_de_telegram_el_rastreo_no_ofrece_avisos(): void
    {
        config(['services.telegram.citas_token' => null, 'services.telegram.token' => null]);
        $e = $this->registrar();

        $this->get(route('rastreo.ver', $e->codigo))->assertOk()->assertSee('Para CARLOS R.')->assertDontSee('Avisarme por Telegram');
    }
}

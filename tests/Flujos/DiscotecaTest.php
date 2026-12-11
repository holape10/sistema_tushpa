<?php

namespace Tests\Flujos;

use App\Support\CartaMesa;
use App\Support\Discoteca;
use App\Support\Precios;
use App\Support\VentaDirecta;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Modo discoteca: la bolsa de tragos, la pantalla de los televisores y la vigilancia de la noche (todo apagado hasta activarlo) */
class DiscotecaTest extends FlujoTestCase
{
    private function activar(array $config): void
    {
        Discoteca::guardarConfig($this->sucursal, $config + Discoteca::DEFECTO);
    }

    private function enBolsa(object $producto, float $min, float $max): void
    {
        DB::table('bolsa_tragos')->insert(['id_empresa_negocio' => $this->sucursal, 'IdProducto' => $producto->IdProducto, 'precio_min' => $min,
            'precio_max' => $max, 'activo' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Pedidos de comanda de ese producto hace un momento */
    private function pedido(object $producto, float $cantidad, ?int $mesa = null, ?Carbon $cuando = null): int
    {
        $ped = DB::table('pedidos')->insertGetId(['ped_tip' => 'Salon', 'ped_fec' => now()->toDateString(), 'fecha_hora' => $cuando ?? now(), 'ped_est' => 'Aperturado',
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'mes_id' => $mesa, 'ped_tot' => $cantidad * (float) $producto->propun]);
        DB::table('pedidos_detalle')->insert(['ped_id' => $ped, 'IdProducto' => $producto->IdProducto, 'descripcion' => $producto->pronom,
            'ped_det_can' => $cantidad, 'ped_det_pre' => $producto->propun, 'fecha_hora' => $cuando ?? now()]);

        return $ped;
    }

    public function test_apagada_la_bolsa_no_cambia_ningun_precio(): void
    {
        $cuba = $this->producto('CUBA LIBRE', 25);
        $this->enBolsa($cuba, 15, 35);
        $this->pedido($cuba, 10);

        $this->assertSame(25.0, Precios::de($cuba->fresh()));
    }

    public function test_lo_que_mas_se_pide_sube_y_lo_que_no_baja_sin_salir_del_piso_y_el_techo(): void
    {
        $this->activar(['bolsa' => true]);
        $cuba = $this->producto('CUBA LIBRE', 25);
        $gin = $this->producto('GIN TONIC', 30);
        $this->enBolsa($cuba, 15, 35);
        $this->enBolsa($gin, 20, 40);
        $this->pedido($cuba, 6);
        // Fuera del momento del "crash" (los 5 primeros minutos de cada media hora)
        $ahora = now()->setTime(1, 10, 0);
        DB::table('pedidos_detalle')->update(['fecha_hora' => $ahora->copy()->subMinutes(2)]);

        $precios = Discoteca::preciosBolsa($this->sucursal, $ahora);
        $this->assertGreaterThan(25.0, $precios[$cuba->IdProducto]['precio'], 'Pidieron 6 Cuba libre: sube.');
        $this->assertLessThan(30.0, $precios[$gin->IdProducto]['precio'], 'Nadie pidió Gin tonic: baja.');
        $this->assertLessThanOrEqual(35.0, $precios[$cuba->IdProducto]['precio']);
        $this->assertGreaterThanOrEqual(20.0, $precios[$gin->IdProducto]['precio']);
        // Lo que se cobra es el precio de la bolsa
        $this->assertSame($precios[$cuba->IdProducto]['precio'], Precios::vigentes([$cuba->fresh()], $ahora)[$cuba->IdProducto]);
    }

    public function test_cada_media_hora_un_trago_cae_a_su_minimo(): void
    {
        $this->activar(['bolsa' => true]);
        $this->enBolsa($this->producto('CUBA LIBRE', 25), 15, 35);

        $crash = Discoteca::preciosBolsa($this->sucursal, now()->setTime(1, 2, 0));
        $this->assertSame([true, 15.0], [reset($crash)['crash'], reset($crash)['precio']]);
        $normal = Discoteca::preciosBolsa($this->sucursal, now()->setTime(1, 20, 0));
        $this->assertFalse(reset($normal)['crash']);
    }

    public function test_la_pantalla_muestra_el_ranking_de_mesas_y_celebra_lo_grande(): void
    {
        $this->activar(['ranking' => true, 'celebrar_desde' => 200]);
        $pisos = DB::table('pisos')->insertGetId(['pis_nom' => 'BOX', 'id_empresa_negocio' => $this->sucursal]);
        $box5 = DB::table('mesas')->insertGetId(['mes_nom' => 'BOX 5', 'pis_id' => $pisos, 'id_empresa_negocio' => $this->sucursal]);
        $box2 = DB::table('mesas')->insertGetId(['mes_nom' => 'BOX 2', 'pis_id' => $pisos, 'id_empresa_negocio' => $this->sucursal]);
        $this->pedido($this->producto('BLACK LABEL', 380), 1, $box5);
        $this->pedido($this->producto('CERVEZA', 12), 2, $box2);

        $token = Discoteca::token($this->sucursal);
        $this->get(route('pantalla.ver', $token))->assertOk()->assertSee('pantallaDiscoteca()', false);
        $d = $this->getJson(route('pantalla.datos', $token))->assertOk()->json();
        $this->assertSame(['BOX 5', 'BOX 2'], array_column($d['ranking'], 'mesa'));
        $this->assertArrayNotHasKey('total', $d['ranking'][0], 'Sin "mostrar montos", solo el puesto.');
        $this->assertSame(['BOX 5'], array_column($d['celebraciones'], 'mesa'), 'Solo lo de S/ 200 o más se celebra.');
        $this->get(route('pantalla.ver', str_repeat('x', 32)))->assertNotFound();
    }

    public function test_la_vigilancia_avisa_lo_que_se_acaba_y_las_anulaciones_seguidas(): void
    {
        Cache::flush();
        $ron = $this->producto('CARTAVIO SELECTO', 150, 3);
        // Se vendieron 4 en la última hora y quedan 3: se acaba en menos de una hora
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$ron, 2]]), 'PV');
        VentaDirecta::registrar($this->usuario, $this->venta([[$ron, 2]]), 'PV');
        DB::table('producto_stock')->where('IdProducto', $ron->IdProducto)->update(['stock' => 3]);
        // Tres anulaciones del mismo usuario en la última hora
        foreach (range(1, 3) as $i) {
            $a = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('TRAGO '.$i, 20), 1]]), 'PV');
            DB::table('cpe_cabecera')->where('IdCpe_cabecera', $a)->update(['ccabaj' => now()->subMinutes(10), 'IdUsuario_baja' => $this->usuario->IdUsuario]);
        }

        $avisos = collect(Discoteca::vigilar($this->sucursal));
        $this->assertNotNull($avisos->first(fn ($a) => str_contains($a['titulo'], 'Se acaba CARTAVIO SELECTO')));
        $this->assertNotNull($avisos->firstWhere('titulo', '🚫 Anulaciones seguidas'));
        $this->assertSame([], Discoteca::vigilar($this->sucursal), 'Cada aviso una sola vez por noche.');
        $this->assertNotNull($id);
    }

    public function test_el_administrador_configura_el_modo_discoteca(): void
    {
        $cuba = $this->producto('CUBA LIBRE', 25);
        $this->get(route('discoteca.index'))->assertOk()->assertSee('Bolsa de tragos')->assertSee('CUBA LIBRE');
        $this->postJson(route('discoteca.guardar'), ['bolsa' => true, 'ranking' => true, 'montos' => false, 'vigilancia' => true, 'celebrar_desde' => 250])->assertOk();
        $this->postJson(route('discoteca.trago'), ['IdProducto' => $cuba->IdProducto, 'precio_min' => 30, 'precio_max' => 20])->assertStatus(422);
        $this->postJson(route('discoteca.trago'), ['IdProducto' => $cuba->IdProducto, 'precio_min' => 18, 'precio_max' => 32])->assertOk();

        $this->assertSame(['bolsa' => true, 'ranking' => true, 'montos' => false, 'celebrar_desde' => 250.0, 'vigilancia' => true, 'dedicatoria' => 0, 'rey' => false, 'rey_premio' => 0.0], Discoteca::config($this->sucursal));
        $this->assertSame(1, Discoteca::tragos($this->sucursal)->count());
    }

    private function mesa(string $nombre): int
    {
        $piso = DB::table('pisos')->where('pis_nom', 'BOX')->where('id_empresa_negocio', $this->sucursal)->value('pis_id')
            ?? DB::table('pisos')->insertGetId(['pis_nom' => 'BOX', 'id_empresa_negocio' => $this->sucursal]);

        return DB::table('mesas')->insertGetId(['mes_nom' => $nombre, 'pis_id' => $piso, 'mes_est' => 'Libre', 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal]);
    }

    public function test_las_dedicatorias_se_aprueban_y_salen_en_la_pantalla(): void
    {
        $dedicatoria = $this->producto('DEDICATORIA', 20);
        $this->activar(['dedicatoria' => $dedicatoria->IdProducto]);
        $ped = $this->pedido($dedicatoria, 1, $this->mesa('BOX 3'));
        DB::table('pedidos_detalle')->where('ped_id', $ped)->update(['item_obs' => 'FELIZ CUMPLE ANA']);
        $token = Discoteca::token($this->sucursal);

        $lista = $this->getJson(route('dedicatorias.index'))->assertOk()->json();
        $this->assertSame([['BOX 3', 'FELIZ CUMPLE ANA', null]], array_map(fn ($d) => [$d['mesa'], $d['mensaje'], $d['estado']], $lista));
        $this->assertSame([], $this->getJson(route('pantalla.datos', $token))->json('dedicatorias'), 'Sin aprobar no sale.');

        $this->postJson(route('dedicatorias.decidir', $lista[0]['id']), ['aprobar' => true, 'mensaje' => '¡Feliz cumple Ana!'])->assertOk();
        $this->assertSame([['mesa' => 'BOX 3', 'mensaje' => '¡FELIZ CUMPLE ANA!']],
            array_map(fn ($d) => array_diff_key($d, ['id' => 0]), $this->getJson(route('pantalla.datos', $token))->json('dedicatorias')));
        $this->get(route('dedicatorias.index'))->assertOk()->assertSee('Dedicatorias de la noche');
    }

    public function test_el_rey_de_la_noche_gana_su_cupon(): void
    {
        $this->activar(['rey' => true, 'rey_premio' => 50]);
        foreach (['BOX 1' => 300, 'BOX 2' => 100] as $mesa => $monto) {
            $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('BOTELLA '.$mesa, $monto), 1]]), 'PV');
            DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['mes_id' => $this->mesa($mesa), 'fecha_hora' => now()->subDay()->setTime(23, 0)]);
        }

        $rey = Discoteca::reyAnterior($this->sucursal);
        $this->assertSame('BOX 1', $rey->mesa);
        $this->assertStringStartsWith('REY', $rey->cupon_codigo);
        $cupon = DB::table('cupones')->where('id', $rey->cupon_id)->first();
        $this->assertSame([50.0, 1], [(float) $cupon->valor, (int) $cupon->usos_max]);
        $this->assertSame($rey->id, Discoteca::reyAnterior($this->sucursal)->id, 'Un solo rey por noche.');
        $this->assertSame('BOX 1', $this->getJson(route('pantalla.datos', Discoteca::token($this->sucursal)))->json('rey.mesa'));

        $this->postJson(route('discoteca.rey.telefono', $rey->id), ['telefono' => '987 654 321'])->assertOk()->assertJson(['numero' => '51987654321']);
        $this->assertStringContainsString($rey->cupon_codigo, Discoteca::mensajeRey(Discoteca::reyes($this->sucursal)->first(), 'CORPORATION 360'));
    }

    public function test_la_carta_qr_de_la_mesa_muestra_la_bolsa_en_vivo(): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['carta_activa' => 1, 'carta_pedido_mesa' => 1]);
        $this->activar(['bolsa' => true]);
        $cuba = $this->producto('CUBA LIBRE', 25);
        $this->enBolsa($cuba, 15, 35);
        $mesa = $this->mesa('BOX 7');

        $this->get(route('carta.ver', ['sucursal' => $this->sucursal, 'mesa' => $mesa, 'k' => CartaMesa::firma($mesa)]))->assertOk()
            ->assertSee('Bolsa de tragos')->assertSee('iniciarBolsa()', false);
        $this->assertSame($cuba->IdProducto, $this->getJson(route('carta.bolsa', $this->sucursal))->assertOk()->json('0.id'));
    }

    public function test_la_dedicatoria_se_pide_desde_el_qr_aunque_el_producto_no_este_en_la_carta(): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['carta_activa' => 1, 'carta_pedido_mesa' => 1]);
        $dedicatoria = $this->producto('DEDICATORIA', 20);
        // Sin categoría visible: antes el botón no salía y el pedido se rechazaba
        DB::table('categorias')->where('cat_id', $dedicatoria->cat_id)->update(['visible' => 0]);
        DB::table('productos')->where('IdProducto', $dedicatoria->IdProducto)->update(['promocion' => 9]);
        $this->activar(['dedicatoria' => $dedicatoria->IdProducto]);
        $mesa = $this->mesa('BOX 4');
        $k = CartaMesa::firma($mesa);

        $this->get(route('carta.ver', ['sucursal' => $this->sucursal, 'mesa' => $mesa, 'k' => $k]))->assertOk()->assertSee('Dedicatoria en la pantalla');
        $pedir = fn (string $nota) => $this->postJson(route('carta.mesa', [$this->sucursal, $mesa]),
            ['k' => $k, 'tipo' => 'PEDIDO', 'items' => [['id' => $dedicatoria->IdProducto, 'cantidad' => 1, 'nota' => $nota]]]);
        $pedir('')->assertStatus(422)->assertJson(['message' => 'Escribe el mensaje de tu dedicatoria.']);
        $pedir('Feliz cumple Ana')->assertOk();
        $this->assertSame(20.0, (float) DB::table('carta_solicitudes')->where('mes_id', $mesa)->value('total'));
    }

    public function test_la_dedicatoria_no_muestra_quien_la_pidio_y_se_puede_mostrar_otra_vez(): void
    {
        $dedicatoria = $this->producto('DEDICATORIA', 20);
        $this->activar(['dedicatoria' => $dedicatoria->IdProducto, 'ranking' => true, 'celebrar_desde' => 10]);
        $ped = $this->pedido($dedicatoria, 1, $this->mesa('BOX 5'));
        DB::table('pedidos_detalle')->where('ped_id', $ped)->update(['item_obs' => 'TE AMO LUCIA · PIDIÓ CARLOS']);
        $token = Discoteca::token($this->sucursal);

        $linea = Discoteca::dedicatorias($this->sucursal)[0];
        $this->assertSame('TE AMO LUCIA', $linea['mensaje']);
        $this->assertSame([], Discoteca::celebraciones($this->sucursal), 'La dedicatoria no se celebra como botella.');

        $this->postJson(route('dedicatorias.decidir', $linea['id']), ['aprobar' => true, 'mensaje' => $linea['mensaje']])->assertOk();
        $primera = $this->getJson(route('pantalla.datos', $token))->json('dedicatorias.0.id');
        Carbon::setTestNow(now()->addMinute());
        $this->postJson(route('dedicatorias.decidir', $linea['id']), ['aprobar' => true, 'mensaje' => $linea['mensaje']])->assertOk();
        $this->assertNotSame($primera, $this->getJson(route('pantalla.datos', $token))->json('dedicatorias.0.id'), 'Mostrar otra vez vuelve a salir.');
    }
}

<?php

namespace Tests\Flujos;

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

        $this->assertSame(['bolsa' => true, 'ranking' => true, 'montos' => false, 'celebrar_desde' => 250.0, 'vigilancia' => true], Discoteca::config($this->sucursal));
        $this->assertSame(1, Discoteca::tragos($this->sucursal)->count());
    }
}

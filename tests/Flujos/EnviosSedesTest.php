<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Support\Sedes\Envio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Envíos entre sedes: lo que sale de una siempre entra a la otra, vuelve o queda como merma */
class EnviosSedesTest extends FlujoTestCase
{
    private int $norte;

    private int $almacenNorte;

    protected function setUp(): void
    {
        parent::setUp();
        $this->norte = (int) DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'nombre_comercial' => 'SEDE NORTE',
            'estado' => 'Activo', 'direccion' => 'AV. NORTE 500', 'ubigeo' => '160101']);
        $this->almacenNorte = (int) DB::table('almacenes')->insertGetId(['descripcion' => 'ALMACEN NORTE', 'predeterminado' => 1, 'id_empresa_negocio' => $this->norte,
            'direccion' => '-', 'ubigeo' => '']);
    }

    private function enNorte(Producto $p, array $cambios = []): Producto
    {
        $copia = $p->fresh()->replicate();
        $copia->fill($cambios + ['id_empresa_negocio' => $this->norte])->save();

        return $copia;
    }

    private function enviar(Producto $p, float $cantidad, array $extra = []): object
    {
        $this->irA($this->sucursal)->post(route('requerimientos.enviar'), ['destino' => $this->norte, 'id_almacen_origen' => $this->almacen,
            'items' => [['id' => $p->IdProducto, 'cantidad' => $cantidad] + $extra]])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return DB::table('requerimientos')->where('id_empresa_negocio', $this->norte)->latest('id')->first();
    }

    private function recibir(object $r, array $datos = []): object
    {
        $this->irA($this->norte)->post(route('requerimientos.recibir', $r->id), $datos)->assertSessionMissing('error');

        return $this->linea($r);
    }

    private function linea(object $r): object
    {
        return DB::table('requerimientos_detalle')->where('requerimiento_id', $r->id)->first();
    }

    private function irA(int $sucursal): static
    {
        session()->forget('error');
        $this->usuario->update(['id_empresa_negocio' => $sucursal]);

        return $this->actingAs($this->usuario->fresh());
    }

    private function stockEn(int $producto, int $almacen): float
    {
        return (float) DB::table('producto_stock')->where('IdProducto', $producto)->where('id_almacen', $almacen)->value('stock');
    }

    /** @return array<string, float> lote => stock */
    private function lotes(int $producto, int $almacen): array
    {
        return DB::table('producto_lote')->where('IdProducto', $producto)->where('id_almacen', $almacen)->orderBy('lote')->pluck('stock', 'lote')->map(fn ($s) => (float) $s)->all();
    }

    public function test_el_lote_y_el_vencimiento_viajan_y_lo_que_falta_puede_volver(): void
    {
        $jarabe = $this->producto('JARABE', 10, 20);
        $alla = $this->enNorte($jarabe);
        foreach (['L1' => ['2026-12-31', 6], 'L2' => ['2027-06-30', 14]] as $lote => [$vence, $stock]) {
            DB::table('producto_lote')->insert(['IdProducto' => $jarabe->IdProducto, 'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->sucursal,
                'lote' => $lote, 'vencimiento' => $vence, 'stock' => $stock]);
        }

        $r = $this->enviar($jarabe, 10);
        $this->irA($this->norte)->get(route('requerimientos.show', $r->id))->assertOk()->assertSee('Lote L1 · vence 31/12/2026');
        $l = $this->recibir($r, ['recibidos' => [$this->linea($r)->id => 8]]);

        $this->assertSame(['L1' => 6.0, 'L2' => 2.0], $this->lotes($alla->IdProducto, $this->almacenNorte));
        $this->assertSame('2026-12-31', DB::table('producto_lote')->where('IdProducto', $alla->IdProducto)->where('lote', 'L1')->value('vencimiento'));

        // La sede que recibe no decide; la que envió sí, y una sola vez
        $this->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'volvio'])->assertSessionHas('error');
        $this->irA($this->sucursal)->get(route('requerimientos.show', $r->id))->assertOk()->assertSee('faltan 2')->assertSee('Volvió a mi almacén');
        $this->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'volvio'])->assertSessionHas('success');
        $this->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'volvio'])->assertSessionHas('error');

        $this->assertSame([12.0, 8.0], [$this->stockEn($jarabe->IdProducto, $this->almacen), $this->stockEn($alla->IdProducto, $this->almacenNorte)]);
        $this->assertSame(['L1' => 0.0, 'L2' => 12.0], $this->lotes($jarabe->IdProducto, $this->almacen));
    }

    public function test_lo_que_se_perdio_queda_como_merma_de_la_sede_que_envio(): void
    {
        $vino = $this->producto('VINO', 40, 10);
        $vino->update(['costo' => 25]);
        $this->enNorte($vino);

        $r = $this->enviar($vino, 5);
        $l = $this->recibir($r, ['recibidos' => [$this->linea($r)->id => 3]]);
        $this->irA($this->sucursal)->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'perdido'])->assertSessionHas('success');

        $this->assertSame(5.0, $this->stockEn($vino->IdProducto, $this->almacen));
        $merma = DB::table('mermas')->where('IdProducto', $vino->IdProducto)->first();
        $this->assertSame([2.0, 50.0, $this->sucursal, (int) $this->usuario->IdUsuario],
            [(float) $merma->cantidad, (float) $merma->costo, (int) $merma->id_empresa_negocio, (int) $merma->IdUsuario]);
    }

    public function test_un_envio_en_camino_se_anula_y_todo_vuelve(): void
    {
        $arroz = $this->producto('ARROZ', 4, 50);
        $alla = $this->enNorte($arroz);
        $r = $this->enviar($arroz, 30);
        $this->assertSame(20.0, $this->stockEn($arroz->IdProducto, $this->almacen));

        $this->irA($this->norte)->post(route('requerimientos.anular_envio', $r->id), ['motivo' => 'x'])->assertSessionHas('error');
        $this->irA($this->sucursal)->post(route('requerimientos.anular_envio', $r->id), ['motivo' => 'Era para otra sede'])->assertSessionHas('success');

        $this->assertSame([50.0, 0.0], [$this->stockEn($arroz->IdProducto, $this->almacen), $this->stockEn($alla->IdProducto, $this->almacenNorte)]);
        $this->irA($this->norte)->post(route('requerimientos.recibir', $r->id))->assertSessionHas('error');
        $this->assertSame(0.0, $this->stockEn($alla->IdProducto, $this->almacenNorte));
    }

    public function test_en_otra_unidad_pide_la_equivalencia_y_la_recuerda(): void
    {
        $gaseosa = $this->producto('GASEOSA', 30, 10);
        $gaseosa->update(['umecod' => 'BX', 'costo' => 24]);
        $alla = $this->enNorte($gaseosa, ['umecod' => 'NIU']);

        $this->post(route('requerimientos.enviar'), ['destino' => $this->norte, 'id_almacen_origen' => $this->almacen,
            'items' => [['id' => $gaseosa->IdProducto, 'cantidad' => 5]]])->assertSessionHas('error');
        $this->assertSame(10.0, $this->stockEn($gaseosa->IdProducto, $this->almacen), 'Sin la equivalencia no sale nada.');

        $r = $this->enviar($gaseosa, 5, ['factor' => 12]);
        $l = $this->recibir($r, ['recibidos' => [$this->linea($r)->id => 54]]);
        $this->assertSame([5.0, 54.0], [$this->stockEn($gaseosa->IdProducto, $this->almacen), $this->stockEn($alla->IdProducto, $this->almacenNorte)]);
        $this->assertSame(2.0, (float) DB::table('movimientos_productos')->where('IdProducto', $alla->IdProducto)->value('costo'), 'La caja de S/ 24 entra a S/ 2 la unidad.');

        // Faltaron 6 unidades: a la sede que envió le vuelve media caja
        $this->irA($this->sucursal)->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'volvio'])->assertSessionHas('success');
        $this->assertSame(5.5, $this->stockEn($gaseosa->IdProducto, $this->almacen));

        $this->assertSame(12.0, (float) $this->linea($this->enviar($gaseosa, 1))->enviado);
    }

    public function test_un_pedido_en_unidades_sale_en_cajas_del_que_despacha(): void
    {
        $gaseosa = $this->producto('GASEOSA', 30, 10);
        $gaseosa->update(['umecod' => 'BX']);
        $alla = $this->enNorte($gaseosa, ['umecod' => 'NIU']);
        $this->irA($this->norte)->post(route('requerimientos.store'), ['id_almacen' => $this->almacenNorte, 'fecha_para' => now()->toDateString(),
            'sucursal_origen' => $this->sucursal, 'items' => [['id' => $alla->IdProducto, 'cantidad' => 36]]])->assertSessionHasNoErrors();
        $r = DB::table('requerimientos')->where('id_empresa_negocio', $this->norte)->latest('id')->first();
        $linea = $this->linea($r)->id;

        $this->irA($this->sucursal)->get(route('requerimientos.show', $r->id))->assertOk()->assertSee('factores['.$linea.']', false)
            ->assertSee('name="enviados['.$linea.']" value="36"', false);
        $datos = ['id_almacen_origen' => $this->almacen, 'enviados' => [$linea => 36]];
        $this->post(route('requerimientos.despachar', $r->id), $datos)->assertSessionHas('error');
        $this->post(route('requerimientos.despachar', $r->id), $datos + ['factores' => [$linea => 12]])->assertSessionHas('success');
        $this->recibir($r);

        $this->assertSame([7.0, 36.0], [$this->stockEn($gaseosa->IdProducto, $this->almacen), $this->stockEn($alla->IdProducto, $this->almacenNorte)]);
    }

    public function test_las_series_viajan_y_solo_entran_las_que_llegaron(): void
    {
        $celular = $this->producto('CELULAR', 900, 3);
        $celular->update(['control_serie' => 1]);
        foreach (['IMEI1', 'IMEI2', 'IMEI3'] as $s) {
            DB::table('producto_series')->insert(['IdProducto' => $celular->IdProducto, 'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->sucursal,
                'serie' => $s, 'estado' => 'DISPONIBLE']);
        }
        $this->post(route('requerimientos.enviar'), ['destino' => $this->norte, 'id_almacen_origen' => $this->almacen,
            'items' => [['id' => $celular->IdProducto, 'cantidad' => 2]]])->assertSessionHas('error');

        $r = $this->enviar($celular, 2, ['series' => ['IMEI1', 'IMEI3']]);
        $estado = fn (string $serie) => DB::table('producto_series')->where('serie', $serie)->where('id_empresa_negocio', $this->sucursal)->value('estado');
        $this->assertSame(['EN CAMINO', 'DISPONIBLE'], [$estado('IMEI1'), $estado('IMEI2')]);
        $l = $this->recibir($r, ['series' => [$this->linea($r)->id => ['', 'IMEI3']]]);

        $alla = DB::table('productos')->where('id_empresa_negocio', $this->norte)->where('pronom', 'CELULAR')->first();
        $this->assertSame([1, 1.0], [(int) $alla->control_serie, $this->stockEn($alla->IdProducto, $this->almacenNorte)]);
        $this->assertSame('DISPONIBLE', DB::table('producto_series')->where('serie', 'IMEI3')->where('IdProducto', $alla->IdProducto)->value('estado'));

        $this->irA($this->sucursal)->post(route('requerimientos.faltante', [$r->id, $l->id]), ['paso' => 'perdido'])->assertSessionHas('success');
        $this->assertSame(['BAJA', 1.0], [$estado('IMEI1'), $this->stockEn($celular->IdProducto, $this->almacen)]);
    }

    public function test_reconoce_el_producto_por_codigo_de_barras_y_no_lo_duplica(): void
    {
        $leche = $this->producto('LECHE GLORIA 400G', 4, 10);
        $leche->update(['codigo_barra' => '7751271001']);
        $alla = $this->enNorte($leche, ['procod' => 'OTRO', 'pronom' => 'LECHE EVAPORADA GLORIA']);

        $this->get(route('requerimientos.enviar'))->assertOk()->assertSee('LECHE EVAPORADA GLORIA');
        $this->recibir($this->enviar($leche, 4));

        $this->assertSame(4.0, $this->stockEn($alla->IdProducto, $this->almacenNorte));
        $this->assertSame(1, DB::table('productos')->where('id_empresa_negocio', $this->norte)->count());
    }

    public function test_un_envio_de_antes_sin_lotes_guardados_se_recibe_igual_y_no_pide_resolver(): void
    {
        $arroz = $this->producto('ARROZ', 4, 50);
        $alla = $this->enNorte($arroz);
        $r = $this->enviar($arroz, 10);
        DB::table('requerimientos_detalle')->where('requerimiento_id', $r->id)->update(['lotes' => null, 'factor' => null, 'costo_envio' => null]);

        $l = $this->recibir($r, ['recibidos' => [$this->linea($r)->id => 9]]);

        $this->assertSame(9.0, $this->stockEn($alla->IdProducto, $this->almacenNorte));
        $this->assertFalse(Envio::porResolver($l));
    }

    public function test_avisa_una_vez_el_envio_que_nadie_recibe(): void
    {
        $r = $this->enviar($this->producto('ARROZ', 4, 50), 10);
        config(['services.telegram.citas_token' => 'token-bot', 'cache.default' => 'array']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['telegram_chat_id' => '555', 'telegram_alertas' => true]);

        Envio::avisarDemorados();
        $this->assertNull(DB::table('requerimientos')->where('id', $r->id)->value('aviso_demora_at'));

        $this->travel(3)->days();
        Envio::avisarDemorados();
        Envio::avisarDemorados();

        Http::assertSentCount(1);
        Http::assertSent(fn ($p) => str_contains($p['text'], 'Envío sin recibir') && str_contains($p['text'], 'SEDE NORTE'));
    }

    public function test_la_guia_sale_llena_desde_el_envio(): void
    {
        $r = $this->enviar($this->producto('ARROZ', 4, 50), 10);

        $this->get(route('guias.crear', ['requerimiento' => $r->id]))->assertOk()
            ->assertViewHas('guia', fn ($g) => $g['motivo'] === '04' && $g['dest_num'] === $this->usuario->IdEmpresa && $g['llegada_direccion'] === 'AV. NORTE 500')
            ->assertViewHas('items', fn ($i) => count($i) === 1 && $i[0]['descripcion'] === 'ARROZ' && $i[0]['cantidad'] === 10.0);
        // La sede que recibe no emite la guía de algo que no envió
        $this->irA($this->norte)->get(route('guias.crear', ['requerimiento' => $r->id]))->assertNotFound();
    }
}

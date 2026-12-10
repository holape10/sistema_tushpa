<?php

namespace Tests\Flujos;

use App\Models\Empresa;
use App\Models\Producto;
use App\Support\Sedes\CatalogoCentral;
use App\Support\Sedes\LigaSucursales;
use App\Support\Sedes\RepartoMercaderia;
use App\Support\Sedes\TorreControl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Mis sedes: torre de control, liga de sucursales, catálogo central, reparto de mercadería y cliente único.
 */
class SedesTest extends FlujoTestCase
{
    private int $numero = 0;

    /** @return array{0: int, 1: int} la sede nueva y su almacén */
    private function sede(string $nombre): array
    {
        $id = DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'nombre_comercial' => $nombre, 'estado' => 'Activo']);
        $almacen = DB::table('almacenes')->insertGetId(['descripcion' => 'ALMACEN '.$nombre, 'predeterminado' => 1, 'id_empresa_negocio' => $id, 'direccion' => '-', 'ubigeo' => '']);

        return [$id, $almacen];
    }

    /** Un comprobante ya emitido (solo lo que leen los reportes) */
    private function comprobante(int $sede, float $total, string $fecha, array $extra = []): int
    {
        return DB::table('cpe_cabecera')->insertGetId($extra + [
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $sede, 'IdUsuario' => $this->usuario->IdUsuario,
            'tdocod' => '03', 'serdoc' => 'B999', 'numdoc' => ++$this->numero, 'ccaitv' => $total, 'fecha_hora' => $fecha, 'ccafem' => substr($fecha, 0, 10),
        ]);
    }

    private function productoEn(int $sede, int $almacen, string $nombre, float $precio, float $stock = 0, int $tipo = 0): Producto
    {
        $p = Producto::create(['procod' => strtoupper(substr(md5($nombre.$sede), 0, 8)), 'pronom' => $nombre, 'propun' => $precio, 'proest' => 'Activo',
            'promocion' => $tipo, 'umecod' => 'NIU', 'costo' => 2, 'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $sede]);
        if ($stock > 0) {
            DB::table('producto_stock')->insert(['IdProducto' => $p->IdProducto, 'id_almacen' => $almacen, 'id_empresa_negocio' => $sede, 'stock' => $stock, 'stock_inicial' => $stock]);
        }

        return $p;
    }

    public function test_torre_pone_en_rojo_la_sede_con_caja_abierta_que_no_vende_a_la_hora_que_siempre_vende(): void
    {
        [$norte] = $this->sede('SEDE NORTE');
        // La semana pasada, a esta hora, las dos vendían. Hoy solo vende la principal; la norte abrió caja y nada
        $this->comprobante($this->sucursal, 80, now()->subWeek()->subMinutes(20)->toDateTimeString());
        $this->comprobante($norte, 90, now()->subWeek()->subMinutes(20)->toDateTimeString());
        $this->comprobante($this->sucursal, 100, now()->subMinutes(10)->toDateTimeString());
        DB::table('turnos')->insert(['turno' => 1, 'IdUsuario' => $this->usuario->IdUsuario, 'apertura' => now()->subHours(3), 'IdEmpresa' => $this->usuario->IdEmpresa,
            'id_empresa_negocio' => $norte, 'estado' => 'ABIERTO', 'monto' => 0]);

        $sedes = collect(TorreControl::sedes($this->usuario->IdEmpresa))->keyBy('id');
        $this->assertSame('verde', $sedes[$this->sucursal]['color']);
        $this->assertSame(100.0, $sedes[$this->sucursal]['hoy']);
        $this->assertSame('rojo', $sedes[$norte]['color']);
        $this->assertSame(['Caja abierta y sin ventas hoy'], $sedes[$norte]['motivos']);

        $this->get(route('sedes.torre'))->assertOk()->assertSee('SEDE NORTE');
        $this->getJson(route('sedes.torre.datos'))->assertOk()->assertJsonPath('sedes.1.color', 'rojo');
    }

    public function test_solo_el_administrador_o_quien_tiene_la_opcion_ve_mis_sedes(): void
    {
        $cajero = $this->usuario->replicate();
        $cajero->email = 'cajero'.uniqid().'@prueba.test';
        $cajero->save();
        DB::table('role_user')->insert(['user_IdUsuario' => $cajero->IdUsuario, 'role_id' => 4, 'id_empresa_negocio' => $this->sucursal]);

        $this->actingAs($cajero)->get(route('sedes.liga'))->assertForbidden();
        $this->actingAs($cajero)->post(route('sedes.catalogo.precios'), ['precio' => [1 => 5]])->assertForbidden();
    }

    public function test_liga_marca_a_la_sede_con_el_doble_de_anulaciones(): void
    {
        [$norte] = $this->sede('SEDE NORTE');
        [$sur] = $this->sede('SEDE SUR');
        foreach ([$this->sucursal, $norte, $sur] as $sede) {
            foreach (range(1, 10) as $i) {
                $this->comprobante($sede, $sede === $norte ? 60 : 40, '2026-10-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).' 13:00:00');
            }
        }
        // El sur anula 4 de 14; los demás, 1 de 11
        foreach ([$this->sucursal => 1, $norte => 1, $sur => 4] as $sede => $anuladas) {
            foreach (range(1, $anuladas) as $i) {
                $this->comprobante($sede, 40, '2026-10-15 13:00:00', ['ccabaj' => '2026-10-15']);
            }
        }

        $r = $this->get(route('sedes.liga', ['periodo' => '202610']))->assertOk()->viewData('sedes');
        $liga = LigaSucursales::mes($this->usuario->IdEmpresa, '202610');
        $this->assertSame($norte, $liga['mejor']['ventas']);
        $this->assertSame($sur, $liga['peor']['anulaciones']);
        $this->assertSame('SEDE NORTE', $r[0]['nombre'], 'La que gana más rubros va primero.');
        $this->assertContains('SEDE SUR: anulaciones el doble que el promedio', $liga['avisos']);
    }

    public function test_catalogo_copia_producto_con_categoria_foto_y_receta_y_luego_lo_actualiza(): void
    {
        [$norte, $almNorte] = $this->sede('SEDE NORTE');
        $cat = DB::table('categorias')->where('id_empresa_negocio', $this->sucursal)->first();
        $arroz = $this->producto('ARROZ', 4);
        DB::table('productos')->where('IdProducto', $arroz->IdProducto)->update(['promocion' => 4, 'costo' => 3]);
        $plato = $this->producto('ARROZ CHAUFA', 18);
        DB::table('productos')->where('IdProducto', $plato->IdProducto)->update(['promocion' => 2]);
        DB::table('producto_receta')->insert(['IdProducto' => $plato->IdProducto, 'IdInsumo' => $arroz->IdProducto, 'cantidad' => 0.25, 'umecod' => 'NIU',
            'id_empresa_negocio' => $this->sucursal, 'created_at' => now(), 'updated_at' => now()]);

        $this->post(route('sedes.catalogo.copiar'), ['origen' => $this->sucursal, 'productos' => [$plato->IdProducto], 'destinos' => [$norte]])
            ->assertSessionHas('success');
        $copia = DB::table('productos')->where('id_empresa_negocio', $norte)->where('pronom', 'ARROZ CHAUFA')->first();
        $this->assertNotNull($copia);
        $this->assertSame([2, 18.0], [(int) $copia->promocion, (float) $copia->propun], 'El nuevo lleva el precio de la sede modelo.');
        $this->assertSame($cat->cat_nom, DB::table('categorias')->where('cat_id', $copia->cat_id)->value('cat_nom'));
        $this->assertSame((int) $norte, (int) DB::table('categorias')->where('cat_id', $copia->cat_id)->value('id_empresa_negocio'));
        $insumo = DB::table('producto_receta as r')->join('productos as p', 'p.IdProducto', '=', 'r.IdInsumo')->where('r.IdProducto', $copia->IdProducto)->first(['p.pronom', 'p.id_empresa_negocio', 'r.cantidad']);
        $this->assertSame(['ARROZ', $norte, 0.25], [$insumo->pronom, (int) $insumo->id_empresa_negocio, (float) $insumo->cantidad], 'La receta usa el insumo de la otra sede.');

        // La otra sede le puso su precio. Sin "mismo precio" se respeta; con él, se iguala. Actualiza el mismo producto (por código)
        DB::table('productos')->where('IdProducto', $copia->IdProducto)->update(['propun' => 20]);
        DB::table('productos')->where('IdProducto', $plato->IdProducto)->update(['pronom' => 'ARROZ CHAUFA ESPECIAL']);
        $this->post(route('sedes.catalogo.copiar'), ['origen' => $this->sucursal, 'productos' => [$plato->IdProducto], 'destinos' => [$norte]]);
        $this->assertSame(20.0, (float) DB::table('productos')->where('IdProducto', $copia->IdProducto)->value('propun'));
        $this->post(route('sedes.catalogo.copiar'), ['origen' => $this->sucursal, 'productos' => [$plato->IdProducto], 'destinos' => [$norte], 'con_precio' => 1])
            ->assertSessionHas('success');
        $this->assertSame(['ARROZ CHAUFA ESPECIAL', 18.0], [DB::table('productos')->where('IdProducto', $copia->IdProducto)->value('pronom'),
            (float) DB::table('productos')->where('IdProducto', $copia->IdProducto)->value('propun')]);
        $this->assertSame(1, DB::table('productos')->where('id_empresa_negocio', $norte)->where('promocion', 2)->count());
    }

    public function test_catalogo_cambia_precios_de_varias_sedes_y_no_toca_las_de_otra_empresa(): void
    {
        [$norte, $almNorte] = $this->sede('SEDE NORTE');
        $aqui = $this->producto('GASEOSA', 3);
        $alla = $this->productoEn($norte, $almNorte, 'GASEOSA', 3);
        Empresa::create(['IdEmpresa' => '20100070970', 'NomEmpresa' => 'AJENA SAC', 'DirEmpresa' => '-', 'EstEmpresa' => 'Activo', 'tipo_envio' => 1]);
        $ajena = DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => '20100070970', 'nombre_comercial' => 'AJENA', 'estado' => 'Activo']);
        $deOtro = Producto::create(['procod' => 'X1', 'pronom' => 'GASEOSA', 'propun' => 3, 'proest' => 'Activo', 'promocion' => 0, 'umecod' => 'NIU',
            'IdEmpresa' => '20100070970', 'id_empresa_negocio' => $ajena]);

        $this->get(route('sedes.catalogo'))->assertOk()->assertSee('SEDE NORTE')->assertSee('GASEOSA')->assertDontSee('AJENA');
        $this->post(route('sedes.catalogo.precios'), ['precio' => [$aqui->IdProducto => 3.5, $alla->IdProducto => 4, $deOtro->IdProducto => 9]])
            ->assertSessionHas('success', '2 precio(s) cambiados.');
        $this->assertSame([3.5, 4.0, 3.0], [(float) $aqui->fresh()->propun, (float) $alla->fresh()->propun, (float) $deOtro->fresh()->propun]);
    }

    public function test_promocion_programada_cambia_el_precio_en_todas_las_sedes_y_al_terminar_lo_devuelve(): void
    {
        [$norte, $almNorte] = $this->sede('SEDE NORTE');
        $aqui = $this->producto('CERVEZA', 8);
        $alla = $this->productoEn($norte, $almNorte, 'CERVEZA', 9);

        $this->post(route('sedes.catalogo.programar'), ['IdProducto' => $aqui->IdProducto, 'precio' => 6, 'desde' => '2026-10-30 18:00', 'hasta' => '2026-10-30 21:00'])
            ->assertSessionHas('success');
        $this->assertSame([8.0, 9.0], [(float) $aqui->fresh()->propun, (float) $alla->fresh()->propun], 'Antes de la hora no cambia nada.');

        $this->assertSame(2, CatalogoCentral::aplicarProgramados(now()->setTime(18, 5)));
        $this->assertSame([6.0, 6.0], [(float) $aqui->fresh()->propun, (float) $alla->fresh()->propun]);

        CatalogoCentral::aplicarProgramados(now()->setTime(21, 1));
        $this->assertSame([8.0, 9.0], [(float) $aqui->fresh()->propun, (float) $alla->fresh()->propun], 'Al terminar, cada sede vuelve a su precio.');
        $this->assertSame('TERMINADO', DB::table('sedes_precios_programados')->value('estado'));
    }

    public function test_reparto_sugiere_mandar_lo_parado_a_la_sede_que_se_queda_sin_stock_y_crea_el_envio(): void
    {
        [$norte, $almNorte] = $this->sede('SEDE NORTE');
        $aqui = $this->producto('ACEITE', 10, 100);   // aquí no se vende
        $alla = $this->productoEn($norte, $almNorte, $aqui->pronom, 10, 2);
        DB::table('productos')->where('IdProducto', $alla->IdProducto)->update(['procod' => $aqui->procod]);
        // La norte vendió 30 en el mes (1 al día) y le quedan 2
        DB::table('movimientos_productos')->insert(['IdProducto' => $alla->IdProducto, 'cantidad' => 30, 'mov_tip' => 'E', 'IdCpe_cabecera' => 1,
            'id_empresa_negocio' => $norte, 'id_almacen' => $almNorte, 'fecha_mov' => now()->subDays(5)->toDateString()]);

        $sugerencias = RepartoMercaderia::sugerencias($this->usuario->IdEmpresa);
        $this->assertCount(1, $sugerencias);
        $s = $sugerencias->first();
        $this->assertSame([$this->sucursal, $norte, 19.0], [$s['origen'], $s['destino'], $s['cantidad']], 'Le manda para 21 días menos lo que tiene.');

        $this->get(route('sedes.reparto'))->assertOk()->assertSee('ACEITE');
        $this->post(route('sedes.reparto.enviar'), ['lineas' => [['ok' => 1, 'IdProducto' => $aqui->IdProducto, 'destino' => $norte, 'cantidad' => 19]]])
            ->assertSessionHas('success');
        $this->assertSame(81.0, $this->stock($aqui), 'Ya salió del almacén de origen.');
        $envio = DB::table('requerimientos')->where('id_empresa_negocio', $norte)->first();
        $this->assertSame(['EN CAMINO', $this->sucursal], [$envio->estado, (int) $envio->sucursal_origen]);
        $this->assertSame(19.0, (float) DB::table('requerimientos_detalle')->where('requerimiento_id', $envio->id)->value('enviado'));
    }

    public function test_reparto_no_envia_mas_de_lo_que_hay(): void
    {
        [$norte] = $this->sede('SEDE NORTE');
        $aqui = $this->producto('ACEITE', 10, 5);

        $this->post(route('sedes.reparto.enviar'), ['lineas' => [['ok' => 1, 'IdProducto' => $aqui->IdProducto, 'destino' => $norte, 'cantidad' => 9]]])
            ->assertSessionHas('error');
        $this->assertSame(5.0, $this->stock($aqui));
        $this->assertSame(0, DB::table('requerimientos')->where('id_empresa_negocio', $norte)->count());
    }

    public function test_cliente_unico_junta_compras_puntos_y_deuda_de_todas_las_sedes(): void
    {
        [$norte] = $this->sede('SEDE NORTE');
        $clicod = DB::table('cliente')->insertGetId(['tdicod' => '1', 'clinum' => '44556677', 'clinom' => 'ANA TORRES', 'rucemp' => $this->usuario->IdEmpresa, 'puntos' => 35]);
        $this->comprobante($this->sucursal, 50, '2026-10-20 13:00:00', ['ccandi' => '44556677']);
        $this->comprobante($norte, 70, '2026-10-25 13:00:00', ['ccandi' => '44556677']);
        $this->comprobante($norte, 99, '2026-10-26 13:00:00', ['ccandi' => '11111111']);

        $ficha = $this->get(route('sedes.clientes', ['id' => $clicod]))->assertOk()->assertSee('ANA TORRES')->viewData('ficha');
        $this->assertSame([120.0, 2, 35], [$ficha['total'], $ficha['compras'], $ficha['puntos']]);
        $this->assertSame([$norte, $this->sucursal], $ficha['sedes']->pluck('id')->all(), 'Primero la sede donde más compra.');
        $this->get(route('sedes.clientes', ['buscar' => '4455']))->assertOk()->assertSee('ANA TORRES');
    }

    public function test_torre_pone_en_rojo_la_sede_con_platos_atrasados_en_cocina(): void
    {
        $ticket = DB::table('cocina_tickets')->insertGetId(['ped_id' => 1, 'id_empresa_negocio' => $this->sucursal, 'creado' => now()->subMinutes(40)]);
        foreach (['LOMO SALTADO', 'CEVICHE', 'AJI DE GALLINA'] as $plato) {
            DB::table('cocina_items')->insert(['ticket_id' => $ticket, 'descripcion' => $plato, 'cantidad' => 1]);
        }
        // Uno ya salió: no cuenta
        DB::table('cocina_items')->insert(['ticket_id' => $ticket, 'descripcion' => 'CHICHA', 'cantidad' => 1, 'listo' => now()->subMinutes(30)]);

        $sede = collect(TorreControl::sedes($this->usuario->IdEmpresa))->firstWhere('id', $this->sucursal);
        $this->assertSame(['rojo', 3], [$sede['color'], $sede['atrasados']]);
        $this->assertContains('3 platos atrasados en cocina', $sede['motivos']);
    }

    public function test_precio_sin_fin_queda_y_terminar_una_promocion_en_curso_devuelve_el_precio(): void
    {
        [$norte, $almNorte] = $this->sede('SEDE NORTE');
        $cerveza = $this->producto('CERVEZA', 8);
        $alla = $this->productoEn($norte, $almNorte, 'CERVEZA', 9);
        $agua = $this->producto('AGUA', 2);

        // Precio nuevo para siempre: se aplica al toque (ya es la hora) y no vuelve
        $this->post(route('sedes.catalogo.programar'), ['IdProducto' => $agua->IdProducto, 'precio' => 2.5, 'desde' => '2026-10-30 11:00'])->assertSessionHas('success');
        $this->assertSame(2.5, (float) $agua->fresh()->propun);
        CatalogoCentral::aplicarProgramados(now()->addMonth());
        $this->assertSame(2.5, (float) $agua->fresh()->propun);

        // Promoción en curso que se termina antes
        $this->post(route('sedes.catalogo.programar'), ['IdProducto' => $cerveza->IdProducto, 'precio' => 6, 'desde' => '2026-10-30 11:00', 'hasta' => '2026-10-30 23:00']);
        $this->assertSame([6.0, 6.0], [(float) $cerveza->fresh()->propun, (float) $alla->fresh()->propun]);
        $promo = DB::table('sedes_precios_programados')->where('IdProducto', $cerveza->IdProducto)->value('id');
        $this->post(route('sedes.catalogo.anular', $promo))->assertSessionHas('success');
        $this->assertSame([8.0, 9.0], [(float) $cerveza->fresh()->propun, (float) $alla->fresh()->propun]);

        // Fin antes del inicio: no se acepta
        $this->post(route('sedes.catalogo.programar'), ['IdProducto' => $agua->IdProducto, 'precio' => 1, 'desde' => '2026-11-02 10:00', 'hasta' => '2026-11-01 10:00'])
            ->assertSessionHasErrors('hasta');
    }

    public function test_si_alguien_cambia_el_precio_durante_la_promocion_al_terminar_no_se_lo_pisa(): void
    {
        $cerveza = $this->producto('CERVEZA', 8);
        CatalogoCentral::programar($this->usuario, $cerveza->IdProducto, 6, '2026-10-30 11:00', '2026-10-30 23:00');
        CatalogoCentral::aplicarProgramados();
        DB::table('productos')->where('IdProducto', $cerveza->IdProducto)->update(['propun' => 7]);

        CatalogoCentral::aplicarProgramados(now()->setTime(23, 30));
        $this->assertSame(7.0, (float) $cerveza->fresh()->propun);
    }

    public function test_la_foto_se_copia_como_archivo_propio_de_la_otra_sede(): void
    {
        [$norte] = $this->sede('SEDE NORTE');
        $carpeta = 'imagenes/productos/prueba-sedes';
        @mkdir(public_path($carpeta), 0775, true);
        file_put_contents(public_path($carpeta.'/origen.webp'), 'foto');
        $plato = $this->producto('CEVICHE', 30);
        DB::table('productos')->where('IdProducto', $plato->IdProducto)->update(['imagenproducto' => $carpeta.'/origen.webp']);

        try {
            $this->post(route('sedes.catalogo.copiar'), ['origen' => $this->sucursal, 'productos' => [$plato->IdProducto], 'destinos' => [$norte]]);
            $foto = DB::table('productos')->where('id_empresa_negocio', $norte)->value('imagenproducto');
            $this->assertNotSame($carpeta.'/origen.webp', $foto);
            $this->assertFileExists(public_path($foto));
        } finally {
            array_map('unlink', glob(public_path($carpeta.'/*')));
            @rmdir(public_path($carpeta));
        }
    }

    public function test_no_copia_a_una_sede_de_otra_empresa(): void
    {
        Empresa::create(['IdEmpresa' => '20100070970', 'NomEmpresa' => 'AJENA SAC', 'DirEmpresa' => '-', 'EstEmpresa' => 'Activo', 'tipo_envio' => 1]);
        $ajena = DB::table('empresa_negocios')->insertGetId(['IdEmpresa' => '20100070970', 'nombre_comercial' => 'AJENA', 'estado' => 'Activo']);
        $plato = $this->producto('CEVICHE', 30);

        $this->post(route('sedes.catalogo.copiar'), ['origen' => $this->sucursal, 'productos' => [$plato->IdProducto], 'destinos' => [$ajena]])
            ->assertSessionHas('error');
        $this->assertSame(0, DB::table('productos')->where('id_empresa_negocio', $ajena)->count());
        $this->post(route('sedes.reparto.enviar'), ['lineas' => [['ok' => 1, 'IdProducto' => $plato->IdProducto, 'destino' => $ajena, 'cantidad' => 1]]])
            ->assertSessionHas('error');
    }

    public function test_la_sede_en_rojo_avisa_por_telegram_una_sola_vez_al_dia(): void
    {
        config(['services.telegram.citas_token' => 'token-bot', 'cache.default' => 'array']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['telegram_chat_id' => '555', 'telegram_alertas' => 1]);
        [$norte] = $this->sede('SEDE NORTE');
        $ticket = DB::table('cocina_tickets')->insertGetId(['ped_id' => 1, 'id_empresa_negocio' => $norte, 'creado' => now()->subMinutes(40)]);
        foreach (range(1, 3) as $i) {
            DB::table('cocina_items')->insert(['ticket_id' => $ticket, 'descripcion' => 'PLATO '.$i, 'cantidad' => 1]);
        }

        TorreControl::vigilar();
        TorreControl::vigilar(now()->addMinutes(5));
        $enviados = collect(Http::recorded())->filter(fn ($r) => str_contains($r[0]->url(), 'sendMessage') && ($r[0]['chat_id'] ?? null) == '555');
        $this->assertCount(1, $enviados);
        $this->assertStringContainsString('SEDE NORTE', $enviados->first()[0]['text']);
        $this->assertStringContainsString('3 platos atrasados', $enviados->first()[0]['text']);
    }
}

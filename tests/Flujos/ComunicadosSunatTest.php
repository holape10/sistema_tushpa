<?php

namespace Tests\Flujos;

use App\Support\Sunat\Comunicados;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Comunicados públicos de SUNAT: se leen de su web, aparte del Buzón SOL, y el mantenimiento anunciado se avisa arriba */
class ComunicadosSunatTest extends FlujoTestCase
{
    /** Como la tabla de www.sunat.gob.pe/mensajes (en Windows-1252) */
    private const PAGINA = '<table><tr>
          <td valign="top"><a href="octubre/2026/aviso-ti-281026.html" target="_blank">28/10/2026</a></td>
          <td valign="top"><p>Le informamos que desde las 20:00 horas del s'."\xE1".'bado 31 de octubre hasta las 06:00 horas del domingo 01 de noviembre se realizar'."\xE1".'n trabajos de mantenimiento en la plataforma inform'."\xE1".'tica de la SUNAT ...<a href="octubre/2026/aviso-ti-281026.html"><strong>+</strong></a></p></td></tr>
        <tr><td valign="top"><a href="octubre/2026/aviso-271026.html" target="_blank">27/10/2026</a></td>
          <td valign="top"><p><strong>Comunicado</strong> SUNAT alerta sobre correos falsos ...<a href="octubre/2026/aviso-271026.html">+</a></p></td></tr></table>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.padron.database' => config('database.connections.mysql.database'), 'cache.default' => 'file']);
        DB::purge('padron');
        Cache::forget(Comunicados::CACHE);
    }

    protected function tearDown(): void
    {
        Schema::connection('padron')->dropIfExists('sunat_comunicados');
        Cache::forget(Comunicados::CACHE);
        parent::tearDown();
    }

    public function test_lee_los_comunicados_y_el_rango_del_mantenimiento(): void
    {
        $this->assertSame(2, Comunicados::actualizar(self::PAGINA));
        $this->assertSame(0, Comunicados::actualizar(self::PAGINA), 'Los ya guardados no se repiten.');

        $c = Comunicados::db()->table('sunat_comunicados')->where('url', 'https://www.sunat.gob.pe/mensajes/octubre/2026/aviso-ti-281026.html')->first();
        $this->assertSame([1, '2026-10-31 20:00:00', '2026-11-01 06:00:00'], [(int) $c->mantenimiento, $c->desde, $c->hasta]);
        $this->assertStringContainsString('sábado 31 de octubre', $c->resumen, 'Las tildes de la página de SUNAT quedan bien.');
        $falso = Comunicados::db()->table('sunat_comunicados')->where('url', 'like', '%aviso-271026%')->first();
        $this->assertSame([0, null], [(int) $falso->mantenimiento, $falso->desde]);
    }

    public function test_el_mantenimiento_que_viene_sale_arriba_y_los_comunicados_van_aparte_del_buzon(): void
    {
        Comunicados::actualizar(self::PAGINA);

        // Hoy es 30/10 (las pruebas): el mantenimiento del sábado 31 ya se avisa
        $this->get(route('inicio'))->assertOk()->assertSee('SUNAT anunció mantenimiento')->assertSee('Comunicados de SUNAT')
            ->assertSee('No son de tu buzón');
        $this->get(route('sunat.comunicados'))->assertOk()->assertSee('SUNAT alerta sobre correos falsos')->assertSee('No son de tu Buzón SOL');

        // Pasado el mantenimiento, ya no
        Carbon::setTestNow(Carbon::parse('2026-11-02 09:00:00'));
        Cache::forget(Comunicados::CACHE);
        $this->get(route('inicio'))->assertOk()->assertDontSee('SUNAT anunció mantenimiento');
    }
}

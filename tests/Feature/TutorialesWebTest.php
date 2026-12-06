<?php

namespace Tests\Feature;

use App\Models\Central\Superadmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Tutoriales de tushpa.app/tutorial: el dueño los crea en el panel; basta el nombre y el video de YouTube */
class TutorialesWebTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        try {
            DB::connection('central')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Sin la base central: '.$e->getMessage());
        }
        if (! Schema::connection('central')->hasTable('web_tutoriales')) {
            $this->markTestSkipped('Falta la tabla de tutoriales.');
        }
        DB::connection('central')->beginTransaction();
        URL::defaults(['panelDominio' => strtolower((string) config('tenancy.dominio'))]);
        $dueno = Superadmin::create(['nombre' => 'DUEÑO', 'email' => uniqid().'@prueba.test', 'password' => 'clave-de-prueba', 'activo' => true, 'es_dueno' => true]);
        $this->actingAs($dueno, 'superadmin');
    }

    protected function tearDown(): void
    {
        if (DB::connection('central')->transactionLevel() > 0) {
            DB::connection('central')->rollBack();
        }
        parent::tearDown();
    }

    public function test_un_tutorial_puede_ser_solo_el_video_de_youtube(): void
    {
        $this->post(route('admin.tutoriales.guardar'), ['rubro' => 'TODOS', 'titulo' => 'EMITE TU PRIMERA VENTA',
            'video_url' => 'https://youtu.be/abcDEF12345', 'activo' => 1, 'pasos' => [['titulo' => '', 'texto' => '']]])
            ->assertSessionHasNoErrors()->assertRedirect();

        $t = DB::connection('central')->table('web_tutoriales')->where('titulo', 'EMITE TU PRIMERA VENTA')->first();
        $this->assertSame('[]', $t->pasos);

        // En la web: la miniatura del video de portada y «Video» en vez de «0 pasos»
        $this->get(route('sitio.tutorial'))->assertOk()->assertSee('https://i.ytimg.com/vi/abcDEF12345/hqdefault.jpg', false)
            ->assertSee('EMITE TU PRIMERA VENTA');
        $this->get(route('sitio.tutorial.ver', $t->slug))->assertOk()->assertSee('youtube-nocookie.com/embed/abcDEF12345', false)
            ->assertSee('min · Video')->assertDontSee('0 pasos');
    }

    public function test_sin_video_hace_falta_al_menos_un_paso(): void
    {
        $this->post(route('admin.tutoriales.guardar'), ['rubro' => 'TODOS', 'titulo' => 'SIN NADA', 'pasos' => [['titulo' => '', 'texto' => '']]])
            ->assertSessionHasErrors('pasos');
    }
}

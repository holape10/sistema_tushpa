<?php

namespace Tests\Feature;

use App\Models\Central\Cliente;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Empresa suspendida por falta de pago: no entra, y la caja sin internet recibe la marca para cerrarse en la PC */
class EmpresaSuspendidaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        try {
            DB::connection('central')->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Sin la base central: '.$e->getMessage());
        }
        DB::connection('central')->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection('central')->transactionLevel() > 0) {
            DB::connection('central')->rollBack();
        }
        parent::tearDown();
    }

    private function empresa(string $estado): string
    {
        Cliente::create(['ruc' => '20777777771', 'base_datos' => 'bd_prueba_susp', 'razon_social' => 'EMPRESA SUSPENDIDA', 'estado' => $estado]);

        return 'https://20777777771.'.strtolower((string) config('tenancy.dominio'));
    }

    public function test_la_caja_sin_internet_recibe_la_marca_de_suspendida(): void
    {
        $url = $this->empresa('SUSPENDIDO');

        $this->getJson($url.'/caja-sin-internet/paquete?pc=CAJA1')
            ->assertStatus(503)->assertHeader('X-Tushpa-Suspendida', '1');
    }

    public function test_la_pantalla_de_suspendido_cierra_la_caja_guardada_en_la_pc(): void
    {
        $url = $this->empresa('SUSPENDIDO');

        $this->get($url.'/caja-sin-internet')->assertStatus(503)->assertHeader('X-Tushpa-Suspendida', '1')
            ->assertSee('js/caja-sin-internet.js', false)->assertSee('CajaOffline.marcarSuspendida()', false)
            ->assertSee("caches.delete('tushpa-caja')", false);
    }

    public function test_una_empresa_activa_no_lleva_la_marca(): void
    {
        $url = $this->empresa('ACTIVO');

        $this->assertNull($this->get($url.'/login')->headers->get('X-Tushpa-Suspendida'));
    }
}

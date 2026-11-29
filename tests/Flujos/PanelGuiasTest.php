<?php

namespace Tests\Flujos;

use App\Http\Controllers\Admin\ComprobanteController;
use App\Models\Central\Cliente;
use App\Models\Central\Superadmin;
use App\Support\Sunat\GuiaRemision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/** Panel › Comprobantes SUNAT › Guías: las guías por revisar de una empresa se anulan o se eliminan desde el panel */
class PanelGuiasTest extends FlujoTestCase
{
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('central')->beginTransaction();
        URL::defaults(['panelDominio' => strtolower((string) config('tenancy.dominio'))]);
        $this->cliente = Cliente::create(['ruc' => (string) $this->usuario->IdEmpresa, 'base_datos' => DB::connection()->getDatabaseName(),
            'razon_social' => 'EMPRESA DE PRUEBA', 'estado' => 'ACTIVO']);
        $dueno = Superadmin::create(['nombre' => 'DUEÑO', 'email' => uniqid().'@prueba.test', 'password' => 'clave-de-prueba', 'activo' => true, 'es_dueno' => true]);
        $this->actingAs($dueno, 'superadmin');
    }

    protected function tearDown(): void
    {
        DB::connection('central')->rollBack();
        parent::tearDown();
    }

    private function guia(string $estado): int
    {
        $id = GuiaRemision::registrar($this->usuario, ['fecha_traslado' => now()->toDateString(), 'motivo' => '01', 'modalidad' => '02', 'peso' => 10,
            'dest_tdicod' => '6', 'dest_num' => '20493508645', 'dest_nom' => 'HONDA SELVA DEL PERU SA', 'partida_ubigeo' => '160101', 'partida_direccion' => 'JR PRUEBA 1',
            'llegada_ubigeo' => '160101', 'llegada_direccion' => 'CARRETERA IQUITOS NAUTA KM 5.5', 'cond_tdicod' => '1', 'cond_num' => '43499706',
            'cond_nombres' => 'LITO', 'cond_apellidos' => 'HUANAQUIRI', 'cond_licencia' => 'Q43499706', 'placa' => 'ABC123'],
            [['descripcion' => 'CAJA DE EMBALAJE', 'umecod' => 'NIU', 'cantidad' => 15]]);
        DB::table('gre_cabecera')->where('gre_id', $id)->update(['est_sunat' => $estado]);

        return $id;
    }

    /** La acción del panel sobre la base de esta prueba (el panel abre la base de la empresa en otra conexión, que no ve esta prueba) */
    private function accion(string $accion, int $id): array
    {
        return (new \ReflectionMethod(ComprobanteController::class, 'accionGuia'))->invoke(null, $accion, $id, 'MERCADERIA NO SALIO', 'SOPORTE');
    }

    public function test_la_pestana_de_guias_se_abre_desde_el_panel(): void
    {
        $this->get(route('admin.clientes.comprobantes', [$this->cliente->id, 'filtro' => 'guias']))->assertOk()
            ->assertSeeText('🚚 Guías')->assertSee('guiasPanel()', false)->assertSeeText('✖ Anular')->assertSeeText('🗑 Eliminar');
    }

    public function test_una_guia_que_no_llego_a_sunat_se_elimina(): void
    {
        $id = $this->guia('ERROR');

        $this->assertTrue($this->accion('eliminar', $id)['eliminado']);
        $this->assertFalse(DB::table('gre_cabecera')->where('gre_id', $id)->exists());
        $this->assertFalse(DB::table('gre_detalle')->where('gre_id', $id)->exists());
    }

    public function test_una_guia_aceptada_no_se_elimina_pero_se_anula(): void
    {
        $id = $this->guia('ACEPTADO');

        $this->assertFalse($this->accion('eliminar', $id)['ok']);
        $this->assertTrue(DB::table('gre_cabecera')->where('gre_id', $id)->exists());

        $r = $this->accion('anular', $id);
        $this->assertTrue($r['ok']);
        $g = DB::table('gre_cabecera')->where('gre_id', $id)->first();
        $this->assertSame('ANULADO', $g->est_sunat);
        $this->assertStringContainsString('MERCADERIA NO SALIO', $g->mensaje);
    }

    public function test_solo_las_guias_sin_resolver_quedan_por_revisar(): void
    {
        $pendiente = $this->guia('PENDIENTE');
        $enviada = $this->guia('ENVIADO');
        $aceptada = $this->guia('ACEPTADO');
        $anulada = $this->guia('RECHAZADO');
        $this->accion('anular', $anulada);

        $porRevisar = (new \ReflectionMethod(ComprobanteController::class, 'guiasPorRevisar'))->invoke(null)->pluck('gre_id')->map(fn ($x) => (int) $x)->all();
        $this->assertContains($pendiente, $porRevisar);
        $this->assertNotContains($enviada, $porRevisar);
        $this->assertNotContains($aceptada, $porRevisar);
        $this->assertNotContains($anulada, $porRevisar);
    }

    public function test_una_accion_desconocida_no_se_acepta(): void
    {
        $this->postJson(route('admin.clientes.guias.accion', [$this->cliente->id, 1]), ['accion' => 'aceptado'])->assertUnprocessable();
    }
}

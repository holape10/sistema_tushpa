<?php

namespace Tests\Unit;

use App\Support\ConsultaPeru;
use Illuminate\Http\Client\Request as Peticion;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Nombre de un DNI: primero el padrón propio, luego json.pe y, si no responde, apiperu.dev */
class ConsultaDniTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Sin padrón propio: la consulta sale a los servicios de afuera
        config(['database.connections.padron' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'services.jsonpe.token' => 'token-jsonpe', 'services.jsonpe.url' => 'https://api.json.pe/api',
            'services.apiperu.token' => 'token-apiperu', 'services.apiperu.url' => 'https://api.apiperu.dev/api']);
    }

    public function test_json_pe_responde_primero_con_apellidos_y_nombres(): void
    {
        Http::fake(['api.json.pe/*' => Http::response(['success' => true, 'data' => ['nombre_completo' => 'CASTILLO TERRONES, JOSE PEDRO',
            'nombres' => 'JOSE PEDRO', 'apellido_paterno' => 'CASTILLO', 'apellido_materno' => 'TERRONES']])]);

        $this->assertSame(['nombre' => 'CASTILLO TERRONES JOSE PEDRO', 'fuente' => 'jsonpe'], ConsultaPeru::dni('27427864'));
        Http::assertSent(fn (Peticion $p) => $p->url() === 'https://api.json.pe/api/dni' && $p['dni'] === '27427864' && $p->hasHeader('Authorization', 'Bearer token-jsonpe'));
        Http::assertNotSent(fn (Peticion $p) => str_contains($p->url(), 'apiperu'));
    }

    public function test_si_json_pe_no_lo_encuentra_pregunta_a_apiperu(): void
    {
        Http::fake([
            'api.json.pe/*' => Http::response(['success' => false, 'message' => 'No se encontró DNI'], 404),
            'api.apiperu.dev/*' => Http::response(['success' => true, 'data' => ['nombre_completo' => 'JOSE PEDRO CASTILLO TERRONES']]),
        ]);

        $this->assertSame(['nombre' => 'JOSE PEDRO CASTILLO TERRONES', 'fuente' => 'apiperu'], ConsultaPeru::dni('27427864'));
    }

    public function test_sin_token_de_json_pe_va_directo_a_apiperu(): void
    {
        config(['services.jsonpe.token' => null]);
        Http::fake(['api.apiperu.dev/*' => Http::response(['success' => true, 'data' => ['nombre_completo' => 'JOSE PEDRO CASTILLO TERRONES']])]);

        $this->assertSame('apiperu', ConsultaPeru::dni('27427864')['fuente']);
        Http::assertNotSent(fn (Peticion $p) => str_contains($p->url(), 'json.pe'));
    }
}

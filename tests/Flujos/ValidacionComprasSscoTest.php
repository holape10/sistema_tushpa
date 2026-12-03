<?php

namespace Tests\Flujos;

use App\Support\Sunat\Ssco;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Validación masiva de compras en SUNAT y proveedores sin capacidad operativa (SSCO) */
class ValidacionComprasSscoTest extends FlujoTestCase
{
    private const SSCO = '20611019557';

    protected function setUp(): void
    {
        parent::setUp();
        // La lista va junto al padrón: en las pruebas, en la base de pruebas (fuera de la transacción: se borra al final)
        config(['database.connections.padron.database' => config('database.connections.mysql.database')]);
        DB::purge('padron');
        Cache::forget('ssco-hay');
    }

    protected function tearDown(): void
    {
        Schema::connection('padron')->dropIfExists('ssco');
        parent::tearDown();
    }

    private function compra(string $ruc, string $numero): int
    {
        $prov = DB::table('proveedor')->where('prov_ruc', $ruc)->where('IdEmpresa', $this->usuario->IdEmpresa)->value('prov_id')
            ?? DB::table('proveedor')->insertGetId(['prov_ruc' => $ruc, 'prov_raz' => 'PROVEEDOR '.$ruc, 'IdEmpresa' => $this->usuario->IdEmpresa]);

        return DB::table('compras_cabecera')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'tdocod' => '01',
            'com_doc_ser' => 'F001', 'com_doc_num' => $numero, 'prov_id' => $prov, 'prov_num' => $ruc, 'com_fec' => now()->toDateString(),
            'total_com' => 118, 'est_compra' => 'Registrado']);
    }

    public function test_baja_las_listas_de_sunat_y_marca_al_proveedor_ssco(): void
    {
        Http::fake([
            '*sujesincapacidadOperativa.xlsx' => Http::response("RUC,Razón social,Domicilio fiscal,Resolución de atribución como SSCO\n".self::SSCO.",EMPRESA FANTASMA SAC,LIMA,Resolución de Intendencia N.° 024\n"),
            '*descarga-relacion-ssco.xlsx' => Http::response("Ítem,Número de RUC,Denominación o razón social,Supuesto específico que motiva la inclusión\n1,20616712285,VINCULADA SAC,Titular de la EIRL SSCO posee más de 20%\n"),
        ]);

        $this->assertSame(['SSCO' => 1, 'VINCULADO' => 1], Ssco::actualizar());
        $this->compra(self::SSCO, '100');
        $this->compra('20100070970', '101');

        $html = $this->get(route('compras.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '⛔ SSCO'), 'Solo el proveedor de la lista.');
        $this->assertSame(['20616712285'], array_map('strval', array_keys(Ssco::buscar(['20616712285', '20100070970']))));
    }

    public function test_valida_en_sunat_de_a_lotes_hasta_terminar(): void
    {
        config(['services.jsonpe.token' => 'tok', 'services.jsonpe.url' => 'https://jsonpe.test/api', 'services.apiperu.token' => null]);
        Http::fake(['jsonpe.test/*' => fn ($r) => Http::response(['success' => true, 'data' => [
            'comprobante_estado_descripcion' => $r['numero_documento'] === '7' ? 'NO EXISTE' : 'ACEPTADO']])]);
        foreach (range(1, 12) as $n) {
            $this->compra('20100070970', (string) $n);
        }
        $rango = ['desde' => now()->toDateString(), 'hasta' => now()->toDateString()];

        $primero = $this->postJson(route('compras.validar_lote'), $rango)->assertOk()->json();
        $this->assertSame([10, 2], [count($primero['hechas']), $primero['faltan']]);
        $segundo = $this->postJson(route('compras.validar_lote'), $rango)->assertOk()->json();
        $this->assertSame([2, 0], [count($segundo['hechas']), $segundo['faltan']]);

        $this->assertSame('NO EXISTE', DB::table('compras_cabecera')->where('com_doc_num', '7')->value('sunat_estado'));
        $this->assertSame(11, DB::table('compras_cabecera')->where('sunat_estado', 'ACEPTADO')->count());
    }
}

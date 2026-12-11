<?php

namespace Tests\Flujos;

use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Support\Sunat\SunatService;
use App\Support\VentaDirecta;
use Greenter\Ws\Services\SunatEndpoints;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Empresa con "Tipo de envío: OSE" (como en el sistema anterior): sus comprobantes van a Nubefact y no directo a SUNAT */
class EnvioOseTest extends FlujoTestCase
{
    private function sunat(array $empresa): SunatService
    {
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update($empresa);

        return new SunatService(Empresa::findOrFail($this->usuario->IdEmpresa), EmpresaNegocio::findOrFail($this->sucursal));
    }

    public function test_con_ose_envia_a_nubefact_en_produccion_y_a_su_demo_en_pruebas(): void
    {
        $this->assertSame(SunatService::OSE_PRODUCCION, $this->sunat(['tip_env_fac_id' => '02', 'produccion' => '1'])->endpoint());
        // En empresas antiguas el OSE quedó guardado como 2 (sin el cero)
        $this->assertSame(SunatService::OSE_BETA, $this->sunat(['tip_env_fac_id' => '2', 'produccion' => '0'])->endpoint());
        $this->assertSame(SunatEndpoints::FE_PRODUCCION, $this->sunat(['tip_env_fac_id' => '01', 'produccion' => '1'])->endpoint());
    }

    public function test_con_ose_sin_su_usuario_y_clave_avisa_que_faltan(): void
    {
        $sunat = $this->sunat(['tip_env_fac_id' => '02', 'produccion' => '0', 'wsusuario' => '', 'claveSunat' => '']);

        $this->expectExceptionMessage('configura el usuario y la clave del OSE');
        (new \ReflectionMethod($sunat, 'see'))->invoke($sunat);
    }

    public function test_el_mismo_comprobante_no_se_manda_dos_veces_a_la_vez(): void
    {
        $sunat = $this->sunat(['produccion' => '1']);
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('GASEOSA', 5), 1]]), 'PV');
        // Otro envío del mismo comprobante (doble clic) ya está en curso
        $candado = Cache::lock('sunat-envio:'.DB::connection()->getDatabaseName().':'.$id, 150);
        $candado->get();
        SunatService::$esperaEnvio = 0;
        try {
            $this->expectExceptionMessage('ya se está enviando');
            $sunat->enviarComprobante((int) $id);
        } finally {
            $candado->release();
            SunatService::$esperaEnvio = 60;
        }
    }

    public function test_lee_la_fecha_de_respuesta_de_la_constancia(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cdr');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('R-10747218841-01-FA03-1.xml', '<ar:ApplicationResponse><cbc:IssueDate>2025-03-02</cbc:IssueDate><cbc:ResponseDate>2025-03-01</cbc:ResponseDate></ar:ApplicationResponse>');
        $zip->close();

        $this->assertSame('2025-03-01', SunatService::fechaCdr(file_get_contents($tmp)));
        $this->assertNull(SunatService::fechaCdr(null));
        unlink($tmp);
    }
}

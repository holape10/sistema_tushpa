<?php

namespace Tests\Flujos;

use Illuminate\Support\Facades\DB;

/** Asistencia con la cara: el kiosko reconoce al trabajador y el servidor marca con las mismas reglas que con el DNI */
class AsistenciaCaraTest extends FlujoTestCase
{
    private function trabajador(?int $sucursal = null, int $asistencia = 1): int
    {
        return DB::table('empleado')->insertGetId(['emp_nom' => 'ANA', 'emp_ape_pat' => 'RAMOS', 'emp_num_doc' => (string) random_int(10000000, 99999999),
            'id_empresa_negocio' => $sucursal ?? $this->sucursal, 'asistencia' => $asistencia]);
    }

    public function test_marca_la_entrada_del_trabajador_reconocido(): void
    {
        $emp = $this->trabajador();

        $this->postJson(route('asistencia.cara'), ['emp_id' => $emp])->assertOk()->assertJson(['success' => true]);

        $marca = DB::table('asistencias')->where('emp_id', $emp)->first();
        $this->assertNotNull($marca->check_in_1);
        $this->assertSame('CARA', $marca->origen);
    }

    public function test_no_marca_a_quien_no_tiene_asistencia_o_es_de_otra_sucursal(): void
    {
        $sinAsistencia = $this->trabajador(asistencia: 0);
        $deOtra = $this->trabajador(sucursal: $this->sucursal + 999999);

        foreach ([$sinAsistencia, $deOtra] as $emp) {
            $this->postJson(route('asistencia.cara'), ['emp_id' => $emp])->assertOk()->assertJson(['success' => false]);
        }
        $this->assertSame(0, DB::table('asistencias')->whereIn('emp_id', [$sinAsistencia, $deOtra])->count());
    }
}

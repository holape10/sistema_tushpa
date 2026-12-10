<?php

namespace Tests\Flujos;

use App\Support\Planilla;
use Illuminate\Support\Facades\DB;

/** Lo que la planilla toma de la asistencia: faltas y tardanzas del mes */
class PlanillaAsistenciaTest extends FlujoTestCase
{
    public function test_un_feriado_de_la_sucursal_no_se_descuenta_como_falta(): void
    {
        $emp = DB::table('empleado')->insertGetId(['emp_nom' => 'ANA', 'id_empresa_negocio' => $this->sucursal, 'asistencia' => 1]);
        $turno = DB::table('asistencia_turnos')->insertGetId(['id_empresa_negocio' => $this->sucursal, 'codigo' => 'TX', 'tipo' => 'TRABAJO',
            'hora_entrada_1' => '08:00', 'hora_salida_1' => '16:00']);
        foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $dia) {
            DB::table('asistencia_horarios')->insert(['emp_id' => $emp, 'fecha' => $dia, 'turno_id' => $turno]);
        }
        // El 6 es feriado propio de la sucursal; el 7 marcó con 15 minutos de tardanza; el 5 faltó
        DB::table('feriados')->insert(['id_empresa_negocio' => $this->sucursal, 'fecha' => '2026-10-06', 'descripcion' => 'ANIVERSARIO']);
        DB::table('asistencias')->insert(['emp_id' => $emp, 'id_empresa_negocio' => $this->sucursal, 'fecha' => '2026-10-07',
            'check_in_1' => '2026-10-07 08:15:00', 'tardanza_minutos' => 15]);

        $this->assertSame(['faltas' => 1, 'tardanza' => 15], Planilla::asistencia($emp, '202610'));
    }

    public function test_traer_asistencia_pone_faltas_tardanzas_y_horas_extra_y_respeta_lo_escrito_a_mano(): void
    {
        $emp = DB::table('empleado')->insertGetId(['emp_nom' => 'LUIS', 'id_empresa_negocio' => $this->sucursal, 'asistencia' => 1]);
        DB::table('planilla_trabajadores')->insert(['emp_id' => $emp, 'IdEmpresa' => $this->usuario->IdEmpresa, 'sueldo' => 2400, 'activo' => 1]);
        $turno = DB::table('asistencia_turnos')->insertGetId(['id_empresa_negocio' => $this->sucursal, 'codigo' => 'TY', 'tipo' => 'TRABAJO',
            'hora_entrada_1' => '08:00', 'hora_salida_1' => '16:00', 'tolerancia_minutos' => 10]);
        foreach (['2026-10-12', '2026-10-13'] as $dia) {
            DB::table('asistencia_horarios')->insert(['emp_id' => $emp, 'fecha' => $dia, 'turno_id' => $turno]);
        }
        // El 12 faltó; el 13 se quedó 3 horas más (2 al 25 % y 1 al 35 %)
        DB::table('asistencias')->insert(['emp_id' => $emp, 'id_empresa_negocio' => $this->sucursal, 'fecha' => '2026-10-13', 'turno_id' => $turno,
            'check_in_1' => '2026-10-13 08:00:00', 'check_out_1' => '2026-10-13 19:00:00', 'tardanza_minutos' => 0]);
        $planilla = DB::table('planillas')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'periodo' => '202610', 'estado' => 'BORRADOR']);
        $fila = DB::table('planilla_detalle')->insertGetId(['planilla_id' => $planilla, 'emp_id' => $emp, 'nombre' => 'LUIS', 'dias' => 30, 'bonos' => 100]);

        $this->post(route('planilla.asistencia', $planilla))->assertRedirect()->assertSessionHas('success');

        $d = DB::table('planilla_detalle')->where('id', $fila)->first();
        $this->assertEquals([1, 0, 2, 1, 100], [(float) $d->faltas, (int) $d->tardanza_min, (float) $d->he25, (float) $d->he35, (float) $d->bonos]);
        $this->assertEquals(round(2400 / 30 / 8 * (2 * 1.25 + 1 * 1.35), 2), (float) $d->horas_extra);
        $this->assertEquals(80.0, (float) $d->desc_faltas, 'Un día: 2400 / 30');
    }

    public function test_una_planilla_cerrada_no_se_toca(): void
    {
        $planilla = DB::table('planillas')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'periodo' => '202609', 'estado' => 'CERRADA']);

        $this->post(route('planilla.asistencia', $planilla))->assertRedirect()->assertSessionHasErrors('planilla');
    }
}

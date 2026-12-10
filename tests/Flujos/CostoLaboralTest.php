<?php

namespace Tests\Flujos;

use App\Models\User;
use App\Support\CostoLaboral;
use Illuminate\Support\Facades\DB;

/** Costo laboral: cuánto de lo vendido se va en el personal y a qué horas sobra o falta gente */
class CostoLaboralTest extends FlujoTestCase
{
    private function trabajador(float $sueldo, ?int $sucursal = null): int
    {
        $id = DB::table('empleado')->insertGetId(['emp_nom' => 'TRABAJADOR '.uniqid(), 'id_empresa_negocio' => $sucursal ?? $this->sucursal]);
        DB::table('planilla_trabajadores')->insert(['emp_id' => $id, 'IdEmpresa' => $this->usuario->IdEmpresa, 'sueldo' => $sueldo, 'activo' => 1,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function vender(float $total): void
    {
        $p = $this->producto('PLATO '.uniqid(), $total);
        $this->postJson(route('pv.registrar'), $this->venta([[$p, 1]]))->assertOk()->assertJsonMissing(['estado' => 'error']);
    }

    public function test_sin_planilla_del_mes_se_estima_con_los_sueldos_de_la_sucursal(): void
    {
        DB::table('planilla_parametros')->insert(['IdEmpresa' => $this->usuario->IdEmpresa, 'anio' => 2026, 'rmv' => 1130, 'essalud' => 9]);
        $this->trabajador(1500);
        $this->trabajador(9999, $this->otraSucursal());   // de otra sucursal: no cuenta
        $this->vender(5000);

        $c = CostoLaboral::costoMes($this->sucursal, $this->usuario->IdEmpresa, '202610');
        $this->assertSame('estimado', $c['fuente']);
        $this->assertEquals(1635.0, $c['costo'], '1500 + 9 % de EsSalud');

        $ventas = CostoLaboral::ventas($this->sucursal, '2026-10-01', '2026-10-31');
        $this->assertGreaterThan(0, $ventas);
        $r = $this->get(route('planilla.costo_laboral', ['periodo' => '202610']))->assertOk();
        $this->assertEquals(round(1635 / $ventas * 100, 1), $r->viewData('actual')['porcentaje']);
    }

    public function test_con_planilla_del_mes_usa_lo_pagado_mas_essalud(): void
    {
        $emp = $this->trabajador(1500);
        $planilla = DB::table('planillas')->insertGetId(['IdEmpresa' => $this->usuario->IdEmpresa, 'periodo' => '202610', 'estado' => 'CERRADA']);
        DB::table('planilla_detalle')->insert(['planilla_id' => $planilla, 'emp_id' => $emp, 'nombre' => 'TRABAJADOR', 'total_ingresos' => 2000, 'essalud' => 180]);

        $c = CostoLaboral::costoMes($this->sucursal, $this->usuario->IdEmpresa, '202610');

        $this->assertSame(['costo' => 2180.0, 'fuente' => 'planilla', 'trabajadores' => 1], $c);
    }

    public function test_por_hora_cruza_la_asistencia_con_las_ventas(): void
    {
        $emp = $this->trabajador(1500);
        DB::table('asistencias')->insert(['emp_id' => $emp, 'id_empresa_negocio' => $this->sucursal, 'fecha' => '2026-10-30',
            'check_in_1' => '2026-10-30 11:00:00', 'check_out_1' => '2026-10-30 13:30:00']);
        $this->vender(300);   // a las 12:00

        $r = CostoLaboral::porHora($this->sucursal, '202610');

        $horas = collect($r['horas'])->keyBy('hora');
        $this->assertSame(1, $r['dias']);
        $this->assertEquals([1.0, 1.0, 0.5], [$horas[11]['personas'], $horas[12]['personas'], $horas[13]['personas']]);
        $this->assertEquals(0.0, $horas[11]['ventas']);
        $this->assertGreaterThan(0, $horas[12]['por_persona']);
    }

    public function test_sin_la_opcion_en_su_menu_el_cajero_no_entra(): void
    {
        $cajero = $this->usuario->replicate();
        $cajero->email = 'cajero'.uniqid().'@prueba.test';
        $cajero->save();
        DB::table('role_user')->insert(['role_id' => 3, 'user_IdUsuario' => $cajero->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        $this->actingAs(User::find($cajero->IdUsuario));
        $this->get(route('planilla.costo_laboral'))->assertForbidden();
    }

    private function otraSucursal(): int
    {
        $fila = (array) DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->first();
        unset($fila['id_empresa_negocio']);
        $fila['nombre_comercial'] = 'OTRA SEDE';

        return DB::table('empresa_negocios')->insertGetId($fila);
    }
}

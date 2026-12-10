<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Cocina: tiempos de cada plato (de lo que ya guarda la pantalla de cocina) y qué preparar según lo vendido */
class CocinaReportesTest extends FlujoTestCase
{
    /** Un plato que pasó por la pantalla de cocina: llegó a cierta hora y se marcó listo X minutos después */
    private function despachado(string $plato, string $llego, ?int $minutos, float $cantidad = 1): void
    {
        $ticket = DB::table('cocina_tickets')->insertGetId(['ped_id' => 1, 'id_empresa_negocio' => $this->sucursal, 'destino' => 'MESA 1',
            'creado' => $llego, 'tipo' => 'NUEVO']);
        DB::table('cocina_items')->insert(['ticket_id' => $ticket, 'descripcion' => $plato, 'cantidad' => $cantidad,
            'listo' => $minutos === null ? null : Carbon::parse($llego)->addMinutes($minutos)]);
    }

    private function plato(string $nombre, float $precio): Producto
    {
        $p = $this->producto($nombre, $precio);
        DB::table('productos')->where('IdProducto', $p->IdProducto)->update(['promocion' => 2]);

        return $p->fresh();
    }

    public function test_tiempos_por_plato_hora_y_dia_sin_contar_lo_olvidado(): void
    {
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)->update(['kds_rojo' => 20]);
        $this->despachado('LOMO SALTADO', '2026-10-30 13:00:00', 30, 2);
        $this->despachado('LOMO SALTADO', '2026-10-30 13:10:00', 10);
        $this->despachado('CEVICHE', '2026-10-30 20:00:00', 6);
        $this->despachado('CEVICHE', '2026-10-30 20:30:00', 400);      // nadie lo marcó listo a tiempo: no cuenta
        $this->despachado('CHAUFA', '2026-10-30 12:00:00', null);       // aún en cocina: no cuenta

        $r = $this->get(route('cocina.tiempos', ['desde' => '2026-10-30', 'hasta' => '2026-10-30']))->assertOk();

        $platos = $r->viewData('platos')->keyBy('grupo');
        $this->assertSame(['LOMO SALTADO', 'CEVICHE'], $platos->keys()->all(), 'El más lento arriba');
        $this->assertEquals(20.0, $platos['LOMO SALTADO']->promedio);
        $this->assertEquals(2.0, $platos['LOMO SALTADO']->tarde, 'Las 2 porciones de 30 minutos pasaron los 20 del rojo');
        $this->assertEquals(4.0, $r->viewData('despachados'));
        $this->assertEquals(50.0, $r->viewData('porcentaje_tarde'));
        $this->assertSame([13, 20], $r->viewData('horas')->pluck('grupo')->map(fn ($h) => (int) $h)->all());
    }

    public function test_que_preparar_segun_los_mismos_dias_de_la_semana_y_las_recetas(): void
    {
        $lomo = $this->plato('LOMO SALTADO', 25);
        $arroz = $this->producto('ARROZ', 4, 100);
        DB::table('productos')->where('IdProducto', $arroz->IdProducto)->update(['umecod' => 'KGM', 'promocion' => 4]);
        DB::table('producto_receta')->insert(['IdProducto' => $lomo->IdProducto, 'IdInsumo' => $arroz->IdProducto, 'cantidad' => 0.25, 'umecod' => 'KGM',
            'id_empresa_negocio' => $this->sucursal]);

        // Viernes anteriores: 10 y 15 lomos (dos viernes sin abrir no bajan el promedio); un jueves no cuenta
        foreach (['2026-10-23' => 10, '2026-10-16' => 15, '2026-10-22' => 50] as $dia => $cantidad) {
            Carbon::setTestNow(Carbon::parse($dia.' 13:00:00'));
            $this->postJson(route('pv.registrar'), $this->venta([[$lomo, $cantidad]]))->assertOk()->assertJsonMissing(['estado' => 'error']);
        }
        Carbon::setTestNow(Carbon::parse('2026-10-29 12:00:00'));
        // Las ventas ya gastaron arroz por la receta: hoy quedan 3 kg
        DB::table('producto_stock')->where('IdProducto', $arroz->IdProducto)->update(['stock' => 3]);

        $r = $this->get(route('cocina.prevision'))->assertOk();   // mañana viernes 30

        $plato = $r->viewData('platos')->first();
        $this->assertSame([13], [$plato->preparar], '(10 + 15) / 2 viernes con ventas = 12.5 → 13');
        $insumo = $r->viewData('insumos')->first();
        $this->assertEquals(3.25, $insumo->necesario, '13 lomos × 0.25 kg');
        $this->assertEquals(0.25, $insumo->falta, 'Hay 3 kg');
    }

    public function test_sin_la_opcion_en_su_menu_el_mozo_no_entra(): void
    {
        $mozo = $this->usuario->replicate();
        $mozo->email = 'mozo'.uniqid().'@prueba.test';
        $mozo->save();
        DB::table('role_user')->insert(['role_id' => 3, 'user_IdUsuario' => $mozo->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        $this->actingAs(User::find($mozo->IdUsuario));
        $this->get(route('cocina.tiempos'))->assertForbidden();
        $this->get(route('cocina.prevision'))->assertForbidden();
    }
}

<?php

namespace Tests\Flujos;

use App\Models\Turno;
use App\Models\User;
use App\Support\TableroInicio;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** El Inicio como tablero: cómo va el día, lo que hay que atender, la caja del cajero y los accesos que más usa cada uno */
class InicioTableroTest extends FlujoTestCase
{
    public function test_el_dueno_ve_lo_vendido_hoy_contra_la_semana_pasada_y_que_todo_esta_en_orden(): void
    {
        $p = $this->producto('GASEOSA 1L', 6, 50);
        VentaDirecta::registrar($this->usuario, $this->venta([[$p, 5]]), 'PV');
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$p, 4]]), 'PV');
        // La de la semana pasada, a esta misma hora
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['fecha_hora' => now()->subWeek()->subMinute(), 'ccafem' => now()->subWeek()->toDateString()]);
        DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal)->update(['est_sunat' => 'ACEPTADO']);

        $dia = TableroInicio::dia($this->sucursal);
        $this->assertEquals([30.0, 24.0, 25.0], [$dia['total'], $dia['antes'], $dia['variacion']]);

        $this->get(route('inicio'))->assertOk()->assertSee('Vendido hoy')->assertSee('S/ 30.00')->assertSee('▲ 25%', false)
            ->assertSee('Atiende esto hoy')->assertSee('Todo en orden')->assertDontSee('Buenas tardes');
    }

    public function test_lo_que_hay_que_atender_sale_con_su_boton(): void
    {
        $id = VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('CEMENTO', 32, 10), 1]], '01'), 'PV');
        DB::table('cuentas_cobrar')->insert(['IdCpe_cabecera' => $id, 'id_empresa_negocio' => $this->sucursal, 'total' => 320, 'abono' => 0, 'saldo' => 320,
            'fec_ven' => now()->subDays(3)->toDateString(), 'estado_cob' => 'PENDIENTE']);

        $this->get(route('inicio'))->assertOk()->assertSee('S/ 320.00 por cobrar vencido')->assertSee('Cobrar')->assertDontSee('Todo en orden');
    }

    public function test_el_cajero_ve_su_caja_y_va_directo_a_vender(): void
    {
        $cajero = $this->usuario->replicate();
        $cajero->email = 'cajero'.uniqid().'@prueba.test';
        $cajero->save();
        DB::table('role_user')->insert(['role_id' => 4, 'user_IdUsuario' => $cajero->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);
        Turno::create(['turno' => 2, 'IdUsuario' => $cajero->IdUsuario, 'apertura' => now()->setTime(8, 0), 'IdEmpresa' => $cajero->IdEmpresa,
            'id_empresa_negocio' => $this->sucursal, 'estado' => 'ABIERTO', 'monto' => 100]);

        $this->actingAs(User::find($cajero->IdUsuario))->get(route('inicio'))->assertOk()
            ->assertSee('Tu caja está abierta desde las 08:00')->assertSee('Ir a vender')->assertDontSee('Lo que descubrí');
    }

    public function test_los_accesos_rapidos_son_las_pantallas_que_mas_abre(): void
    {
        foreach (range(1, 3) as $i) {
            $this->get(route('kardex.stock'))->assertOk();
        }
        $this->get(route('kardex.inventario'))->assertOk();
        $this->get('/ventas/123/ver');   // con número: cuenta como /ventas, no crea otra fila

        $this->assertSame(3, (int) DB::table('menu_uso')->where('IdUsuario', $this->usuario->IdUsuario)->where('ruta', '/kardex/stock')->value('veces'));
        $this->assertFalse(DB::table('menu_uso')->where('ruta', 'like', '%123%')->exists());
        $this->get(route('inicio'))->assertOk()->assertSee('Lo que más usas');
        $accesos = collect([
            ['nombre' => 'Kardex', 'url' => url('/kardex'), 'icono' => 'x', 'color' => '#000', 'grupo' => 'Almacén'],
            ['nombre' => 'Stock Productos', 'url' => url('/kardex/stock'), 'icono' => 'x', 'color' => '#000', 'grupo' => 'Almacén'],
            ['nombre' => 'Inventario valorizado', 'url' => url('/kardex/inventario'), 'icono' => 'x', 'color' => '#000', 'grupo' => 'Almacén'],
            ['nombre' => 'Punto de venta', 'url' => url('/punto-venta'), 'icono' => 'x', 'color' => '#000', 'grupo' => 'Principal'],
        ]);

        $rapidos = TableroInicio::rapidos($this->usuario, $accesos, 3)->pluck('nombre')->all();

        $this->assertSame(['Stock Productos', 'Inventario valorizado', 'Punto de venta'], $rapidos, 'Lo más usado primero; luego lo principal.');
    }
}

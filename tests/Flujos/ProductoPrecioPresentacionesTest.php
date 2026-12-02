<?php

namespace Tests\Flujos;

use Illuminate\Support\Facades\DB;

/** Productos que se venden solo por sus presentaciones (caja, pack, unidad): su precio propio puede quedar en 0 */
class ProductoPrecioPresentacionesTest extends FlujoTestCase
{
    private function datos(string $nombre, array $presentaciones): array
    {
        return ['promocion' => '0', 'pronom' => $nombre, 'umecod' => 'NIU', 'propun' => '0', 'costo' => '0', 'proest' => 'Activo', 'presentaciones' => $presentaciones];
    }

    public function test_se_edita_con_precio_0_si_sus_presentaciones_tienen_precio(): void
    {
        $oreo = $this->producto('OREO ROLLO 30 X 108GR', 0);
        $pres = DB::table('producto_presentacion')->insertGetId(['IdProducto' => $oreo->IdProducto, 'umecod' => 'BX', 'nombre' => 'CAJA X 30', 'factor' => 30, 'precio' => 45, 'estado' => 1]);

        $this->from(route('productos.edit', $oreo->IdProducto))->put(route('productos.update', $oreo->IdProducto),
            $this->datos('OREO ROLLO 30 X 108GR', [['id' => $pres, 'umecod' => 'BX', 'nombre' => 'CAJA X 30', 'factor' => '30', 'precio' => '48']]))
            ->assertSessionHasNoErrors()->assertRedirect(route('productos.index'));

        $this->assertEquals([0.0, 48.0], [(float) DB::table('productos')->where('IdProducto', $oreo->IdProducto)->value('propun'),
            (float) DB::table('producto_presentacion')->where('id_presentacion', $pres)->value('precio')]);
    }

    public function test_sin_presentaciones_sigue_pidiendo_el_precio(): void
    {
        $colgate = $this->producto('COLGATE 50G', 0);

        $this->from(route('productos.edit', $colgate->IdProducto))->put(route('productos.update', $colgate->IdProducto), $this->datos('COLGATE 50G', []))
            ->assertSessionHasErrors('propun');
    }
}

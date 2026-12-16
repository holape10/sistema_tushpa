<?php

namespace Tests\Flujos;

use App\Models\Producto;
use App\Support\Notas;
use App\Support\PrevisionCocina;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Preparados en varias medidas (refresco por vaso, media jarra y jarra): la receta es de 1 vaso y cada medida la multiplica */
class PreparadoPresentacionesTest extends FlujoTestCase
{
    /** @return array{0: Producto, 1: Producto, 2: array<string, int>} refresco, maracuyá (0.1 kg por vaso) y sus presentaciones */
    private function refresco(): array
    {
        $refresco = $this->producto('REFRESCO MARACUYA', 5);
        DB::table('productos')->where('IdProducto', $refresco->IdProducto)->update(['promocion' => 2]);
        $fruta = $this->producto('MARACUYA', 4, 10);
        DB::table('productos')->where('IdProducto', $fruta->IdProducto)->update(['promocion' => 4, 'umecod' => 'KGM', 'costo' => 4]);
        DB::table('producto_receta')->insert(['IdProducto' => $refresco->IdProducto, 'IdInsumo' => $fruta->IdProducto, 'cantidad' => 0.1, 'umecod' => 'KGM',
            'id_empresa_negocio' => $this->sucursal]);

        $this->put(route('productos.update', $refresco->IdProducto), ['promocion' => '2', 'pronom' => 'REFRESCO MARACUYA', 'umecod' => 'NIU', 'propun' => '5',
            'costo' => '0', 'proest' => 'Activo', 'presentaciones' => [
                ['umecod' => 'NIU', 'nombre' => 'media jarra', 'factor' => '2', 'precio' => '9'],
                ['umecod' => 'NIU', 'nombre' => 'jarra', 'factor' => '4', 'precio' => '16'],
            ]])->assertSessionHasNoErrors();

        return [$refresco->fresh(), $fruta, DB::table('producto_presentacion')->where('IdProducto', $refresco->IdProducto)->where('estado', 1)->pluck('id_presentacion', 'nombre')->all()];
    }

    /** Vende 1 vaso y 2 jarras desde el punto de venta del restaurante */
    private function vender(Producto $refresco, array $pres, string $tdocod = '03'): int
    {
        $datos = $this->venta([[$refresco, 1], [$refresco, 2, 16]], $tdocod, ['enviar_cocina' => 1]);
        $datos['items'][1]['presentacion'] = $pres['JARRA'];

        return (int) $this->postJson(route('cobros.directa.registrar'), $datos)->assertJson(['estado' => 'success'])->json('id');
    }

    public function test_la_jarra_gasta_los_insumos_de_sus_vasos_y_al_anular_vuelven(): void
    {
        [$refresco, $fruta, $pres] = $this->refresco();
        $this->assertSame(['JARRA', 'MEDIA JARRA'], collect($pres)->keys()->sort()->values()->all());

        $id = $this->vender($refresco, $pres);

        $this->assertEquals(9.1, $this->stock($fruta), '1 vaso + 2 jarras de 4 vasos = 9 vasos x 0.1 kg');
        $jarra = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->where('cpe_det_factor', 4)->first();
        $this->assertEquals(1.6, $jarra->costo, 'El costo de la jarra es el de 4 vasos');
        $this->assertSame(['REFRESCO MARACUYA', 'REFRESCO MARACUYA - JARRA'], DB::table('cocina_items')
            ->whereIn('IdProducto', [$refresco->IdProducto])->orderBy('descripcion')->pluck('descripcion')->all(), 'Cocina sabe que es jarra');

        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['est_sunat' => 'ACEPTADO', 'enviado' => 1]);
        Notas::emitir($this->usuario, $id, ['tdocod' => '07', 'tipnot' => '01', 'motivo' => 'ANULACION DE LA OPERACION']);
        $this->assertEquals(10.0, $this->stock($fruta));
    }

    public function test_en_la_mesa_la_jarra_tambien_gasta_sus_vasos(): void
    {
        [$refresco, $fruta, $pres] = $this->refresco();
        $piso = DB::table('pisos')->insertGetId(['pis_nom' => 'SALON', 'id_empresa_negocio' => $this->sucursal]);
        $mesa = DB::table('mesas')->insertGetId(['mes_nom' => 'R1', 'pis_id' => $piso, 'mes_est' => 'Libre',
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal]);
        $this->postJson(route('comandas.set_servicio'), ['order_type' => 'salon', 'mesa_id' => $mesa, 'mesa_nombre' => 'R1'])->assertOk();
        $this->postJson(route('comandas.add_to_cart'), ['id' => $refresco->IdProducto, 'presentacion' => $pres['JARRA']])->assertOk();
        $this->postJson(route('comandas.enviar'))->assertOk();
        $pedido = (int) DB::table('pedidos')->where('mes_id', $mesa)->value('ped_id');

        $this->postJson(route('cobros.registrar'), ['ped_id' => $pedido, 'tdocod' => '03', 'estadopago' => $this->contado, 'fecEmi' => now()->toDateString(),
            'tdicod' => '1', 'clinum' => '00000000', 'clinom' => 'VENTA AL PORTADOR', 'id_med_pag' => [$this->efectivo], 'mon_med_pag' => [16], 'paga' => 16,
        ])->assertJson(['estado' => 'success']);

        $this->assertEquals(9.6, $this->stock($fruta));
    }

    public function test_devolver_una_jarra_regresa_solo_los_insumos_de_esa_jarra(): void
    {
        [$refresco, $fruta, $pres] = $this->refresco();
        $id = $this->vender($refresco, $pres, '01');
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['est_sunat' => 'ACEPTADO', 'enviado' => 1]);
        $jarra = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->where('cpe_det_factor', 4)->value('IdCpe_detalle');

        Notas::emitir($this->usuario, $id, ['tdocod' => '07', 'tipnot' => '07', 'motivo' => 'DEVOLUCION', 'items' => [['IdCpe_detalle' => $jarra, 'cantidad' => 1, 'precio' => 16]]]);

        $this->assertEquals(9.5, $this->stock($fruta), '9.1 + 4 vasos x 0.1');
    }

    public function test_devolver_un_saco_regresa_todas_sus_unidades(): void
    {
        $arroz = $this->producto('ARROZ', 4, 200);
        $saco = DB::table('producto_presentacion')->insertGetId(['IdProducto' => $arroz->IdProducto, 'umecod' => 'BX', 'nombre' => 'SACO', 'factor' => 50, 'precio' => 180, 'estado' => 1]);
        $datos = $this->venta([[$arroz, 2, 180]], '01');
        $datos['items'][0]['presentacion'] = $saco;
        $id = (int) $this->postJson(route('pv.registrar'), $datos)->assertJson(['estado' => 'success'])->json('id');
        $this->assertEquals(100.0, $this->stock($arroz));
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update(['est_sunat' => 'ACEPTADO', 'enviado' => 1]);

        Notas::emitir($this->usuario, $id, ['tdocod' => '07', 'tipnot' => '07', 'motivo' => 'DEVOLUCION',
            'items' => [['IdCpe_detalle' => DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->value('IdCpe_detalle'), 'cantidad' => 1, 'precio' => 180]]]);

        $this->assertEquals(150.0, $this->stock($arroz));
    }

    public function test_la_prevision_de_cocina_cuenta_la_jarra_en_vasos(): void
    {
        [$refresco, , $pres] = $this->refresco();
        $this->vender($refresco, $pres);

        $prevision = PrevisionCocina::para($this->sucursal, CarbonImmutable::now()->addWeek());

        $this->assertEquals(9, $prevision['platos']->first()->preparar);
    }
}

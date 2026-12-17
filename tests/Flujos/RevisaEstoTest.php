<?php

namespace Tests\Flujos;

use App\Models\Turno;
use App\Models\User;
use App\Support\RevisaEsto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** "Revisa esto": lo raro del día, junto y por persona; si el día fue normal no dice nada */
class RevisaEstoTest extends FlujoTestCase
{
    private function cajero(string $nombre): User
    {
        $u = $this->usuario->replicate();
        $u->fill(['email' => uniqid().'@prueba.test', 'apeusu' => $nombre])->save();
        DB::table('role_user')->insert(['role_id' => 3, 'user_IdUsuario' => $u->IdUsuario, 'id_empresa_negocio' => $this->sucursal]);

        return $u;
    }

    private function pedido(float $total, string $estado = 'Aperturado'): int
    {
        $id = (int) DB::table('pedidos')->insertGetId(['ped_tip' => 'Llevar', 'ped_fec' => now()->toDateString(), 'fecha_hora' => now(), 'ped_est' => $estado,
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'IdUsuario' => $this->usuario->IdUsuario, 'ped_tot' => $total]);
        DB::table('pedidos_detalle')->insert(['ped_id' => $id, 'IdProducto' => $this->producto('PLATO '.$id, $total)->IdProducto, 'IdEmpresa' => $this->usuario->IdEmpresa,
            'descripcion' => 'PLATO', 'ped_det_can' => 1, 'ped_det_pre' => $total, 'estadoitem' => 'Ingresado', 'item_facturado' => 0]);

        return $id;
    }

    private function anotar(User $quien, string $accion, int $veces, int $haceDias = 0): void
    {
        for ($i = 0; $i < $veces; $i++) {
            DB::table('bitacora')->insert(['fecha' => now()->subDays($haceDias), 'IdUsuario' => $quien->IdUsuario, 'usuario' => $quien->apeusu, 'modulo' => 'venta',
                'id_empresa_negocio' => $this->sucursal, 'IdEmpresa' => $quien->IdEmpresa, 'accion' => $accion, 'descripcion' => 'x', 'alerta' => 1]);
        }
    }

    private function vendio(User $quien): void
    {
        DB::table('pedidos')->insert(['ped_tip' => 'Llevar', 'ped_fec' => now()->toDateString(), 'fecha_hora' => now(), 'ped_est' => 'Cerrado',
            'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'mozo' => $quien->IdUsuario, 'IdUsuario' => $quien->IdUsuario]);
    }

    /** @return list<string> */
    private function titulos(): array
    {
        return array_column(RevisaEsto::de($this->sucursal, now()), 'titulo');
    }

    public function test_un_dia_normal_no_dice_nada(): void
    {
        $pedido = $this->pedido(50);
        $this->get(route('comandas.precuenta', $pedido))->assertOk();
        DB::table('pedidos')->where('ped_id', $pedido)->update(['ped_est' => 'Cerrado']);

        $this->assertSame([], $this->titulos());
        $this->assertNull(RevisaEsto::mensaje($this->sucursal, now()));
    }

    public function test_la_cuenta_que_baja_despues_de_la_precuenta_se_nota(): void
    {
        $bajo = $this->pedido(148);
        $anulado = $this->pedido(60);
        $unido = $this->pedido(70);
        foreach ([$bajo, $anulado, $unido] as $id) {
            $this->get(route('comandas.precuenta', $id))->assertOk();
        }
        DB::table('pedidos_detalle')->where('ped_id', $bajo)->update(['ped_det_pre' => 96]);
        DB::table('pedidos')->where('ped_id', $bajo)->update(['ped_est' => 'Cerrado']);
        DB::table('pedidos')->where('ped_id', $anulado)->update(['ped_est' => 'Anulado']);
        // Pasó a otra mesa: no es una baja
        DB::table('pedidos')->where('ped_id', $unido)->update(['ped_est' => 'Unido']);

        $titulos = $this->titulos();

        $this->assertCount(2, $titulos);
        $this->assertStringContainsString('se imprimió la precuenta y se anuló', $titulos[0]);
        $this->assertStringContainsString('bajó S/ 52.00 después de la precuenta', $titulos[1]);
    }

    public function test_quien_anula_mucho_mas_que_los_demas_sale_y_el_resto_no(): void
    {
        [$mucho, $poco, $otro] = [$this->cajero('CAJA DOS'), $this->cajero('CAJA UNO'), $this->cajero('CAJA TRES')];
        array_map(fn ($u) => $this->vendio($u), [$mucho, $poco, $otro]);
        $this->anotar($mucho, 'venta.anular', 6);
        $this->anotar($poco, 'venta.anular', 1);
        $this->anotar($this->usuario, 'venta.anular', 9);   // el administrador es quien recibe el aviso

        $this->assertSame(['CAJA DOS anuló 6 ventas en 7 días'], $this->titulos());
        $this->assertSame('Los demás, 0.5 en promedio.', RevisaEsto::de($this->sucursal, now())[0]['detalle']);
    }

    public function test_si_todos_anulan_parecido_o_ese_dia_no_paso_nada_no_avisa(): void
    {
        [$a, $b] = [$this->cajero('CAJA UNO'), $this->cajero('CAJA DOS')];
        $this->vendio($a);
        $this->vendio($b);
        $this->anotar($a, 'venta.anular', 5);
        $this->anotar($b, 'venta.anular', 4);
        $this->anotar($a, 'comanda.quitar', 8, haceDias: 3);

        $this->assertSame([], $this->titulos());
    }

    public function test_el_faltante_de_caja_que_se_repite_sale_una_sola_vez(): void
    {
        $cajero = $this->cajero('CAJA DOS');
        foreach ([0 => 60, 2 => 80, 3 => 100] as $dias => $contado) {
            Turno::create(['turno' => 1, 'IdUsuario' => $cajero->IdUsuario, 'apertura' => now()->subDays($dias)->subHours(5), 'cierre' => now()->subDays($dias),
                'IdEmpresa' => $this->usuario->IdEmpresa, 'id_empresa_negocio' => $this->sucursal, 'estado' => 'CERRADO', 'monto' => 100, 'montocierre' => $contado]);
        }

        $cosas = RevisaEsto::de($this->sucursal, now());

        $this->assertSame(['A CAJA DOS le faltó plata en caja 2 veces en 7 días'], array_column($cosas, 'titulo'));
        $this->assertStringContainsString('S/ 60.00', $cosas[0]['detalle']);
    }

    public function test_lo_que_falta_en_el_conteo_sale_con_su_valor(): void
    {
        $lomo = $this->producto('LOMO', 60, 10);
        $lomo->update(['costo' => 32, 'umecod' => 'KGM']);
        DB::table('movimientos_productos')->insert(['IdProducto' => $lomo->IdProducto, 'cantidad' => 4.2, 'costo' => 32, 'stock' => 5.8, 'stock_inicial' => 10, 'mov_tip' => 'E',
            'inv_cab_id' => 1, 'id_almacen' => $this->almacen, 'id_empresa_negocio' => $this->sucursal, 'fecha_mov' => now()->toDateString()]);

        $cosas = RevisaEsto::de($this->sucursal, now());

        $this->assertSame(['LOMO: faltan 4.2 kg en el conteo'], array_column($cosas, 'titulo'));
        $this->assertStringContainsString('S/ 134.40', $cosas[0]['detalle']);
    }

    public function test_por_telegram_llega_solo_a_quien_lo_prendio_y_la_pantalla_es_del_administrador(): void
    {
        config(['services.telegram.citas_token' => 'token-bot']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->get(route('comandas.precuenta', $this->pedido(148)))->assertOk();
        DB::table('pedidos')->where('id_empresa_negocio', $this->sucursal)->update(['ped_est' => 'Anulado']);
        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['telegram_chat_id' => '555', 'telegram_alertas' => true]);

        RevisaEsto::avisar(now(), false);
        Http::assertNothingSent();

        DB::table('users')->where('IdUsuario', $this->usuario->IdUsuario)->update(['telegram_revisa' => true]);
        RevisaEsto::avisar(now(), false);
        Http::assertSentCount(1);
        Http::assertSent(fn ($p) => $p['chat_id'] === '555' && str_contains($p['text'], 'Revisa esto') && str_contains($p['text'], 'S/ 148.00'));

        $this->get(route('dueno.revisa', ['fecha' => now()->toDateString()]))->assertOk()->assertSee('se imprimió la precuenta y se anuló');
        $this->actingAs($this->cajero('CAJA UNO'))->get(route('dueno.revisa'))->assertForbidden();
    }
}

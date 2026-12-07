<?php

namespace Tests\Flujos;

use Illuminate\Support\Facades\DB;

/** Venta masiva: cada cliente mensual sale con el comprobante que tiene elegido (o el que la ventana de Clientes le muestra) */
class VentaMasivaTest extends FlujoTestCase
{
    private function clienteMensual(string $tdicod, string $doc, ?string $comprobante): int
    {
        return DB::table('cliente')->insertGetId(['tdicod' => $tdicod, 'clinum' => $doc, 'clinom' => 'CLIENTE '.$doc, 'rucemp' => $this->usuario->IdEmpresa,
            'cliest' => 'Activo', 'mensual' => 1, 'monto' => 150, 'comprobante' => $comprobante]);
    }

    public function test_sin_comprobante_elegido_sale_factura_con_ruc_y_boleta_con_dni_y_lo_elegido_se_respeta(): void
    {
        $ruc = $this->clienteMensual('6', '20557120859', null);
        $dni = $this->clienteMensual('1', '45678912', null);
        $nota = $this->clienteMensual('6', '20541151649', '13');

        $this->get(route('ventas.masiva'))->assertOk()->assertViewHas('filas', function (array $filas) use ($ruc, $dni, $nota) {
            $tipo = collect($filas)->pluck('tdocod', 'clicod');

            return $tipo[$ruc] === '01' && $tipo[$dni] === '03' && $tipo[$nota] === '13';
        });
    }

    public function test_al_guardar_un_cliente_mensual_sin_elegir_comprobante_queda_el_que_muestra_la_ventana(): void
    {
        $id = $this->clienteMensual('6', '20557120859', null);

        $this->post(route('contactos.guardar', ['clientes', $id]), ['tdicod' => '6', 'doc' => '20557120859', 'nombre' => '10 MIL GRADOS S.A.C.',
            'activo' => true, 'mensual' => true, 'comprobante' => '', 'monto' => 150])->assertSessionHasNoErrors();

        $this->assertSame('01', DB::table('cliente')->where('clicod', $id)->value('comprobante'));
    }
}

<?php

namespace Tests\Flujos;

use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** El mensaje con el que se envía el comprobante por WhatsApp: el del sistema o el que escribió la sucursal */
class MensajeWhatsappTest extends FlujoTestCase
{
    private function ventaA(string $cliente): int
    {
        return VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('ARROZ', 50, 10), 4]], '01',
            ['tdicod' => '6', 'clinum' => '20100070970', 'clinom' => $cliente, 'clidir' => 'JR. PRUEBA 1']), 'PV');
    }

    public function test_sin_mensaje_propio_va_el_del_sistema_sin_emojis(): void
    {
        $id = $this->ventaA('ACHING TAUMA OSCAR JAVIER');

        $texto = $this->getJson(route('ventas.whatsapp', $id))->assertOk()->json('texto');

        $this->assertStringStartsWith('Hola Aching Tauma Oscar Javier, gracias por tu compra', $texto);
        $this->assertStringContainsString('por *S/ 200.00*', $texto);
        $this->assertStringContainsString('/cpe/pdf/'.$id.'?signature=', $texto);
        $this->assertDoesNotMatchRegularExpression('/[\x{10000}-\x{10FFFF}]/u', $texto, 'Sin emojis que WhatsApp de escritorio cambia por «�».');
    }

    public function test_la_sucursal_escribe_su_mensaje_y_el_enlace_nunca_falta(): void
    {
        $id = $this->ventaA('CLIENTES VARIOS');
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal)
            ->update(['mensaje_whatsapp' => 'Hola {cliente}. Tu {tipo} {numero} de S/ {total}. Gracias por preferirnos.']);

        $texto = $this->getJson(route('ventas.whatsapp', $id))->assertOk()->json('texto');

        $this->assertStringStartsWith('Hola. Tu factura', $texto, 'Sin nombre (cliente varios) no queda «Hola .»');
        $this->assertStringContainsString('de S/ 200.00. Gracias por preferirnos.', $texto);
        $this->assertStringContainsString('/cpe/pdf/'.$id.'?signature=', $texto, 'Si no puso {link}, el enlace va al final.');
    }
}

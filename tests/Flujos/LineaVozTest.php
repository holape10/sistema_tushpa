<?php

namespace Tests\Flujos;

/** Punto Venta: la línea libre también se puede dictar («disco de embrague 3 unidades a 12 soles») */
class LineaVozTest extends FlujoTestCase
{
    public function test_el_punto_venta_tiene_el_boton_para_dictar_la_linea_libre(): void
    {
        $this->get(route('pv.index'))->assertOk()
            ->assertSee('+ Línea libre')->assertSee('vozLineaLibre()', false)->assertSee('js/linea-voz.js', false);
    }
}

<?php

namespace Tests\Flujos;

use Illuminate\Support\Carbon;

/** Diseño de fiestas: Navidad del 1 al 25 de diciembre, Año Nuevo del 26 al 1 de enero, y el 2 vuelve el de siempre */
class FiestasTest extends FlujoTestCase
{
    private function panelEl(string $fecha)
    {
        Carbon::setTestNow(Carbon::parse($fecha.' 10:00:00'));

        return $this->get(route('mercaderia_parada.index'))->assertOk();
    }

    public function test_el_diseno_cambia_solo_con_la_fecha(): void
    {
        $this->panelEl('2026-11-30')->assertDontSee('Feliz Navidad')->assertDontSee('fiesta-luces');

        $this->panelEl('2026-12-01')->assertSee('Feliz Navidad')->assertSee('fiesta-luces');
        $this->panelEl('2026-12-25')->assertSee('Feliz Navidad');

        $this->panelEl('2026-12-26')->assertDontSee('Feliz Navidad')->assertSee('Feliz 2027')->assertSee('fiesta-dorada');
        $this->panelEl('2027-01-01')->assertSee('Feliz 2027');

        $this->panelEl('2027-01-02')->assertDontSee('Feliz 2027')->assertDontSee('fiesta-dorada')->assertSee('kene-franja');
    }
}

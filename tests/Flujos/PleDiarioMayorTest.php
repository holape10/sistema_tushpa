<?php

namespace Tests\Flujos;

use App\Support\Contabilidad\Contabilidad;
use App\Support\Contabilidad\Ple;

/** Libros electrónicos del PLE: Diario (5.1), su plan contable (5.3) y Mayor (6.1), con el nombre y los campos de SUNAT */
class PleDiarioMayorTest extends FlujoTestCase
{
    public function test_el_diario_y_el_mayor_salen_en_el_formato_del_ple(): void
    {
        $ruc = (string) $this->usuario->IdEmpresa;
        Contabilidad::asegurar($ruc);
        $cfg = Contabilidad::config($ruc);
        Contabilidad::crearAsiento($ruc, ['fecha' => '2026-10-15', 'subdiario' => '05', 'glosa' => 'Venta | factura', 'origen' => 'VENTAS', 'tdocod' => '01', 'documento' => 'F001-00000123'], [
            ['cuenta' => $cfg->cta_por_cobrar, 'debe' => 118, 'anexo_doc' => '20100070970', 'documento' => 'F001-00000123'],
            ['cuenta' => $cfg->cta_igv, 'haber' => 18],
            ['cuenta' => $cfg->cta_ventas, 'haber' => 100],
        ]);

        $archivos = Ple::archivos($ruc, '202610');

        $this->assertSame(["LE{$ruc}20261000050100001111.txt", "LE{$ruc}20261000050300001111.txt", "LE{$ruc}20261000060100001111.txt"], array_keys($archivos));
        $diario = array_map(fn ($l) => explode('|', $l), array_filter(explode("\r\n", $archivos["LE{$ruc}20261000050100001111.txt"])));
        $this->assertCount(3, $diario);
        $this->assertSame(['20261000', '05000001', 'M1', $cfg->cta_por_cobrar, '', '', 'PEN', '6', '20100070970', '01', 'F001', '123', '15/10/2026', '', '15/10/2026',
            'VENTA FACTURA', '', '118.00', '0.00', '', '1', ''], $diario[0], 'La barra "|" de la glosa no rompe el archivo.');
        $this->assertSame(['M2', 'M3'], [$diario[1][2], $diario[2][2]]);
        // El mayor va ordenado por cuenta
        $mayor = array_map(fn ($l) => explode('|', $l)[3], array_filter(explode("\r\n", $archivos["LE{$ruc}20261000060100001111.txt"])));
        $ordenadas = $mayor;
        sort($ordenadas, SORT_STRING);
        $this->assertSame($ordenadas, $mayor);

        $this->get(route('contabilidad.ple', ['periodo' => '202610']))->assertOk()->assertDownload("PLE_diario_mayor_{$ruc}_202610.zip");
        // Un mes sin movimientos: el archivo va vacío y su nombre lo dice (sin operaciones)
        $this->assertArrayHasKey("LE{$ruc}20261100050100000011.txt", Ple::archivos($ruc, '202611'));
    }
}

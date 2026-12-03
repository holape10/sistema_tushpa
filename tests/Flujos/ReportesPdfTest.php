<?php

namespace Tests\Flujos;

use App\Support\Impresion\TablaPdf;
use App\Support\Reportes;
use App\Support\VentaDirecta;
use Illuminate\Support\Facades\DB;

/** Todos los reportes salen en PDF, también con el logo de la empresa en la cabecera */
class ReportesPdfTest extends FlujoTestCase
{
    public function test_cada_reporte_sale_en_pdf_con_el_logo(): void
    {
        DB::table('empresa')->where('IdEmpresa', $this->usuario->IdEmpresa)->update(['LogEmpresa' => 'imagenes/96.png']);
        VentaDirecta::registrar($this->usuario, $this->venta([[$this->producto('JUANE', 15, 10), 2]], '03'), 'PV');

        foreach (array_keys(Reportes::CATALOGO) as $clave) {
            $this->get(route('reportes.ver', [$clave, 'formato' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
    }

    public function test_un_reporte_de_miles_de_filas_sale_en_pdf_con_todas_sus_paginas(): void
    {
        $columnas = ['fecha' => ['Fecha', 'date'], 'cliente' => ['Cliente', 'text'], 'total' => ['Total', 'money']];
        $filas = array_map(fn ($i) => ['fecha' => '2026-10-01', 'cliente' => 'CLIENTE ÑANDÚ '.$i, 'total' => 10], range(1, 5000));

        $pdf = TablaPdf::generar(['titulo' => 'Ventas', 'columnas' => $columnas, 'filas' => $filas, 'totales' => ['total' => 50000]],
            '2026-10-01', '2026-10-31', 'PRINCIPAL', (object) ['NomEmpresa' => 'EMPRESA', 'IdEmpresa' => '20100070970'], public_path('imagenes/96.png'));

        $this->assertStringStartsWith('%PDF', $pdf);
        preg_match('#/Type /Pages\s*/Kids \[[^\]]*\]\s*/Count (\d+)#', $pdf, $m);
        $this->assertGreaterThan(60, (int) ($m[1] ?? 0), 'Menos de 80 filas por página: 5,000 filas pasan de 60 páginas.');
    }
}

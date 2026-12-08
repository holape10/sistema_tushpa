<?php

namespace App\Support\Contabilidad;

use App\Models\Empresa;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;

/**
 * Los comprobantes del SIRE con detalle en PDF (A4), armados con lo que dice su XML: uno suelto o todos los del mes en
 * un solo PDF (cada uno en su hoja), para archivarlos o mandarlos al cliente sin abrirlos uno por uno.
 */
class SirePdf
{
    /** Hasta cuántos comprobantes entran en el PDF del mes: Dompdf arma todo en memoria (600 usaron 700 MB y 4.5 minutos, al borde de los 5 que tiene) */
    public const MAXIMO = 400;

    /**
     * El PDF de esos comprobantes, en el orden dado ($libro: compras o ventas; solo los de la empresa).
     *
     * @param  list<int>  $ids  ids de compras_xml o de ventas_xml
     */
    public static function generar(string $libro, string $ruc, array $ids, string $titulo): string
    {
        $compras = $libro === 'compras';
        [$tabla, $tablaLineas, $llave] = $compras ? ['compras_xml', 'compras_xml_lineas', 'compra_xml_id'] : ['ventas_xml', 'ventas_xml_lineas', 'venta_xml_id'];
        $xmls = DB::table($tabla)->where('IdEmpresa', $ruc)->whereIn('id', $ids ?: [0])->get()->keyBy('id');
        $lineas = DB::table($tablaLineas)->whereIn($llave, $xmls->keys()->all() ?: [0])->orderBy('orden')->get()->groupBy($llave);
        $empresa = Empresa::find($ruc);

        $docs = [];
        foreach ($ids as $id) {
            if (! ($x = $xmls[$id] ?? null)) {
                continue;
            }
            $doc = ['x' => $x, 'lineas' => ($lineas[$x->id] ?? collect())->values(), 'numero' => $x->serie.'-'.str_pad($x->numero, 8, '0', STR_PAD_LEFT)];
            $docs[] = $doc + ($compras ? ['comprador' => $empresa] : [
                'emisor' => ['ruc' => $ruc, 'nombre' => (string) ($empresa->NomEmpresa ?? ''), 'nota' => 'Comprobante emitido'],
                'receptor' => ['doc' => (string) $x->doc_cliente, 'nombre' => (string) $x->razon_cliente, 'direccion' => ''],
            ]);
        }

        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isRemoteEnabled', false);
        $opciones->setChroot(public_path());
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml(view('empresas.sire.compra_pdf', ['docs' => $docs, 'titulo' => $titulo])->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }

    /**
     * Un ZIP con un PDF por comprobante (para archivarlos o mandarlos uno por uno). Devuelve la ruta del archivo temporal.
     *
     * @param  list<int>  $ids  ids de compras_xml o de ventas_xml
     */
    public static function zip(string $libro, string $ruc, array $ids): string
    {
        $xmls = DB::table($libro === 'compras' ? 'compras_xml' : 'ventas_xml')->where('IdEmpresa', $ruc)->whereIn('id', $ids ?: [0])->get()->keyBy('id');
        $ruta = tempnam(sys_get_temp_dir(), 'pdfs');
        $zip = new \ZipArchive;
        $zip->open($ruta, \ZipArchive::OVERWRITE);
        $usados = [];
        foreach ($ids as $id) {
            if (! ($x = $xmls[$id] ?? null)) {
                continue;
            }
            $numero = $x->serie.'-'.str_pad($x->numero, 8, '0', STR_PAD_LEFT);
            $nombre = self::nombre($libro === 'compras' ? $x->ruc_emisor.' '.$numero.' '.$x->razon_emisor : $numero.' '.$x->razon_cliente);
            // Dos comprobantes con el mismo nombre (mismo número de dos proveedores sin razón social): no se pisan
            $base = $nombre;
            for ($n = 2; isset($usados[$nombre]); $n++) {
                $nombre = substr($base, 0, -4)." ({$n}).pdf";
            }
            $usados[$nombre] = true;
            $zip->addFromString($nombre, self::generar($libro, $ruc, [$x->id], $numero));
        }
        $zip->close();

        return $ruta;
    }

    /** Nombre del archivo sin caracteres raros */
    public static function nombre(string $texto): string
    {
        return mb_substr(trim(preg_replace('/[^A-Za-z0-9 &.-]/', '', $texto)), 0, 90).'.pdf';
    }
}

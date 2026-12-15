{{--
    Firmas del Comprador y del Vendedor al pie del comprobante A4 (PDF y vista del navegador), si la sucursal las activó
    (a4_firmas). El espacio de arriba es para firmar; no se corta entre dos hojas. Solo tablas: Dompdf las dibuja bien.
--}}
@if (! empty($negocio->a4_firmas))
    <table style="width:100%; border-collapse:collapse; margin-top:55px; page-break-inside:avoid; font-size:9.5px">
        <tr>
            <td style="width:10%"></td>
            <td style="width:30%; border-top:1px solid #000; padding-top:3px; text-align:center">Comprador</td>
            <td style="width:20%"></td>
            <td style="width:30%; border-top:1px solid #000; padding-top:3px; text-align:center">Vendedor</td>
            <td style="width:10%"></td>
        </tr>
    </table>
@endif

{{--
    Comprobantes de compra o venta en PDF (Dompdf), armados con lo que dice su XML: uno solo o todos los del mes,
    cada uno en su hoja (compra_pdf_hoja). Variables: $titulo y $docs (cada uno con x, lineas, numero y, o comprador
    para una compra, o emisor y receptor para una venta)
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $titulo }}</title>
    <style>
        @page { margin: 12mm 11mm; } body { margin: 0; }
        .a4 { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 9px; }
        .a4 table { width: 100%; border-collapse: collapse; }
        .a4 .r { text-align: right; } .a4 .c { text-align: center; }
        .a4 .cab { background: #eef0f3; border-bottom: 3px solid #007bff; }
        .a4 .cab td { vertical-align: middle; padding: 10px; }
        .a4 .empresa { font-size: 15px; font-weight: bold; color: #2c3e50; }
        .a4 .info { font-size: 8.5px; color: #4b5563; line-height: 1.45; margin-top: 4px; }
        .a4 .numeracion { background: #fff; border: 2px solid #007bff; border-radius: 12px; text-align: center; padding: 10px 8px; }
        .a4 .numeracion .ruc { font-size: 11px; font-weight: bold; color: #495057; }
        .a4 .numeracion .tipo { background: #007bff; color: #fff; font-size: 11px; font-weight: bold; border-radius: 6px; padding: 8px 4px; margin: 7px 0; }
        .a4 .numeracion .num { font-size: 13px; font-weight: bold; color: #007bff; }
        .a4 .cliente { background: #f8f9fa; border-left: 4px solid #007bff; padding: 9px 12px; margin-top: 12px; line-height: 1.6; }
        .a4 .lbl { font-weight: bold; color: #2c3e50; }
        .a4 .caja { border: 2px solid #8f969e; border-radius: 10px; padding: 8px; margin-top: 10px; }
        .a4 .caja th { background: #6c757d; color: #fff; font-size: 8.5px; padding: 7px 6px; }
        .a4 .caja td { text-align: center; padding: 7px 6px; font-size: 8.5px; }
        .a4 .det { margin-top: 12px; border: 2px solid #8f969e; }
        .a4 .det th { background: #495057; color: #fff; font-size: 9.5px; padding: 9px 6px; text-align: center; }
        .a4 .det td { padding: 8px 6px; font-size: 8.5px; border-right: 1px solid #aeb5bd; border-bottom: 1px solid #aeb5bd; }
        .a4 .det tr.par td { background: #f8f9fa; }
        .a4 .tot { margin-top: 14px; border: 2px solid #8f969e; }
        .a4 .letras { background: #f8f9fa; border-left: 4px solid #007bff; border-radius: 6px; padding: 7px; font-size: 8px; margin-bottom: 8px; }
        .a4 .tot td.tt { background: #f1f3f5; padding: 6px 4px; font-size: 9px; border-bottom: 1px solid #aeb5bd; vertical-align: middle; }
        .a4 .tot tr.final td.tt { border-bottom: 2px solid #007bff; font-weight: bold; color: #007bff; font-size: 10.5px; }
        .a4 .representacion { background: #6c757d; color: #fff; font-weight: bold; font-size: 8px; border-radius: 6px; padding: 7px; text-align: center; }
        .a4 .pie { background: #f1f3f5; border-radius: 6px; padding: 10px; text-align: center; font-size: 7.5px; color: #4b5563; margin-top: 14px; }
    </style>
</head>
<body>
@foreach ($docs as $doc)
    @if (! $loop->first)<div style="page-break-before: always"></div>@endif
    @include('empresas.sire.compra_pdf_hoja', $doc)
@endforeach
</body>
</html>

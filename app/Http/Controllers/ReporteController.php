<?php

namespace App\Http\Controllers;

use App\Support\Bitacora;
use App\Support\Contabilidad\RegistrosSunat;
use App\Support\CostosFaltantes;
use App\Support\Excel;
use App\Support\Impresion\Impresion;
use App\Support\Impresion\TablaPdf;
use App\Support\Reportes;
use App\Support\SucursalesVisibles;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReporteController extends Controller
{
    /** Administrador y caja ven todos; el contador, solo los reportes que tiene en su menú (ej. Reporte: SUNAT) */
    private function autorizar(?string $clave = null): void
    {
        $user = Auth::user();
        abort_unless($user->esAdminOCaja() || ($clave !== null && $user->contadorCon('/reportes/'.$clave)), 403, 'No tienes acceso a este reporte.');
    }

    /** Catálogo de reportes de un grupo (Ventas o Compras) */
    public function index(Request $request)
    {
        $this->autorizar();
        $grupo = $request->get('grupo');
        $reportes = collect(Reportes::CATALOGO)->filter(fn ($r) => ! $grupo || $r[1] === $grupo);

        return view('empresas.reportes.index', compact('reportes', 'grupo'));
    }

    public function ver(Request $request, string $clave)
    {
        $this->autorizar($clave);
        abort_unless(isset(Reportes::CATALOGO[$clave]), 404);
        if (isset(RegistrosSunat::CLAVES[$clave])) {
            return $this->registroSunat($request, $clave);
        }
        // El cajero (y todo el que no es administrador) solo ve su sucursal; el administrador, cualquiera o todas juntas
        $user = Auth::user();
        $sucursales = SucursalesVisibles::de($user);
        $sucursal = SucursalesVisibles::elegida($request, $user, $clave !== 'consumo-insumos');
        $ids = SucursalesVisibles::ids($user, $sucursal);

        $desde = Carbon::parse($request->get('desde', now()->startOfMonth()->toDateString()))->toDateString();
        $hasta = Carbon::parse($request->get('hasta', now()->toDateString()))->toDateString();
        if ($hasta < $desde) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        $filtros = ['sucursal' => $sucursal, 'sucursales' => $ids, 'desde' => $desde, 'hasta' => $hasta]
            + $request->only(['tipo', 'estado', 'agrupar', 'categoria', 'orden', 'limite', 'vendedor', 'medio', 'cliente', 'producto', 'motorizado', 'estado_sunat', 'jornada', 'por_dia', 'vista', 'fecha_por']);
        $r = Reportes::generar($clave, $filtros);
        $nombreSucursal = SucursalesVisibles::nombre($user, $sucursal);
        $archivo = "reporte_{$clave}_{$desde}_{$hasta}";

        if ($request->get('formato') === 'excel') {
            return $this->excel($r, $archivo, $desde, $hasta, $nombreSucursal);
        }
        if ($request->get('formato') === 'pdf') {
            return $this->pdf($r, $archivo, $desde, $hasta, $nombreSucursal);
        }

        return view('empresas.reportes.ver', $r + [
            // Rentabilidad: ventas sin costo (importadas del sistema antiguo) que el administrador puede completar
            'faltantes' => $clave === 'rentabilidad' && $user->esAdmin() ? CostosFaltantes::contar($ids) : null,
            'clave' => $clave, 'filtros' => collect($filtros)->except('sucursales')->all(), 'permiteTodas' => $user->esAdmin() && $clave !== 'consumo-insumos', 'sucursales' => $sucursales, 'otros' => collect(Reportes::CATALOGO)->where(1, $r['grupo']),
            'categorias' => DB::table('categorias')->whereIn('id_empresa_negocio', $ids)->orderBy('cat_nom')->get(['cat_id', 'cat_nom']),
            'tipos' => ['sunat' => 'Solo SUNAT (sin notas de venta)', '01' => 'Factura', '03' => 'Boleta', '13' => 'Nota de venta', '07' => 'Nota de crédito', '08' => 'Nota de débito'],
            'vendedores' => DB::table('users')->where('IdEmpresa', Auth::user()->IdEmpresa)->orderBy('apeusu')->get(['IdUsuario', 'apeusu', 'name', 'estusu']),
            'medios' => DB::table('medios_pagos')->whereIn('id_empresa_negocio', $ids)->orderBy('nom_med_pag')->get(['id_med_pag', 'nom_med_pag']),
            'motorizados' => Schema::hasTable('motorizados')
                ? DB::table('motorizados')->whereIn('id_empresa_negocio', $ids)->orderBy('nombre')->get(['mot_id', 'nombre']) : collect(),
        ]);
    }

    /** Valor tal como se muestra (fechas en d/m/Y, porcentajes) */
    public static function texto($valor, string $tipo): string
    {
        return match ($tipo) {
            'date' => $valor ? Carbon::parse($valor)->format('d/m/Y') : '',
            'datetime' => $valor ? Carbon::parse($valor)->format('d/m/Y H:i') : '',
            'money' => number_format((float) $valor, 2),
            'num' => rtrim(rtrim(number_format((float) $valor, 2), '0'), '.'),
            'pct' => number_format((float) $valor, 1).' %',
            default => (string) $valor,
        };
    }

    private function excel(array $r, string $archivo, string $desde, string $hasta, string $sucursal)
    {
        $cols = $r['columnas'];
        $filas = array_map(function ($f) use ($cols) {
            // Cabecera de un grupo (el comprobante): su texto en la primera columna y su total en la última
            if (isset($f['_grupo'])) {
                return array_merge([$f['_grupo']], array_fill(0, count($cols) - 2, ''), [isset($f['_grupo_total']) ? round((float) $f['_grupo_total'], 2) : '']);
            }
            $out = [];
            foreach ($cols as $k => [$t, $tipo]) {
                $v = $f[$k] ?? '';
                $out[] = in_array($tipo, ['money', 'num'], true) ? round((float) $v, 2)
                    : ($tipo === 'pct' ? round((float) $v, 2) : self::texto($v, $tipo));
            }

            return $out;
        }, $r['filas']);
        // Fila de totales
        $tot = [];
        foreach (array_keys($cols) as $i => $k) {
            $tot[] = $i === 0 ? 'TOTALES' : (isset($r['totales'][$k]) ? (float) $r['totales'][$k] : '');
        }
        $filas[] = $tot;
        $titulos = [[$r['titulo'].' · '.$sucursal.' · del '.Carbon::parse($desde)->format('d/m/Y').' al '.Carbon::parse($hasta)->format('d/m/Y')],
            array_map(fn ($c) => $c[0].($c[1] === 'pct' ? ' (%)' : ''), array_values($cols))];
        $ruta = (new Excel)->hoja(mb_substr($r['titulo'], 0, 31), $titulos, $filas)->guardar();

        return response()->download($ruta, "$archivo.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Más filas que esto ya no es para leer en PDF (para eso está el Excel) */
    public const MAX_FILAS_PDF = 50000;

    /** Desde aquí el PDF se escribe directo (TablaPdf): el de HTML tarda minutos y se acaba la memoria */
    public const FILAS_PDF_HTML = 1000;

    private function pdf(array $r, string $archivo, string $desde, string $hasta, string $sucursal)
    {
        if (count($r['filas']) > self::MAX_FILAS_PDF) {
            return back()->with('error', 'Son '.number_format(count($r['filas'])).' filas: demasiadas para un PDF. Descárgalo en Excel o elige menos días.');
        }
        $empresa = DB::table('empresa')->where('IdEmpresa', Auth::user()->IdEmpresa)->first();
        if (count($r['filas']) > self::FILAS_PDF_HTML) {
            @set_time_limit(300);
            $contenido = TablaPdf::generar($r, $desde, $hasta, $sucursal, $empresa, Impresion::logoReporteArchivo());

            return response($contenido, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$archivo.pdf\""]);
        }
        $html = view('empresas.reportes.pdf', $r + ['desde' => $desde, 'hasta' => $hasta, 'sucursal' => $sucursal, 'empresa' => $empresa])->render();
        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isRemoteEnabled', false);
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml($html, 'UTF-8');
        // Muchas columnas → horizontal
        $pdf->setPaper('A4', count($r['columnas']) > 6 ? 'landscape' : 'portrait');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$archivo.pdf\""]);
    }

    /**
     * Registro de Ventas (14.1) o de Compras (8.1) del mes con el formato de SUNAT. El administrador y el contador ven el de
     * toda la empresa (el registro es por RUC); el cajero, solo el de su sucursal.
     */
    private function registroSunat(Request $request, string $clave)
    {
        $user = Auth::user();
        $tipo = RegistrosSunat::CLAVES[$clave];
        $mes = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->get('mes')) ? $request->get('mes') : now()->format('Y-m');
        $sucursales = $user->esAdmin() || $user->contadorCon('/reportes/'.$clave) ? null
            : SucursalesVisibles::ids($user, SucursalesVisibles::elegida($request, $user, false));
        $r = RegistrosSunat::generar($tipo, (string) $user->IdEmpresa, $mes, $sucursales);
        $empresa = DB::table('empresa')->where('IdEmpresa', $user->IdEmpresa)->first();
        $archivo = 'registro_'.$tipo.'_'.str_replace('-', '', $mes);

        if ($request->get('formato') === 'excel') {
            return $this->registroExcel($r, $empresa, $archivo);
        }
        if ($request->get('formato') === 'pdf') {
            return $this->registroPdf($r, $empresa, $archivo, $mes);
        }

        return view('empresas.reportes.registro_sunat', $r + ['clave' => $clave, 'mes' => $mes, 'empresa' => $empresa,
            'otros' => collect(Reportes::CATALOGO)->where(1, Reportes::CATALOGO[$clave][1])]);
    }

    /** Excel con las líneas del formato arriba, la cabecera en dos filas, los subtotales y el total */
    private function registroExcel(array $r, ?object $empresa, string $archivo)
    {
        $columnas = $r['columnas'];
        $claves = array_keys($columnas);
        $grupos = [];
        $previo = null;
        foreach ($columnas as [$grupo]) {
            $grupos[] = $grupo !== '' && $grupo !== $previo ? $grupo : '';
            $previo = $grupo;
        }
        $titulos = [[$r['formato']], ['PERIODO: '.$r['periodo']], ['RUC: '.($empresa->IdEmpresa ?? '')],
            ['APELLIDOS Y NOMBRES, DENOMINACIÓN O RAZÓN SOCIAL: '.($empresa->NomEmpresa ?? '')], $grupos, array_map(fn ($c) => $c[1], array_values($columnas))];
        $total = function (string $texto, array $totales) use ($claves) {
            return array_map(fn ($k) => $k === 'nombre' ? $texto : (isset($totales[$k]) ? $totales[$k] : ''), $claves);
        };
        $filas = [];
        foreach ($r['bloques'] as $bloque) {
            foreach ($bloque['filas'] as $f) {
                $filas[] = array_map(fn ($k) => $columnas[$k][2] ? ($f[$k] ?? '') : (string) ($f[$k] ?? ''), $claves);
            }
            if ($bloque['titulo'] !== '') {
                $filas[] = $total($bloque['titulo'], $bloque['totales']);
            }
        }
        if (! $r['registros']) {
            $filas[] = $total('S I N   O P E R A C I O N E S', []);
        }
        $filas[] = $total($r['etiqueta_total'], $r['totales']);
        $ruta = (new Excel)->hoja(['ventas' => 'Registro de Ventas', 'compras' => 'Registro de Compras', 'no_domiciliados' => 'No Domiciliados'][$r['tipo']], $titulos, $filas)->guardar();

        return response()->download($ruta, "$archivo.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    private function registroPdf(array $r, ?object $empresa, string $archivo, string $mes)
    {
        // Muchas filas: se escribe directo sobre el lienzo (Dompdf con HTML se queda sin memoria)
        if ($r['registros'] > self::FILAS_PDF_HTML) {
            @set_time_limit(300);
            $filas = [];
            foreach ($r['bloques'] as $bloque) {
                array_push($filas, ...$bloque['filas']);
            }
            $plano = ['titulo' => $r['formato'], 'filas' => $filas, 'totales' => $r['totales'],
                'columnas' => array_map(fn ($c) => [trim($c[1]), $c[2] ? 'money' : 'text'], $r['columnas'])];
            $inicio = Carbon::parse($mes.'-01');
            $contenido = TablaPdf::generar($plano, $inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString(), 'Periodo '.$r['periodo'], $empresa, null);

            return response($contenido, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$archivo.pdf\""]);
        }
        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isRemoteEnabled', false);
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml(view('empresas.reportes.registro_sunat_pdf', $r + ['empresa' => $empresa])->render(), 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$archivo.pdf\""]);
    }

    /** Rentabilidad: las ventas sin costo toman el costo actual de su producto (solo el administrador) */
    public function completarCostos(Request $request): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user->esAdmin(), 403, 'Solo el administrador completa los costos.');
        $ids = SucursalesVisibles::ids($user, SucursalesVisibles::elegida($request, $user, true));
        $n = CostosFaltantes::completar($ids);
        Bitacora::registrar('reportes.costos', "Completó el costo de {$n} línea(s) de venta sin costo con el costo actual de cada producto");

        return back()->with('success', "Listo: {$n} línea(s) de venta ya tienen costo (el actual de cada producto). La rentabilidad ya es real.");
    }
}

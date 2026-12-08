<?php

namespace App\Http\Controllers;

use App\Support\Concar;
use App\Support\Contabilidad\SireARegistro;
use App\Support\Contabilidad\SireAsientos;
use App\Support\Contabilidad\SireAuditoria;
use App\Support\Contabilidad\SireDbf;
use App\Support\Contabilidad\SireManuales;
use App\Support\Excel;
use App\Support\Impresion\Impresion;
use App\Support\Impresion\TablaPdf;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SIRE → sistema contable en FoxPro: el contador revisa la propuesta de ventas y compras (cuentas, montos y cuáles no
 * se llevan), lo guarda y descarga tienfact.dbf (ventas) y almaingr.dbf (compras).
 */
class SireDbfController extends Controller
{
    private function autorizar(): string
    {
        abort_unless(Auth::user()->esAdmin() || Auth::user()->contadorCon('/sire/ventas', '/sire/compras'), 403, 'Solo el Administrador o el contador pueden usar el SIRE.');

        return Auth::user()->IdEmpresa;
    }

    private function periodo(Request $request): string
    {
        return preg_match('/^\d{6}$/', (string) $request->input('periodo')) ? $request->input('periodo') : now()->subMonth()->format('Ym');
    }

    private function libro(Request $request): string
    {
        return $request->input('libro') === 'ventas' ? 'ventas' : 'compras';
    }

    public function index(Request $request): View
    {
        $ruc = $this->autorizar();
        $libro = $this->libro($request);
        $periodo = $this->periodo($request);
        $datos = SireDbf::delPeriodo($ruc, $libro, $periodo);

        return view('empresas.sire.dbf', $datos + [
            'libro' => $libro, 'periodo' => $periodo, 'totales' => SireDbf::totales($libro, $datos['comprobantes']), 'cfg' => Concar::config($ruc),
            'auditoria' => SireAuditoria::calcular($libro, $datos['comprobantes']),
        ]);
    }

    /** Busca el comprobante en la propuesta (así no se guarda nada que no esté en ella) */
    private function comprobante(string $ruc, string $libro, string $periodo, string $clave): array
    {
        $c = collect(SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'])->firstWhere('clave', $clave);
        abort_unless($c, 404, 'Ese comprobante no está en la propuesta del periodo.');

        return $c;
    }

    /** Guarda lo que se cambió de un comprobante: si se lleva, sus cuentas o sus montos */
    public function guardar(Request $request): JsonResponse
    {
        $ruc = $this->autorizar();
        $cuenta = ['nullable', 'string', 'max:12', 'regex:/^[0-9A-Za-z]*$/'];
        $d = $request->validate([
            'libro' => ['required', Rule::in(array_keys(SireDbf::LIBROS))], 'periodo' => 'required|digits:6', 'clave' => 'required|string|max:40',
            'excluido' => 'sometimes|boolean', 'ctacargo' => $cuenta, 'ctaabono' => $cuenta, 'ctacance' => $cuenta,
            'fpago' => ['nullable', Rule::in(array_keys(SireDbf::FORMAS_PAGO))], 'ncheque' => 'nullable|string|max:15',
            'mpago' => ['nullable', Rule::in(array_keys(SireDbf::MEDIOS_PAGO))], 'fepago' => 'nullable|date_format:Y-m-d|after_or_equal:2000-01-01|before_or_equal:2099-12-31', 'ccosto' => 'nullable|string|max:6|regex:/^[0-9A-Za-z]*$/',
            'montos' => 'sometimes|nullable|array', 'montos.*' => 'nullable|numeric|between:-99999999,99999999',
        ], ['regex' => 'La cuenta va solo con números (sin puntos ni espacios).']);
        $c = $this->comprobante($ruc, $d['libro'], $d['periodo'], $d['clave']);

        $cambios = array_intersect_key($d, array_flip(['excluido', 'ctacargo', 'ctaabono', 'ctacance', 'mpago', 'fepago', 'ccosto', 'fpago', 'ncheque']));
        if (array_key_exists('ncheque', $cambios)) {
            $cambios['ncheque'] = mb_strtoupper(trim((string) $cambios['ncheque']));
        }
        // El medio de pago trae su cuenta: la cuenta de cancelación se pone sola (si el medio la tiene)
        if (! empty($d['mpago']) && ! array_key_exists('ctacance', $d) && ($cuentaMedio = SireDbf::mediosPago($ruc)[$d['mpago']]['cuenta'] ?? null)) {
            $cambios['ctacance'] = $cuentaMedio;
        } elseif (array_key_exists('mpago', $d) && ! array_key_exists('ctacance', $d) && in_array($d['mpago'] ?: '08', SireDbf::EFECTIVO, true)) {
            // De vuelta a efectivo (sin cuenta propia para el 08): la de caja, no la del banco que tenía
            $cambios['ctacance'] = null;
        }
        if ($request->has('montos')) {
            $cambios['montos'] = $d['montos'] ? $this->montos($d['libro'], $d['montos']) : null;
        }
        SireDbf::guardar($ruc, $d['libro'], $d['periodo'], $d['clave'], $c['ruc'], $cambios);
        $c = $this->comprobante($ruc, $d['libro'], $d['periodo'], $d['clave']);

        return response()->json(['ok' => true, 'diferencia' => $c['diferencia'], 'alerta' => $c['alerta'] ?? null, 'montos' => $c['montos'], 'editado' => $c['editado'],
            'de_soles' => $c['de_soles'] ?? null, 'xml_dif' => $c['xml_dif'] ?? null,
            'ctacance' => $c['ctacance'] ?? null, 'mpago' => $c['mpago'] ?? null, 'fepago' => $c['fepago'] ?? null,
            'fpago' => $c['fpago'] ?? '01', 'ncheque' => $c['ncheque'] ?? null,
            'asiento' => SireAsientos::paraPantalla($ruc, $d['libro'], $c),
            'totales' => SireDbf::totales($d['libro'], SireDbf::delPeriodo($ruc, $d['libro'], $d['periodo'])['comprobantes'])]);
    }

    /**
     * Los montos que escribió el contador. En compras, la base y el IGV de cada destino (IGV_1 gravadas, IGV_2 mixtas,
     * IGV_3 no gravadas) y el ISC dentro de "otros".
     *
     * @return array<string, float>
     */
    private function montos(string $libro, array $m): array
    {
        $claves = $libro === 'ventas'
            ? ['exporta', 'gravada', 'igv', 'exonerada', 'inafecta', 'isc', 'icbper', 'otros', 'total']
            : SireDbf::MONTOS_COMPRA;

        return collect($claves)->mapWithKeys(fn ($k) => [$k => round((float) ($m[$k] ?? 0), 2)])->all();
    }

    /** Las mismas cuentas a todos los comprobantes del periodo que se llevan (por ejemplo, todas las ventas 1212 / 70001) */
    public function aplicar(Request $request): RedirectResponse
    {
        $ruc = $this->autorizar();
        $cuenta = ['nullable', 'string', 'max:12', 'regex:/^[0-9A-Za-z]*$/'];
        $d = $request->validate(['libro' => ['required', Rule::in(array_keys(SireDbf::LIBROS))], 'periodo' => 'required|digits:6',
            'ctacargo' => $cuenta, 'ctaabono' => $cuenta, 'ctacance' => $cuenta, 'mpago' => ['nullable', Rule::in(array_keys(SireDbf::MEDIOS_PAGO))],
            'fpago' => ['nullable', Rule::in(array_keys(SireDbf::FORMAS_PAGO))]],
            ['regex' => 'La cuenta va solo con números (sin puntos ni espacios).']);
        $cambios = array_filter(array_intersect_key($d, array_flip(['ctacargo', 'ctaabono', 'ctacance', 'mpago', 'fpago'])), fn ($v) => trim((string) $v) !== '');
        // El medio de pago trae su cuenta de cancelación (si no se escribió otra)
        if (! empty($cambios['mpago']) && empty($cambios['ctacance']) && ($cuentaMedio = SireDbf::mediosPago($ruc)[$cambios['mpago']]['cuenta'] ?? null)) {
            $cambios['ctacance'] = $cuentaMedio;
        }
        if (! $cambios) {
            return back()->with('error', 'Elige la forma de pago o escribe la cuenta de cargo, la de abono, la de cancelación o el medio de pago.');
        }
        $n = 0;
        foreach (SireDbf::delPeriodo($ruc, $d['libro'], $d['periodo'])['comprobantes'] as $c) {
            if (! $c['excluido']) {
                SireDbf::guardar($ruc, $d['libro'], $d['periodo'], $c['clave'], $c['ruc'], $cambios);
                $n++;
            }
        }

        return back()->with('success', "Cuentas puestas a {$n} comprobante(s).");
    }

    /** ¿Puede pasar el SIRE al Registro de Ventas / Compras de Contabilidad? */
    public static function puedeRegistrar(string $libro): bool
    {
        return Auth::user()->esAdmin() || Auth::user()->tieneModulo('/contabilidad/registro/'.$libro);
    }

    /** Pasa lo revisado al Registro de Ventas o Compras de Contabilidad (con su asiento), sin digitar de nuevo */
    public function registrar(Request $request, string $libro): RedirectResponse
    {
        $ruc = $this->autorizar();
        abort_unless(isset(SireDbf::LIBROS[$libro]), 404);
        abort_unless(self::puedeRegistrar($libro), 403, 'No tienes acceso al registro contable.');
        $periodo = $this->periodo($request);
        $comprobantes = SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'];
        $totales = SireDbf::totales($libro, $comprobantes);
        if (! $totales['registros']) {
            return back()->with('error', 'No hay comprobantes para pasar al registro en ese periodo.');
        }
        if ($totales['descuadrados']) {
            return back()->with('error', "Hay {$totales['descuadrados']} comprobante(s) que no cuadran o tienen el IGV en otra casilla: corrígelos o no los lleves antes de pasarlos al registro.");
        }
        set_time_limit(300);
        $r = SireARegistro::importar($ruc, $libro, $periodo, $comprobantes);

        $partes = ["✔ {$r['nuevos']} comprobante(s) pasados al Registro de ".($libro === 'ventas' ? 'Ventas' : 'Compras').' con su asiento'];
        if ($r['repetidos']) {
            $partes[] = "{$r['repetidos']} ya estaban registrados";
        }
        if ($r['cuentaDefecto']) {
            $partes[] = "{$r['cuentaDefecto']} con la cuenta por defecto (su cuenta no está en el plan contable)";
        }
        $mensaje = implode(' · ', $partes).'.';

        return $r['errores']
            ? back()->with('error', $mensaje.' No se pudieron pasar: '.implode(' | ', array_slice($r['errores'], 0, 5)))
            : back()->with('success', $mensaje);
    }

    /** Lo mismo que va al .dbf, en Excel: un comprobante por fila con sus montos y cuentas, y los totales al final */
    public function excel(Request $request, string $libro)
    {
        $ruc = $this->autorizar();
        abort_unless(isset(SireDbf::LIBROS[$libro]), 404);
        $periodo = $this->periodo($request);
        $comprobantes = array_values(array_filter(SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'], fn ($c) => ! $c['excluido']));
        if (! $comprobantes) {
            return back()->with('error', 'No hay comprobantes para descargar en ese periodo.');
        }
        $montos = $libro === 'compras'
            ? ['base_dg' => 'B.I. gravadas', 'igv_dg' => 'IGV 1', 'base_dgng' => 'B.I. gravadas y no grav.', 'igv_dgng' => 'IGV 2',
                'base_dng' => 'B.I. no gravadas', 'igv_dng' => 'IGV 3', 'no_gravado' => 'Valor no gravado', 'isc' => 'ISC', 'otros' => 'Otros tributos', 'total' => 'Total']
            : ['exporta' => 'Exportación', 'gravada' => 'Gravada', 'igv' => 'IGV', 'exonerada' => 'Exonerada', 'inafecta' => 'Inafecta',
                'isc' => 'ISC', 'icbper' => 'ICBPER', 'otros' => 'Otros tributos', 'total' => 'Total'];
        $cabecera = array_merge(['Fecha', 'Tipo', 'Serie', 'Número', $libro === 'compras' ? 'RUC proveedor' : 'Doc. cliente', $libro === 'compras' ? 'Proveedor' : 'Cliente'],
            array_values($montos), ['Moneda', 'T.C.', 'Cta. cargo', 'Cta. abono', 'Cta. cancelación', 'Medio de pago', 'Fecha de pago', 'Doc. que modifica']);
        $filas = [];
        foreach ($comprobantes as $c) {
            $filas[] = array_merge([$c['fecha'] ? date('d/m/Y', strtotime($c['fecha'])) : '', $c['tipo'], $c['serie'], $c['numero'], $c['ruc'], $c['nombre']],
                array_map(fn ($k) => (float) ($c['montos'][$k] ?? 0), array_keys($montos)),
                [$c['moneda'], $c['tc'], (string) $c['ctacargo'], (string) $c['ctaabono'], (string) ($c['ctacance'] ?? ''), (string) ($c['mpago'] ?? ''), ! empty($c['fepago']) ? date('d/m/Y', strtotime($c['fepago'])) : '',
                    $c['ref'] ? $c['ref']['serie'].'-'.$c['ref']['numero'] : '']);
        }
        $filas[] = array_merge(['TOTAL', '', '', '', '', count($comprobantes).' comprobante(s)'],
            array_map(fn ($k) => round(array_sum(array_map(fn ($c) => (float) ($c['montos'][$k] ?? 0), $comprobantes)), 2), array_keys($montos)), ['', '', '', '', '', '', '', '']);
        $tabla = $libro === 'ventas' ? 'tienfact' : 'almaingr';
        $ruta = (new Excel)->hoja(ucfirst($libro).' '.$periodo, $cabecera, $filas, range(6, 5 + count($montos)))->guardar();

        return response()->download($ruta, "{$tabla}_{$ruc}_{$periodo}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** La cuenta contable de un medio de pago (al elegir ese medio en una compra, la cuenta de cancelación se pone sola) */
    public function medioPago(Request $request): JsonResponse
    {
        $ruc = $this->autorizar();
        $d = $request->validate(['codigo' => ['required', Rule::in(array_keys(SireDbf::MEDIOS_PAGO))],
            'cuenta' => ['nullable', 'string', 'max:12', 'regex:/^[0-9A-Za-z]*$/']], ['regex' => 'La cuenta va solo con números (sin puntos ni espacios).']);
        SireDbf::guardarCuentaMedio($ruc, $d['codigo'], $d['cuenta'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Agrega a mano un comprobante que SUNAT aún no tiene en la propuesta del mes (el proveedor mandó tarde la factura) */
    public function agregar(Request $request): JsonResponse
    {
        $ruc = $this->autorizar();
        $d = $request->validate([
            'libro' => ['required', Rule::in(array_keys(SireDbf::LIBROS))], 'periodo' => 'required|regex:/^\d{6}$/',
            'tipo' => 'required|string|max:2', 'serie' => 'required|string|max:20', 'numero' => 'required|string|max:20',
            'fecha' => 'required|date', 'vence' => 'nullable|date', 'ruc' => 'required|string|max:15', 'nombre' => 'required|string|max:200',
            'moneda' => 'nullable|in:PEN,USD', 'tc' => 'nullable|numeric|min:0|max:99', 'montos' => 'required|array',
            'montos.*' => 'nullable|numeric|min:0|max:99999999', 'ref_tipo' => 'nullable|string|max:2', 'ref_serie' => 'nullable|string|max:20',
            'ref_numero' => 'nullable|string|max:20', 'ref_fecha' => 'nullable|date',
        ], [], ['numero' => 'número', 'nombre' => 'nombre o razón social', 'tc' => 'tipo de cambio']);

        try {
            $id = SireManuales::guardar($ruc, $d['libro'], $d['periodo'], $d, (int) Auth::id());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'id' => $id]);
    }

    /** Borra un comprobante agregado a mano (los de la propuesta de SUNAT no se borran: se desmarca «Llevar») */
    public function quitarManual(int $id): JsonResponse
    {
        $ruc = $this->autorizar();
        abort_unless(SireManuales::eliminar($ruc, $id), 404);

        return response()->json(['ok' => true]);
    }

    /**
     * Reporte para imprimir (PDF horizontal): solo la cabecera de cada comprobante que se lleva al .dbf, con sus montos
     * y cuentas, y los totales. El detalle de los XML no va: sirve solo para elegir las cuentas.
     */
    public function imprimir(Request $request, string $libro): Response|RedirectResponse
    {
        $ruc = $this->autorizar();
        abort_unless(isset(SireDbf::LIBROS[$libro]), 404);
        $periodo = $this->periodo($request);
        $todos = SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'];
        $comprobantes = array_values(array_filter($todos, fn ($c) => ! $c['excluido']));
        if (! $comprobantes) {
            return back()->with('error', 'No hay comprobantes para imprimir en ese periodo.');
        }

        $archivo = ($libro === 'ventas' ? 'registro_ventas' : 'registro_compras')."_{$periodo}.pdf";
        $totales = SireDbf::totales($libro, $todos);
        // Miles de comprobantes: el PDF se escribe directo (en HTML se acaba la memoria del servidor)
        if (count($comprobantes) > ReporteController::FILAS_PDF_HTML) {
            @set_time_limit(300);

            return response($this->pdfLargo($libro, $periodo, $comprobantes, count($todos) - count($comprobantes), $totales, $ruc), 200,
                ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$archivo.'"']);
        }

        $html = view('empresas.sire.reporte_pdf', [
            'libro' => $libro, 'periodo' => $periodo, 'comprobantes' => $comprobantes, 'excluidos' => count($todos) - count($comprobantes),
            'totales' => $totales, 'ruc' => $ruc,
            'empresa' => DB::table('empresa')->where('IdEmpresa', $ruc)->value('NomEmpresa'),
        ])->render();
        $opciones = new Options;
        $opciones->set('defaultFont', 'DejaVu Sans');
        $opciones->set('isRemoteEnabled', false);
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$archivo.'"']);
    }

    /**
     * El registro impreso con TablaPdf: las mismas columnas y totales que el de HTML, una fila por comprobante.
     *
     * @param  list<array<string, mixed>>  $comprobantes
     */
    private function pdfLargo(string $libro, string $periodo, array $comprobantes, int $excluidos, array $totales, string $ruc): string
    {
        $compras = $libro === 'compras';
        $tipos = ['01' => 'FAC', '02' => 'R/H', '03' => 'BOL', '07' => 'N/C', '08' => 'N/D', '12' => 'TCK', '14' => 'RSP'];
        $montos = SireDbf::columnasImpresion($libro);
        $columnas = ['n' => ['N°', 'text'], 'fecha' => ['Fecha', 'date'], 'tipo' => ['Doc.', 'text'], 'numero' => ['Serie-Número', 'text'],
            'ruc' => [$compras ? 'RUC' : 'Doc. cliente', 'text'], 'nombre' => [$compras ? 'Proveedor' : 'Cliente', 'text']];
        foreach (array_keys($montos) as $i => $titulo) {
            $columnas['m'.$i] = [$titulo, 'money'];
        }
        $columnas += ['ctacargo' => ['Cta. cargo', 'text'], 'ctaabono' => ['Cta. abono', 'text'], 'ctacance' => ['Cta. canc.', 'text']];
        $suma = array_fill_keys(array_map(fn ($i) => 'm'.$i, array_keys(array_values($montos))), 0.0);
        $filas = [];
        foreach ($comprobantes as $i => $c) {
            $fila = ['n' => $i + 1, 'fecha' => $c['fecha'], 'tipo' => $tipos[$c['tipo']] ?? $c['tipo'], 'numero' => $c['serie'].'-'.$c['numero'],
                'ruc' => $c['ruc'], 'nombre' => mb_strimwidth((string) $c['nombre'], 0, 38, '…').(($c['moneda'] ?? 'PEN') === 'USD' ? ' (US$ T.C. '.$c['tc'].')' : ''),
                'ctacargo' => $c['ctacargo'], 'ctaabono' => $c['ctaabono'], 'ctacance' => $c['ctacance'] ?? ''];
            foreach (array_values($montos) as $j => $claves) {
                $fila['m'.$j] = array_sum(array_map(fn ($k) => (float) ($c['montos'][$k] ?? 0), $claves));
                $suma['m'.$j] += $fila['m'.$j];
            }
            $filas[] = $fila;
        }
        $meses = ['01' => 'ENERO', '02' => 'FEBRERO', '03' => 'MARZO', '04' => 'ABRIL', '05' => 'MAYO', '06' => 'JUNIO', '07' => 'JULIO',
            '08' => 'AGOSTO', '09' => 'SETIEMBRE', '10' => 'OCTUBRE', '11' => 'NOVIEMBRE', '12' => 'DICIEMBRE'];
        $desde = substr($periodo, 0, 4).'-'.substr($periodo, 4, 2).'-01';
        $r = ['titulo' => 'Registro de '.($compras ? 'compras' : 'ventas').' · '.($meses[substr($periodo, 4, 2)] ?? '').' '.substr($periodo, 0, 4),
            'columnas' => $columnas, 'filas' => $filas, 'totales' => array_map(fn ($v) => round($v, 2), $suma),
            'nota' => 'Solo los comprobantes que se llevan al '.($compras ? 'almaingr' : 'tienfact').'.dbf.'
                .($excluidos ? " {$excluidos} marcados como «no se llevan» no figuran (suman S/ ".number_format($totales['no_llevan']['total'] ?? 0, 2).').' : '')];

        return TablaPdf::generar($r, $desde, date('Y-m-t', strtotime($desde)), 'Periodo '.$periodo,
            DB::table('empresa')->where('IdEmpresa', $ruc)->first(), Impresion::logoReporteArchivo());
    }

    /** tienfact.dbf (ventas) o almaingr.dbf (compras), solo con los comprobantes que se llevan y si todos cuadran */
    public function descargar(Request $request, string $libro)
    {
        $ruc = $this->autorizar();
        abort_unless(isset(SireDbf::LIBROS[$libro]), 404);
        $periodo = $this->periodo($request);
        $comprobantes = SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'];
        $totales = SireDbf::totales($libro, $comprobantes);
        if (! $totales['registros']) {
            return back()->with('error', 'No hay comprobantes para descargar en ese periodo.');
        }
        if ($totales['descuadrados']) {
            return back()->with('error', "Hay {$totales['descuadrados']} comprobante(s) que no cuadran o tienen el IGV en otra casilla: revisa sus montos (están marcados en rojo) o no los lleves.");
        }
        // Las cuentas con que se descargó quedan como las de cada proveedor o cliente para los próximos meses
        foreach ($comprobantes as $c) {
            if (! $c['excluido']) {
                SireDbf::guardar($ruc, $libro, $periodo, $c['clave'], $c['ruc'], ['ctacargo' => $c['ctacargo'], 'ctaabono' => $c['ctaabono']]
                    + ($c['ctacance'] ? ['ctacance' => $c['ctacance']] : []) + (! empty($c['mpago']) ? ['mpago' => $c['mpago']] : []));
            }
        }
        $tabla = $libro === 'ventas' ? 'tienfact' : 'almaingr';
        $contenido = $libro === 'ventas' ? SireDbf::tienfact($ruc, $periodo, $comprobantes) : SireDbf::almaingr($periodo, $comprobantes);

        return response($contenido, 200, [
            'Content-Type' => 'application/x-dbf',
            'Content-Disposition' => 'attachment; filename="'.$tabla.'_'.$ruc.'_'.$periodo.'.dbf"',
        ]);
    }

    /**
     * Las tablas con los asientos, en un ZIP para el sistema contable: compras (almaingr + asiento) o ventas (tienfact +
     * voucher con su .fpt + asiento5).
     */
    public function asientos(Request $request, string $libro)
    {
        $ruc = $this->autorizar();
        abort_unless(isset(SireDbf::LIBROS[$libro]), 404);
        $periodo = $this->periodo($request);
        $comprobantes = SireDbf::delPeriodo($ruc, $libro, $periodo)['comprobantes'];
        $totales = SireDbf::totales($libro, $comprobantes);
        if (! $totales['registros']) {
            return back()->with('error', 'No hay comprobantes para descargar en ese periodo.');
        }
        if ($totales['descuadrados']) {
            return back()->with('error', "Hay {$totales['descuadrados']} comprobante(s) que no cuadran: revisa sus montos (están marcados en rojo) o no los lleves.");
        }
        if ($n = SireAsientos::conErrores($ruc, $libro, $comprobantes)) {
            return back()->with('error', "Hay {$n} comprobante(s) con el asiento incompleto: ábrelos con «Ver asiento» y corrige lo que está en rojo.");
        }
        $archivos = $libro === 'compras'
            ? ['almaingr.dbf' => SireDbf::almaingr($periodo, $comprobantes), 'asiento.dbf' => SireAsientos::asientoCompras($ruc, $periodo, $comprobantes)]
            : (function () use ($ruc, $periodo, $comprobantes) {
                $v = SireAsientos::ventas($ruc, $periodo, $comprobantes);

                return ['tienfact.dbf' => SireDbf::tienfact($ruc, $periodo, $comprobantes), 'voucher.dbf' => $v['voucher'], 'voucher.fpt' => $v['fpt'], 'asiento5.dbf' => $v['asiento5']];
            })();
        // Un solo archivo (asiento.dbf, voucher.dbf, voucher.fpt o asiento5.dbf) en vez del ZIP, con el RUC y el periodo
        // en el nombre como almaingr y tienfact (asiento_RUC_PERIODO.dbf; voucher .dbf y .fpt con el mismo nombre)
        if ($archivo = $request->get('archivo')) {
            abort_unless(isset($archivos[$archivo]), 404);
            $contenido = $archivos[$archivo];
            $nombre = pathinfo($archivo, PATHINFO_FILENAME)."_{$ruc}_{$periodo}.".pathinfo($archivo, PATHINFO_EXTENSION);

            return response()->streamDownload(function () use ($contenido) {
                echo $contenido;
            }, $nombre, ['Content-Type' => 'application/octet-stream']);
        }
        $ruta = tempnam(sys_get_temp_dir(), 'asi');
        $zip = new \ZipArchive;
        $zip->open($ruta, \ZipArchive::OVERWRITE);
        foreach ($archivos as $nombre => $contenido) {
            $zip->addFromString($nombre, $contenido);
        }
        $zip->close();

        return response()->download($ruta, "asientos_{$libro}_{$ruc}_{$periodo}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}

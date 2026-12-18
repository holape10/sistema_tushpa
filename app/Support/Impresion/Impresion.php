<?php

namespace App\Support\Impresion;

use App\Http\Controllers\CuentaController;
use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Models\Mesa;
use App\Models\Turno;
use App\Support\ConsultaCpe;
use App\Support\CuotasCredito;
use App\Support\Delivery;
use App\Support\Descuentos;
use App\Support\Encuestas;
use App\Support\Fidelizacion;
use App\Support\NombreCorto;
use App\Support\Proformas;
use App\Support\PromocionesVenta;
use App\Support\Propinas;
use App\Support\QrPago;
use App\Support\RevisaEsto;
use App\Support\Sunat\CodigoQr;
use App\Support\Sunat\NumeroLetras;
use App\Support\Transportes;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Impresión directa: arma el ticket ESC/POS y lo deja en cola_impresion.
 * El agente de la PC de las impresoras (resources/stubs/agente) lo recoge cada 2 s y lo imprime sin vista previa.
 */
class Impresion
{
    /** Venta al crédito: cada cuota con su fecha y monto (como pide SUNAT en la representación impresa) */
    private static function cuotasTicket(Escpos $p, object $cab): void
    {
        $cuotas = CuotasCredito::de($cab);
        if ($cuotas->isEmpty()) {
            return;
        }
        $mon = ($cab->moncod ?? 'PEN') === 'USD' ? 'US$' : 'S/';
        $p->texto('CUOTAS:');
        foreach ($cuotas as $c) {
            $p->dosColumnas('  '.$c->numero.') '.Carbon::parse($c->fecha)->format('d/m/Y'), $mon.' '.number_format($c->monto, 2));
        }
    }

    /**
     * Logo de la empresa (Empresas → Editar) para los reportes, como data URI: Dompdf lo dibuja sin leer archivos ni
     * internet, y sirve igual en el navegador. Si la empresa no tiene, el de la sucursal.
     */
    public static function logoReporte(?int $sucursal = null): ?string
    {
        $ruta = self::logoReporteArchivo($sucursal);

        return $ruta ? 'data:'.mime_content_type($ruta).';base64,'.base64_encode((string) file_get_contents($ruta)) : null;
    }

    /** El archivo del logo de los reportes (el de la empresa o, si no tiene, el de la sucursal) */
    public static function logoReporteArchivo(?int $sucursal = null): ?string
    {
        $sucursal ??= (int) Auth::user()?->id_empresa_negocio;
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first(['IdEmpresa', 'logo_suc']);
        if (! $negocio) {
            return null;
        }
        $empresa = DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->value('LogEmpresa');
        foreach ([$empresa, $negocio->logo_suc] as $archivo) {
            $ruta = $archivo ? public_path($archivo) : null;
            if ($ruta && is_file($ruta) && ($tipo = @mime_content_type($ruta)) && str_starts_with($tipo, 'image/')) {
                return $ruta;
            }
        }

        return null;
    }

    /** Ventas directas (Punto Venta, PV Farmacia, PV móvil, táctil y grifo): su comprobante no muestra vendedor ni cajero */
    private const VENTA_DIRECTA = ['PV', 'FARMACIA', 'POS', 'TACTIL', 'GRIFO'];

    /** Segundos sin contacto para considerar que el agente está apagado */
    public const AGENTE_TIMEOUT = 90;

    // ------------------------------------------------------------------ configuración

    /**
     * La fecha que va impresa: la de EMISIÓN del comprobante (la que eligió quien vendió, también si emitió con fecha
     * de ayer) con la hora en que se registró. Es la misma que se manda a SUNAT.
     */
    public static function fechaEmision(object $cab): Carbon
    {
        $hora = Carbon::parse($cab->fecha_hora ?? now())->format('H:i:s');

        return $cab->ccafem ? Carbon::parse(substr((string) $cab->ccafem, 0, 10).' '.$hora) : Carbon::parse($cab->fecha_hora ?? now());
    }

    public static function impresora(?int $id, int $sucursal): ?object
    {
        if (! $id) {
            return null;
        }

        return DB::table('configuracion_impresoras')->where('Id', $id)
            ->where('id_empresa_negocio', $sucursal)->where('activo', 1)->first();
    }

    /** Cookie con la PC de caja en la que está este navegador (CAJA01, CAJA02…) */
    public const COOKIE_EQUIPO = 'equipo_caja';

    /** Equipos (PCs con agente) de la sucursal que tienen impresoras asignadas */
    public static function equipos(int $sucursal)
    {
        // Base que aún no corrió su migración (por ejemplo, justo al actualizar): sin equipos, en vez de romper la pantalla
        static $listas = [];
        $base = DB::connection()->getDatabaseName();
        if (! ($listas[$base] ??= Schema::hasColumn('impresion_agentes', 'impresora_caja'))) {
            return collect();
        }

        return DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)
            ->where(fn ($q) => $q->whereNotNull('impresora_caja')->orWhereNotNull('impresora_barra'))->orderBy('pc')->get();
    }

    /** La PC de caja de este navegador (elegida una vez en esa PC), si la sucursal la tiene configurada */
    public static function equipo(int $sucursal): ?object
    {
        $pc = request()->cookie(self::COOKIE_EQUIPO);
        if (! is_string($pc) || $pc === '') {
            return null;
        }

        return self::equipos($sucursal)->firstWhere('pc', mb_strtoupper($pc));
    }

    /** Impresora de caja: la de la PC donde se cobra, la del usuario (terminal) o la predeterminada de la sucursal */
    public static function impresoraCaja(int $sucursal, $user = null): ?object
    {
        $user ??= Auth::user();

        return self::impresora((int) (self::equipo($sucursal)?->impresora_caja) ?: null, $sucursal)
            ?? self::impresora($user?->terminal ? (int) $user->terminal : null, $sucursal)
            ?? DB::table('configuracion_impresoras')->where('id_empresa_negocio', $sucursal)->where('activo', 1)
                ->orderByDesc('predeterminado')->orderBy('Id')->first();
    }

    /**
     * Varias barras: la comanda que sale al cobrar va SOLO a la barra de la PC donde se cobra (o la barra del cajero);
     * la ticketera de caja queda para los comprobantes. null = cada producto a la impresora de su categoría.
     *
     * @return array<int, int>|null
     */
    public static function destinosComandaCaja(int $sucursal, $cajero = null): ?array
    {
        return self::barraDeEnvio($sucursal, $cajero);
    }

    /**
     * Varias barras con la comanda al enviar: lo que manda un mozo (o una PC de caja) sale en SU barra, no en la
     * impresora de cada categoría. null = cada producto a la impresora de su categoría.
     *
     * @return array<int, int>|null
     */
    public static function barraDeEnvio(int $sucursal, $usuario = null): ?array
    {
        $usuario ??= Auth::user();
        $barra = (int) (self::equipo($sucursal)?->impresora_barra ?: ($usuario->impresora_barra ?? 0));

        return $barra && self::impresora($barra, $sucursal) ? [$barra] : null;
    }

    /** Cantidad del ticket: con 2 decimales, o con 3 si los tiene (1.255 kg) para que cantidad × precio cuadre en el papel */
    public static function cantidad(float $n): string
    {
        return number_format($n, abs($n - round($n, 2)) > 0.0001 ? 3 : 2);
    }

    public static function agenteConectado(int $sucursal): bool
    {
        $contacto = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('impresion_contacto');

        return $contacto && now()->diffInSeconds(Carbon::parse($contacto), true) <= self::AGENTE_TIMEOUT;
    }

    /** ¿Se puede imprimir directo en esta sucursal ahora? (hay impresora y el agente está conectado) */
    public static function directaDisponible(int $sucursal): bool
    {
        return self::impresoraCaja($sucursal) !== null && self::agenteConectado($sucursal);
    }

    public static function encolar(object $impresora, string $bytes, string $tipo, string $referencia): int
    {
        return DB::table('cola_impresion')->insertGetId([
            'contenido' => base64_encode($bytes),
            'impresora' => $impresora->descripcion,
            'id_impresora' => $impresora->Id,
            'id_empresa_negocio' => $impresora->id_empresa_negocio,
            'tipo' => $tipo,
            'referencia' => mb_substr($referencia, 0, 60),
            'estado' => 0,
            'creado' => now(),
        ]);
    }

    /** Encabezado del ticket ya armado (logo, nombre, RUC, dirección) para la caja sin internet: ella agrega el resto */
    public static function encabezadoBytes(int $sucursal, int $columnas, bool $letraInvertida = false): string
    {
        $p = new Escpos($columnas, $letraInvertida);
        self::encabezado($p, $sucursal);

        return $p->bytes();
    }

    private static function encabezado(Escpos $p, int $sucursal): void
    {
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first();
        $empresa = DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->first();

        $logo = $negocio->logo_suc ?: $empresa->LogEmpresa;
        $p->logo($logo ? public_path($logo) : null);
        $p->alinear('centro')->negrita()->texto($negocio->nombre_comercial ?: $empresa->NomEmpresa)->negrita(false);
        if ($negocio->nombre_comercial && $negocio->nombre_comercial !== $empresa->NomEmpresa) {
            $p->texto($empresa->NomEmpresa);
        }
        $p->texto('RUC: '.$empresa->IdEmpresa);
        $p->parrafo((string) $negocio->direccion);
        // La dirección del padrón SUNAT ya suele terminar en "DEPARTAMENTO - PROVINCIA - DISTRITO"
        if ($negocio->distrito && ! str_contains(mb_strtoupper((string) $negocio->direccion), mb_strtoupper($negocio->distrito))) {
            $p->texto(trim($negocio->distrito.' - '.$negocio->provincia.' - '.$negocio->departamento, ' -'));
        }
        if ($negocio->telefono) {
            $p->texto('Tel: '.$negocio->telefono);
        }
    }

    // ------------------------------------------------------------------ comprobante

    /**
     * Encola el comprobante en la impresora de caja. Con impresora configurada siempre va al agente (si está apagado,
     * sale apenas se conecte) y la pantalla no muestra la impresión del navegador. false = no hay impresora configurada.
     */
    /** Copias configuradas en la sucursal (copias_comanda o copias_comprobante), de 1 a 5 */
    public static function copias(int $sucursal, string $campo): int
    {
        return max(1, min(5, (int) (DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value($campo) ?: 1)));
    }

    /** Los bytes del ticket repetidos tantas copias como se pidan; el cajón se abre una sola vez al final */
    private static function conCopias(object $imp, string $bytes, int $copias, bool $cajon): string
    {
        return str_repeat($bytes, max(1, $copias)).($cajon && $imp->abrir_cajon ? (Escpos::para($imp))->abrirCajon()->bytes() : '');
    }

    /**
     * Quién atendió la venta, para el comprobante: el mozo (o doctor) que tomó el pedido, el promotor y el cajero que cobró.
     * Si una misma persona hizo varias cosas sale una sola vez. Las ventas directas de los puntos de venta no llevan nombres.
     *
     * @return array<int, array{0: string, 1: string}> [etiqueta, nombre]
     */
    public static function atencion(object $cab): array
    {
        if (in_array($cab->ped_tip ?? null, self::VENTA_DIRECTA, true)) {
            // Con «Elegir el vendedor en el Punto Venta», sale quién vendió
            $ven = (int) ($cab->IdUsuario_ven ?? 0);
            if (! $ven || ! DB::table('empresa_negocios')->where('id_empresa_negocio', (int) ($cab->id_empresa_negocio ?? 0))->value('pv_elegir_vendedor')) {
                return [];
            }
            $nombre = DB::table('users')->where('IdUsuario', $ven)->value(DB::raw("COALESCE(NULLIF(TRIM(apeusu), ''), name)"));

            return $nombre ? [['Vendedor', NombreCorto::para((int) $cab->id_empresa_negocio, (string) $nombre)]] : [];
        }
        $cajero = (int) ($cab->IdUsuario ?? 0);
        $atendio = (int) (($cab->mozo ?? null) ?: ($cab->IdUsuario_ven ?? 0));
        $promotor = (int) ($cab->promotor_id ?? 0);
        $ids = array_filter([$atendio, $promotor, $cajero]);
        if (! $ids) {
            return [];
        }
        $nombres = DB::table('users')->whereIn('IdUsuario', $ids)
            ->select('IdUsuario', DB::raw("COALESCE(NULLIF(TRIM(apeusu), ''), name) as nombre"))->pluck('nombre', 'IdUsuario')
            ->map(fn ($n) => NombreCorto::para((int) ($cab->id_empresa_negocio ?? 0), (string) $n));
        $etiqueta = match ($cab->ped_tip ?? null) {
            'Salon', 'Llevar', 'Delivery', 'Hotel', 'PVCOMANDA' => 'Mozo',
            'Clinica' => 'Atendió',
            default => 'Vendedor',
        };
        $lista = [];
        if ($atendio && $atendio !== $cajero && isset($nombres[$atendio])) {
            $lista[] = [$etiqueta, (string) $nombres[$atendio]];
        }
        if ($promotor && isset($nombres[$promotor])) {
            $lista[] = ['Promotor', (string) $nombres[$promotor]];
        }
        if ($cajero && isset($nombres[$cajero])) {
            $lista[] = ['Cajero', (string) $nombres[$cajero]];
        }

        return $lista;
    }

    /** $copias: null = las configuradas en la sucursal (una reimpresión manda 1) */
    public static function comprobante(int $idCpe, bool $exigirAgente = false, ?int $copias = null): bool
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $idCpe)->first();
        if (! $cab || ($exigirAgente && ! self::agenteConectado((int) $cab->id_empresa_negocio))) {
            return false;
        }
        $imp = self::impresoraCaja((int) $cab->id_empresa_negocio);
        if (! $imp) {
            return false;
        }
        $copias ??= self::copias((int) $cab->id_empresa_negocio, 'copias_comprobante');

        // Impresora A4 (instalada en Windows): va el PDF y el agente lo imprime con SumatraPDF
        if ($imp->tip_conex_imp === 'WINDOWS') {
            [, $pdf] = ComprobantePdf::generar($idCpe);
            for ($i = 0; $i < $copias; $i++) {
                self::encolar($imp, $pdf, 'COMPROBANTE A4', $cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT));
            }

            return true;
        }

        self::encolar($imp, self::ticketComprobante($cab, $imp, $copias), 'COMPROBANTE', $cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT));

        return true;
    }

    /**
     * Los bytes ESC/POS del ticket del comprobante con el diseño y el ancho de $imp (columnas, diseno, abrir_cajon).
     * Lo usan la cola del agente y la impresión directa desde Android con RawBT.
     */
    /**
     * La leyenda de la Amazonía ("BIENES TRANSFERIDOS EN LA AMAZONÍA…") solo va en las sucursales exoneradas de IGV
     * (afectación 20). Una sucursal gravada (10) no la lleva.
     */
    public static function leyendaAmazonia(object $cab): bool
    {
        return (string) DB::table('empresa_negocios')->where('id_empresa_negocio', (int) ($cab->id_empresa_negocio ?? 0))->value('tip_igv_pred') === '20';
    }

    public static function ticketComprobante(object $cab, object $imp, int $copias = 1): string
    {
        return self::conCopias($imp, self::lienzoComprobante($cab, $imp)->bytes(), $copias, true);
    }

    /**
     * Cómo se vería el ticket del comprobante con el diseño y el papel de $imp, línea por línea (vista previa en pantalla:
     * es exactamente lo mismo que se manda a la ticketera).
     *
     * @return list<array<string, mixed>>
     */
    public static function vistaPrevia(object $cab, object $imp): array
    {
        return self::lienzoComprobante($cab, $imp)->vista();
    }

    /** El ticket del comprobante armado con el diseño de $imp (sin copias ni cajón) */
    private static function lienzoComprobante(object $cab, object $imp): Escpos
    {
        $idCpe = (int) $cab->IdCpe_cabecera;
        // Con líneas de texto (servicio en varias líneas) se imprime todo; a SUNAT fue solo cdedes
        $detalle = DB::table('cpe_detalle')->where('IdCpe_cabecera', $idCpe)->get()
            ->each(fn ($d) => $d->cdedes = ($d->descripcion_impresa ?? null) ?: $d->cdedes);
        $medios = DB::table('venta_medio_pago as v')->leftJoin('medios_pagos as m', 'm.id_med_pag', '=', 'v.id_med_pag')
            ->where('v.IdCpe_cabecera', $idCpe)->get(['m.nom_med_pag', 'v.monto']);
        $tdodes = DB::table('tipo_documento')->where('tdocod', $cab->tdocod)->value('tdodes');
        $pedido = $cab->ped_id ? DB::table('pedidos as p')->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')
            ->leftJoin('pisos as pi', 'pi.pis_id', '=', 'm.pis_id')
            ->leftJoin('users as u', 'u.IdUsuario', '=', 'p.mozo')->where('p.ped_id', $cab->ped_id)
            ->first(['m.mes_nom', 'pi.pis_nom', 'u.apeusu as mozo']) : null;
        $numero = $cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT);

        if (($imp->diseno ?? '') === 'PERSONALIZADO') {
            return self::ticketPersonalizado($cab, $imp, $detalle, $medios, (string) $tdodes, $pedido);
        }
        if (($imp->diseno ?? 'CLASICO') !== 'MODERNO') {
            return ($imp->diseno ?? '') === 'COMPACTO'
                ? self::ticketCompacto($cab, $imp, $detalle, $medios, (string) $tdodes, $pedido)
                : self::ticketClasico($cab, $imp, $detalle, $medios, (string) $tdodes, $pedido, ($imp->diseno ?? '') === 'EN_LINEA');
        }

        $p = Escpos::para($imp);
        self::encabezado($p, (int) $cab->id_empresa_negocio);
        $p->linea('=')->negrita()->texto(mb_strtoupper((string) $tdodes))->tamano(1, 2)->texto($numero)->tamano()->negrita(false)->linea('=');

        $p->alinear('izq')
            ->texto('Fecha : '.self::fechaEmision($cab)->format('d/m/Y H:i'))
            ->parrafo('Cliente: '.$cab->ccanom)
            ->texto(($cab->tdicod === '6' ? 'RUC' : 'DOC').'   : '.$cab->ccandi);
        if ($cab->direccion && $cab->direccion !== '--') {
            $p->parrafo('Dir.  : '.$cab->direccion);
        }
        if ($pedido?->mes_nom) {
            $p->texto('Mesa  : '.Mesa::etiqueta($pedido->pis_nom, $pedido->mes_nom));
        }
        foreach (self::atencion($cab) as [$etiqueta, $nombre]) {
            $p->parrafo(mb_str_pad(mb_substr($etiqueta, 0, 6), 6).': '.$nombre);
        }
        $p->texto('Pago  : '.$cab->estadopago.($cab->estadopago === 'CREDITO' && $cab->ccafve ? ' (vence '.Carbon::parse($cab->ccafve)->format('d/m/Y').')' : ''));
        self::cuotasTicket($p, $cab);
        if (trim((string) $cab->ccaobs) !== '') {
            $p->parrafo('Obs.  : '.trim($cab->ccaobs));
        }

        $p->linea();
        if ($cab->consumo) {
            $p->item('POR CONSUMO', 1, (float) $cab->ccaitv, (float) $cab->ccaitv);
        } else {
            foreach ($detalle as $d) {
                $l = Descuentos::linea($d);
                $p->item($d->cdedes.($l->cortesia ? ' (CORTESIA)' : ''), (float) $d->cdecan, $l->precio, $l->total);
                if (! empty($d->series)) {
                    $p->parrafo('  S/N: '.$d->series);
                }
            }
        }
        $p->linea();

        self::lineasDescuento($p, $cab, '');
        if ($cab->ccatvg > 0) {
            $p->dosColumnas('OP. GRAVADA', number_format($cab->ccatvg, 2));
        }
        if ($cab->ccatexo > 0) {
            $p->dosColumnas('OP. EXONERADA', number_format($cab->ccatexo, 2));
        }
        if ($cab->ccaigv > 0) {
            $p->dosColumnas('IGV', number_format($cab->ccaigv, 2));
        }
        if ((float) ($cab->icbper ?? 0) > 0) {
            $p->dosColumnas('ICBPER', number_format((float) $cab->icbper, 2));
        }
        $p->negrita()->tamano(1, 2)->dosColumnas('TOTAL S/', number_format($cab->ccaitv, 2))->tamano()->negrita(false);
        foreach ($medios as $m) {
            $p->dosColumnas($m->nom_med_pag ?? 'PAGO', number_format($m->monto, 2));
        }
        if ($cab->paga > 0) {
            $p->dosColumnas('PAGA CON', number_format($cab->paga, 2));
        }
        if ($cab->vuelto > 0) {
            $p->dosColumnas('VUELTO', number_format($cab->vuelto, 2));
        }
        self::extrasDelCobro($p, $cab);
        $p->parrafo(NumeroLetras::convertir((float) $cab->ccaitv));
        // Fidelización: puntos ganados con esta compra y saldo
        if ($fid = Fidelizacion::delComprobante((int) $cab->IdCpe_cabecera)) {
            $p->linea()->alinear('centro')->negrita()->texto('*** TUS PUNTOS ***')->negrita(false)->alinear('izq')
                ->dosColumnas('Tenias', (string) $fid['antes']);
            if ($fid['ganados']) {
                $p->dosColumnas('Ganaste con esta compra', '+'.$fid['ganados']);
            }
            if ($fid['premio']) {
                $p->dosColumnas('Canjeaste', '-'.$fid['canjeados']);
            }
            $p->negrita()->dosColumnas('Te quedan', (string) $fid['saldo'])->negrita(false);
            if ($fid['premio']) {
                $p->alinear('centro')->negrita()->texto('PREMIO ENTREGADO:')->texto(($fid['cantidad'] ? rtrim(rtrim(number_format($fid['cantidad'], 3), '0'), '.').' x ' : '').$fid['premio'])
                    ->negrita(false)->alinear('izq');
            }
            $p->linea();
        }

        // QR de SUNAT para comprobantes electrónicos
        if (in_array($cab->tdocod, ['01', '03', '07', '08'], true)) {
            $p->avanzar()->alinear('centro')->qr(CodigoQr::texto($cab))->avanzar();
            $p->texto('Representación impresa de la '.mb_strtolower((string) $tdodes))
                ->texto('Consulta tu comprobante en:')->texto(ConsultaCpe::direccion());
        }
        $p->alinear('centro');
        if (self::leyendaAmazonia($cab)) {
            $p->parrafo('BIENES TRANSFERIDOS EN LA AMAZONIA PARA SER CONSUMIDOS EN LA MISMA. SERVICIOS PRESTADOS EN LA AMAZONIA');
        }
        $p->texto('¡Gracias por su preferencia!');
        self::pie($p, $cab);
        self::firma($p);

        return $p->avanzar(3)->cortar();
    }

    /**
     * Diseño "Personalizado": las partes que eligió la empresa, en su orden y con su formato (PlantillaTicket).
     */
    private static function ticketPersonalizado(object $cab, object $imp, $detalle, $medios, string $tdodes, ?object $pedido): Escpos
    {
        $p = Escpos::para($imp);
        $ancho = $p->columnas();
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $cab->id_empresa_negocio)->first();
        $empresa = DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->first();
        $soles = fn ($n) => number_format((float) $n, 2);
        $electronico = in_array($cab->tdocod, ['01', '03', '07', '08'], true);

        foreach (PlantillaTicket::leer($imp->plantilla ?? null) as $parte) {
            if (! $parte['visible']) {
                continue;
            }
            // Formato de la parte: alineación, negrita y tamaño (la letra grande ocupa el doble: entran la mitad de letras)
            [$an, $al] = ['normal' => [1, 1], 'alto' => [1, 2], 'grande' => [2, 2]][$parte['tamano']];
            $p->alinear($parte['alinear'])->negrita($parte['negrita'])->tamano($an, $al);
            $parrafo = fn (string $t) => trim($t) === '' ? null : $p->parrafo($t, intdiv($ancho, $an));

            switch ($parte['tipo']) {
                case 'logo':
                    $logo = $negocio->logo_suc ?: $empresa->LogEmpresa;
                    $p->logo($logo ? public_path($logo) : null);
                    break;
                case 'nombre_comercial':
                    $parrafo((string) ($negocio->nombre_comercial ?: $empresa->NomEmpresa));
                    break;
                case 'razon_social':
                    $parrafo((string) $empresa->NomEmpresa);
                    break;
                case 'ruc':
                    $parrafo('RUC: '.$empresa->IdEmpresa);
                    break;
                case 'direccion':
                    $parrafo((string) $negocio->direccion);
                    if ($negocio->distrito && ! str_contains(mb_strtoupper((string) $negocio->direccion), mb_strtoupper($negocio->distrito))) {
                        $parrafo(trim($negocio->departamento.'-'.$negocio->provincia.'-'.$negocio->distrito, '-'));
                    }
                    break;
                case 'telefono':
                    if ($negocio->telefono) {
                        $parrafo('Telf: '.$negocio->telefono);
                    }
                    break;
                case 'documento':
                    $parrafo(mb_strtoupper($tdodes));
                    $parrafo($cab->serdoc.'-'.str_pad((string) $cab->numdoc, 8, '0', STR_PAD_LEFT));
                    break;
                case 'fecha':
                    $parrafo('Fecha: '.self::fechaEmision($cab)->format('d/m/Y H:i'));
                    break;
                case 'cliente':
                    $parrafo(($cab->tdicod === '6' ? 'RUC' : 'DNI').': '.$cab->ccandi);
                    $parrafo('Cliente: '.$cab->ccanom);
                    if ($cab->direccion && $cab->direccion !== '--') {
                        $parrafo('Dirección: '.$cab->direccion);
                    }
                    break;
                case 'atencion':
                    if ($pedido?->mes_nom) {
                        $parrafo('Mesa: '.Mesa::etiqueta($pedido->pis_nom, $pedido->mes_nom));
                    }
                    foreach (self::atencion($cab) as [$etiqueta, $nombre]) {
                        $parrafo($etiqueta.': '.$nombre);
                    }
                    break;
                case 'condicion':
                    $parrafo('Condición: '.$cab->estadopago.($cab->estadopago === 'CREDITO' && $cab->ccafve ? ' (vence '.Carbon::parse($cab->ccafve)->format('d/m/Y').')' : ''));
                    self::cuotasTicket($p, $cab);
                    break;
                case 'observacion':
                    if (trim((string) $cab->ccaobs) !== '') {
                        $parrafo('Obs.: '.trim($cab->ccaobs));
                    }
                    break;
                case 'productos':
                    $p->tamano()->alinear('izq');
                    if ($parte['formato'] === 'en_linea') {
                        self::productosEnLinea($p, $cab, $detalle);
                    } elseif ($parte['formato'] === 'simple') {
                        $p->linea();
                        $filas = $cab->consumo ? [(object) ['cdedes' => 'POR CONSUMO', 'cdecan' => 1, 'cdepuni' => $cab->ccaitv, 'cdevve' => $cab->ccaitv, 'series' => null]] : $detalle;
                        foreach ($filas as $d) {
                            $l = Descuentos::linea($d);
                            $p->item($d->cdedes.($l->cortesia ? ' (CORTESIA)' : ''), (float) $d->cdecan, $l->precio, $l->total);
                        }
                        $p->linea();
                    } else {
                        self::productosClasico($p, $cab, $detalle);
                    }
                    break;
                case 'totales':
                    self::lineasDescuento($p, $cab, ' S/');
                    foreach (['OP. GRAVADA' => $cab->ccatvg, 'OP. EXONERADA' => $cab->ccatexo, 'OP. INAFECTA' => $cab->ccatinaf ?? 0, 'IGV' => $cab->ccaigv, 'ICBPER' => $cab->icbper ?? 0] as $nombre => $monto) {
                        if ((float) $monto > 0) {
                            $p->dosColumnas($nombre.' S/', $soles($monto));
                        }
                    }
                    break;
                case 'total':
                    $total = $soles($cab->ccaitv);
                    $p->texto(mb_str_pad('TOTAL S/', max(1, intdiv($ancho, $an) - mb_strlen($total))).$total);
                    break;
                case 'pagos':
                    $p->tamano();
                    foreach ($medios as $m) {
                        $p->dosColumnas(($m->nom_med_pag ?? 'PAGO').' S/', $soles($m->monto));
                    }
                    if ($cab->paga > 0) {
                        $p->dosColumnas('PAGA CON S/', $soles($cab->paga));
                    }
                    if ($cab->vuelto > 0) {
                        $p->dosColumnas('VUELTO S/', $soles($cab->vuelto));
                    }
                    self::extrasDelCobro($p, $cab);
                    break;
                case 'son':
                    $parrafo('Son: '.preg_replace('/^SON\s+/i', '', NumeroLetras::convertir((float) $cab->ccaitv)));
                    break;
                case 'puntos':
                    if ($fid = Fidelizacion::delComprobante((int) $cab->IdCpe_cabecera)) {
                        $p->tamano()->dosColumnas('Puntos ganados', '+'.$fid['ganados'])->dosColumnas('Te quedan', (string) $fid['saldo']);
                    }
                    break;
                case 'qr':
                    if ($electronico) {
                        $chico = $p->columnasFuenteB();
                        $p->tamano()->fuente('b')->parrafo('REPRESENTACION IMPRESA DE LA '.mb_strtoupper($tdodes), $chico)->fuente()
                            ->qr(CodigoQr::texto($cab), 4)->avanzar()->fuente('b')->parrafo('Consulta tu comprobante en: '.ConsultaCpe::direccion(), $chico)->fuente();
                    }
                    break;
                case 'amazonia':
                    if (self::leyendaAmazonia($cab)) {
                        $p->tamano()->fuente('b')->parrafo('BIENES TRANSFERIDOS EN LA AMAZONIA PARA SER CONSUMIDOS EN LA MISMA. SERVICIOS PRESTADOS EN LA AMAZONIA', $p->columnasFuenteB())->fuente();
                    }
                    break;
                case 'texto':
                    foreach (preg_split('/\R/u', (string) ($parte['texto'] ?? '')) as $linea) {
                        $linea === '' ? $p->texto() : $parrafo($linea);
                    }
                    break;
                case 'separador':
                    $parte['caracter'] === ' ' ? $p->texto() : $p->texto(str_repeat($parte['caracter'], intdiv($ancho, $an)));
                    break;
            }
            $p->tamano()->negrita(false)->alinear('izq');
        }
        self::pie($p, $cab);
        self::firma($p);

        return $p->avanzar(3)->cortar();
    }

    /**
     * Diseño clásico (el del sistema anterior): razón social en letra grande, datos del cliente en columnas,
     * cada producto con su nombre completo y debajo Cant. / UDM / P.U. / Total, y SUBTOTAL / TOTAL.
     */
    /**
     * Diseño compacto (ahorra papel): letra normal en el encabezado, fecha y condición en una línea, cliente en una línea,
     * TOTAL grande y "paga con / vuelto" juntos. Como los tickets hechos a medida del sistema anterior.
     */
    private static function ticketCompacto(object $cab, object $imp, $detalle, $medios, string $tdodes, ?object $pedido): Escpos
    {
        $p = Escpos::para($imp);
        $ancho = $p->columnas();
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $cab->id_empresa_negocio)->first();
        $empresa = DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->first();
        $soles = fn ($n) => number_format((float) $n, 2);
        // Dos datos en una línea (si no entran, uno debajo del otro: papel de 58 mm)
        $juntos = fn (string $izq, string $der) => mb_strlen($izq) + 2 + mb_strlen($der) > $ancho
            ? $izq."\n".$der : $izq.str_repeat(' ', $ancho - mb_strlen($izq) - mb_strlen($der)).$der;

        // Encabezado: logo (o nombre comercial en negrita), "DE: razón social", dirección, ubigeo, teléfono y RUC
        $logo = $negocio->logo_suc ?: $empresa->LogEmpresa;
        $conLogo = $logo && is_file(public_path($logo));
        $p->logo($conLogo ? public_path($logo) : null)->alinear('centro');
        $comercial = trim((string) ($negocio->nombre_comercial ?: $empresa->NomEmpresa));
        $mismoNombre = mb_strtoupper(preg_replace('/\s+/', ' ', $comercial)) === mb_strtoupper(preg_replace('/\s+/', ' ', (string) $empresa->NomEmpresa));
        // Persona natural que pidió no imprimir su nombre: solo el nombre comercial (si es otro) y el RUC
        $sinTitular = ! empty($negocio->ocultar_titular);
        if (! $conLogo && ! ($sinTitular && $mismoNombre)) {
            $p->negrita()->tamano(1, 2)->parrafo($comercial)->tamano()->negrita(false);
        }
        if ($sinTitular && $conLogo && ! $mismoNombre) {
            $p->negrita()->parrafo($comercial)->negrita(false);
        } elseif (! $sinTitular && ! $mismoNombre) {
            $p->parrafo('DE: '.$empresa->NomEmpresa);
        } elseif (! $sinTitular && $conLogo) {
            $p->negrita()->parrafo($comercial)->negrita(false);
        }
        $p->parrafo((string) $negocio->direccion);
        if ($negocio->distrito && ! str_contains(mb_strtoupper((string) $negocio->direccion), mb_strtoupper($negocio->distrito))) {
            $p->texto(trim($negocio->departamento.'-'.$negocio->provincia.'-'.$negocio->distrito, '-'));
        }
        if ($negocio->telefono) {
            $p->texto('Telf: '.$negocio->telefono);
        }
        $p->texto()->texto('RUC:'.$empresa->IdEmpresa)->texto(mb_strtoupper($tdodes))
            ->texto($cab->serdoc.'-'.(ltrim((string) $cab->numdoc, '0') ?: '0'))->texto();

        // Fecha y condición en una línea; documento y nombre del cliente en otra
        $p->alinear('izq')
            ->texto($juntos('Fecha: '.self::fechaEmision($cab)->format('d/m/y H:i'), 'Condición: '.$cab->estadopago))
            ->parrafo(trim($cab->ccandi.' '.$cab->ccanom));
        if ($cab->direccion && $cab->direccion !== '--') {
            $p->parrafo('Dirección: '.$cab->direccion);
        }
        if ($pedido?->mes_nom) {
            $p->texto('Mesa: '.Mesa::etiqueta($pedido->pis_nom, $pedido->mes_nom));
        }
        foreach (self::atencion($cab) as [$etiqueta, $nombre]) {
            $p->parrafo($etiqueta.': '.$nombre);
        }
        if ($cab->estadopago === 'CREDITO' && $cab->ccafve) {
            $p->texto('Vence: '.Carbon::parse($cab->ccafve)->format('d/m/Y'));
            self::cuotasTicket($p, $cab);
        }
        if (trim((string) $cab->ccaobs) !== '') {
            $p->parrafo('Obs.: '.trim($cab->ccaobs));
        }

        // Productos: nombre y debajo Cant. / UDM / P.U / Total
        $w = $ancho >= 42 ? [7, 5, 9, 9] : [6, 4, 8, 8];
        $columnas = fn (string $cant, string $udm, string $pu, string $total) => str_pad($cant, $w[0], ' ', STR_PAD_LEFT).str_pad($udm, $w[1], ' ', STR_PAD_LEFT)
            .str_pad($pu, $w[2], ' ', STR_PAD_LEFT).str_pad($total, $w[3], ' ', STR_PAD_LEFT);
        $resto = max(0, $ancho - array_sum($w));
        $p->linea()->texto(($resto >= 11 ? mb_str_pad('Descripción', $resto) : 'Desc.'.str_repeat(' ', max(0, $resto - 5))).$columnas('Cant.', 'UDM.', 'P.U', 'Total'))->linea();
        $filas = $cab->consumo ? [(object) ['cdedes' => 'POR CONSUMO', 'cdecan' => 1, 'umecod' => 'NIU', 'cdepuni' => $cab->ccaitv, 'cdevve' => $cab->ccaitv, 'series' => null]] : $detalle;
        foreach ($filas as $d) {
            $l = Descuentos::linea($d);
            $p->parrafo((string) $d->cdedes.($l->cortesia ? ' (CORTESIA)' : ''))
                ->texto(str_repeat(' ', $resto).$columnas(self::cantidad((float) $d->cdecan), (string) ($d->umecod ?: 'NIU'), $soles($l->precio), $soles($l->total)));
            if (! empty($d->series)) {
                $p->parrafo('  S/N: '.$d->series);
            }
        }
        $p->linea();

        // Medios, TOTAL grande y paga con / vuelto en una línea
        self::lineasDescuento($p, $cab, ' S/');
        foreach ($medios as $m) {
            $p->dosColumnas(($m->nom_med_pag ?? 'PAGO').' S/', $soles($m->monto));
        }
        if ($cab->ccaigv > 0) {
            $p->dosColumnas('IGV S/', $soles($cab->ccaigv));
        }
        if ((float) ($cab->icbper ?? 0) > 0) {
            $p->dosColumnas('ICBPER S/', $soles((float) $cab->icbper));
        }
        $total = $soles($cab->ccaitv);
        $p->negrita()->tamano(2, 2)->texto('TOTAL: S/'.str_repeat(' ', max(1, intdiv($ancho, 2) - 9 - mb_strlen($total))).$total)->tamano()->negrita(false);
        if ($cab->paga > 0 || $cab->vuelto > 0) {
            $p->texto($juntos('PAGA CON: S/ '.$soles($cab->paga), 'VUELTO: S/ '.$soles($cab->vuelto)));
        }
        self::extrasDelCobro($p, $cab);
        $p->parrafo('Son: '.preg_replace('/^SON\s+/i', '', NumeroLetras::convertir((float) $cab->ccaitv)));

        if ($fid = Fidelizacion::delComprobante((int) $cab->IdCpe_cabecera)) {
            $p->texto($juntos('Puntos ganados: +'.$fid['ganados'], 'Te quedan: '.$fid['saldo']));
        }

        // Pie en letra pequeña
        $chico = $p->columnasFuenteB();
        $p->alinear('centro')->fuente('b');
        if (in_array($cab->tdocod, ['01', '03', '07', '08'], true)) {
            $p->texto()->parrafo('REPRESENTACION IMPRESA DE LA '.mb_strtoupper($tdodes), $chico)->fuente()->qr(CodigoQr::texto($cab), 4)->avanzar()->fuente('b')
                ->parrafo('Consulta tu comprobante en: '.ConsultaCpe::direccion(), $chico);
        }

        if (self::leyendaAmazonia($cab)) {
            $p->parrafo('BIENES TRANSFERIDOS EN LA AMAZONIA PARA SER CONSUMIDOS EN LA MISMA. SERVICIOS PRESTADOS EN LA AMAZONIA', $chico);
        }
        $p->fuente();
        self::pie($p, $cab);
        self::firma($p);

        return $p->avanzar(3)->cortar();
    }

    /**
     * $enLinea: diseño "En una línea" (como los tickets del sistema anterior): Cant. U.M. Descrip. P.U. Total en la misma fila
     * y la descripción larga sigue debajo, en su columna. El resto es igual al clásico.
     */
    private static function ticketClasico(object $cab, object $imp, $detalle, $medios, string $tdodes, ?object $pedido, bool $enLinea = false): Escpos
    {
        $p = Escpos::para($imp);
        $ancho = $p->columnas();
        $negocio = DB::table('empresa_negocios')->where('id_empresa_negocio', $cab->id_empresa_negocio)->first();
        $empresa = DB::table('empresa')->where('IdEmpresa', $negocio->IdEmpresa)->first();
        $soles = fn ($n) => number_format((float) $n, 2);

        // Encabezado: logo, razón social grande, dirección, ubigeo, teléfono y RUC
        $logo = $negocio->logo_suc ?: $empresa->LogEmpresa;
        $p->logo($logo ? public_path($logo) : null);
        $p->alinear('centro')->negrita()->tamano(2, 2)->parrafo(trim((string) $empresa->NomEmpresa), intdiv($ancho, 2))->tamano()->negrita(false);
        if ($negocio->nombre_comercial && mb_strtoupper(preg_replace('/\s+/', ' ', $negocio->nombre_comercial)) !== mb_strtoupper(preg_replace('/\s+/', ' ', $empresa->NomEmpresa))) {
            $p->negrita()->parrafo($negocio->nombre_comercial)->negrita(false);
        }
        $p->parrafo((string) $negocio->direccion);
        if ($negocio->distrito && ! str_contains(mb_strtoupper((string) $negocio->direccion), mb_strtoupper($negocio->distrito))) {
            $p->texto(trim($negocio->departamento.'-'.$negocio->provincia.'-'.$negocio->distrito, '-'));
        }
        $p->texto();
        if ($negocio->telefono) {
            $p->texto('Telf: '.$negocio->telefono);
        }
        $p->texto('RUC:'.$empresa->IdEmpresa)
            ->texto(mb_strtoupper($tdodes))
            ->negrita()->texto($cab->serdoc.'-'.(ltrim((string) $cab->numdoc, '0') ?: '0'))->negrita(false)->texto();

        // Cliente
        $dato = fn (string $etiqueta, string $valor) => $p->parrafo(mb_str_pad($etiqueta, 13).$valor);
        $p->alinear('izq');
        $dato('Fecha:', self::fechaEmision($cab)->format('Y-m-d H:i:s'));
        $dato('RUC/DNI:', (string) $cab->ccandi);
        $dato('Cliente:', (string) $cab->ccanom);
        $dato('Dirección:', (string) ($cab->direccion ?: '--'));
        if ($pedido?->mes_nom) {
            $dato('Mesa:', Mesa::etiqueta($pedido->pis_nom, $pedido->mes_nom));
        }
        foreach (self::atencion($cab) as [$etiqueta, $nombre]) {
            $dato($etiqueta.':', $nombre);
        }
        $p->texto('Condición de Pago:   '.$cab->estadopago.($cab->estadopago === 'CREDITO' && $cab->ccafve ? ' (vence '.Carbon::parse($cab->ccafve)->format('d/m/Y').')' : ''));
        self::cuotasTicket($p, $cab);
        if (trim((string) $cab->ccaobs) !== '') {
            $dato('Observación:', trim($cab->ccaobs));
        }
        $p->texto();

        if ($enLinea) {
            self::productosEnLinea($p, $cab, $detalle);
        } else {
            self::productosClasico($p, $cab, $detalle);
        }

        // Totales
        self::lineasDescuento($p, $cab, ': S/');
        $p->dosColumnas('SUBTOTAL: S/', $soles((float) $cab->ccatvg + (float) $cab->ccatexo + (float) $cab->ccatinaf));
        if ($cab->ccaigv > 0) {
            $p->dosColumnas('IGV: S/', $soles($cab->ccaigv));
        }
        $p->dosColumnas('ICBPER: S/', $soles($cab->icbper ?? 0));
        $p->negrita()->dosColumnas('TOTAL: S/', $soles($cab->ccaitv))->negrita(false);
        foreach ($medios as $m) {
            $p->dosColumnas(($m->nom_med_pag ?? 'PAGO').': S/', $soles($m->monto));
        }
        if ($cab->paga > 0) {
            $p->dosColumnas('PAGA CON: S/', $soles($cab->paga));
        }
        if ($cab->vuelto > 0) {
            $p->dosColumnas('VUELTO: S/', $soles($cab->vuelto));
        }
        self::extrasDelCobro($p, $cab);
        $p->texto()->parrafo('Son: '.preg_replace('/^SON\s+/i', '', NumeroLetras::convertir((float) $cab->ccaitv)));

        if ($fid = Fidelizacion::delComprobante((int) $cab->IdCpe_cabecera)) {
            $p->linea()->alinear('centro')->negrita()->texto('*** TUS PUNTOS ***')->negrita(false)->alinear('izq')
                ->dosColumnas('Tenias', (string) $fid['antes']);
            if ($fid['ganados']) {
                $p->dosColumnas('Ganaste con esta compra', '+'.$fid['ganados']);
            }
            if ($fid['premio']) {
                $p->dosColumnas('Canjeaste', '-'.$fid['canjeados'])
                    ->negrita()->texto('PREMIO: '.($fid['cantidad'] ? rtrim(rtrim(number_format($fid['cantidad'], 3), '0'), '.').' x ' : '').$fid['premio'])->negrita(false);
            }
            $p->negrita()->dosColumnas('Te quedan', (string) $fid['saldo'])->negrita(false)->linea();
        }

        // Pie en letra pequeña: representación impresa, QR, consulta y Amazonía
        $chico = $p->columnasFuenteB();
        $p->alinear('centro')->fuente('b');
        if (in_array($cab->tdocod, ['01', '03', '07', '08'], true)) {
            $p->parrafo('REPRESENTACION IMPRESA DE LA '.mb_strtoupper($tdodes), $chico)->fuente()->qr(CodigoQr::texto($cab))->avanzar()->fuente('b')
                ->parrafo('Consulta tu comprobante en: '.ConsultaCpe::direccion(), $chico);
        }
        if (self::leyendaAmazonia($cab)) {
            $p->parrafo('BIENES TRANSFERIDOS EN LA AMAZONIA PARA SER CONSUMIDOS EN LA MISMA. SERVICIOS PRESTADOS EN LA AMAZONIA', $chico);
        }
        $p->fuente();
        self::pie($p, $cab);
        self::firma($p);
        $p->avanzar(3)->cortar();

        return $p;
    }

    /**
     * Texto que la sucursal puso al pie de sus comprobantes ("NO SE ACEPTAN CAMBIOS NI DEVOLUCIONES"). No va en las notas
     * de crédito y débito: ahí justo se está devolviendo.
     */
    public static function pieComprobante(object $cab): string
    {
        if (in_array($cab->tdocod ?? '', ['07', '08'], true)) {
            return '';
        }

        return trim((string) (EmpresaNegocio::find($cab->id_empresa_negocio ?? 0)?->pie_comprobante ?? ''));
    }

    private static function pie(Escpos $p, object $cab): void
    {
        if (($texto = self::pieComprobante($cab)) !== '') {
            $p->linea()->alinear('centro')->negrita()->parrafo($texto)->negrita(false)->linea();
        }
    }

    /** Línea discreta al pie del comprobante (letra pequeña): quién desarrolló el sistema */
    private static function firma(Escpos $p): void
    {
        $p->alinear('centro')->fuente('b')->parrafo((string) config('soporte.firma_comprobante'), $p->columnasFuenteB())->fuente();
    }

    /** Lo que se recibió en dólares y la propina (no es parte del comprobante: va aparte, después del vuelto) */
    private static function extrasDelCobro(Escpos $p, object $cab): void
    {
        $dolares = DB::table('venta_medio_pago')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->where('moneda', 'USD')
            ->get(['monto_usd', 'tipo_cambio']);
        if ($dolares->isNotEmpty()) {
            $p->dosColumnas('RECIBIDO EN US$', number_format((float) $dolares->sum('monto_usd'), 2))
                ->texto('T.C. '.rtrim(rtrim(number_format((float) $dolares->first()->tipo_cambio, 3), '0'), '.'));
        }
        if (($propina = Propinas::delComprobante((int) $cab->IdCpe_cabecera)) > 0) {
            $p->dosColumnas('PROPINA S/', number_format($propina, 2))->texto('(Propina voluntaria: no forma parte del comprobante)');
        }
        // Encuesta de satisfacción: QR para calificar la atención
        if ($url = Encuestas::paraTicket($cab)) {
            $p->linea()->alinear('centro')->negrita()->texto('¿QUE TAL TE ATENDIMOS?')->negrita(false)
                ->qr($url, 4)->texto('Escanea y califícanos')->alinear('izq')->linea();
        }
    }

    /** Consumo y descuento a la cuenta, y el valor de las cortesías (operaciones gratuitas) */
    private static function lineasDescuento(Escpos $p, object $cab, string $sufijo): void
    {
        $promo = (float) ($cab->promo_descuento ?? 0);
        // Por consumo: solo POR CONSUMO y el total (sin el detalle de lo consumido ni sus descuentos)
        if (! $cab->consumo && ((float) ($cab->descuento ?? 0) > 0 || $promo > 0)) {
            $p->dosColumnas('CONSUMO'.$sufijo, number_format((float) $cab->ccaitv + (float) $cab->descuento + $promo, 2));
            foreach (PromocionesVenta::delComprobante($cab) as $pr) {
                $p->dosColumnas('PROMO '.mb_strtoupper(mb_substr($pr->nombre, 0, 18)), '-'.number_format((float) $pr->ahorro, 2));
            }
            if ((float) ($cab->descuento ?? 0) > 0) {
                $p->dosColumnas('DESCUENTO'.$sufijo, '-'.number_format((float) $cab->descuento, 2));
            }
        }
        if ((float) ($cab->ccagra ?? 0) > 0) {
            $p->dosColumnas('OP. GRATUITAS'.$sufijo, number_format((float) $cab->ccagra, 2));
        }
    }

    /** Productos del clásico: nombre completo y debajo Cant. / UDM / P.U. / Total alineados a la derecha */
    private static function productosClasico(Escpos $p, object $cab, $detalle): void
    {
        $ancho = $p->columnas();
        $soles = fn ($n) => number_format((float) $n, 2);
        $w = $ancho >= 42 ? [7, 5, 9, 9] : [6, 4, 8, 8];
        $columnas = fn (string $cant, string $udm, string $pu, string $total) => str_pad($cant, $w[0], ' ', STR_PAD_LEFT).str_pad($udm, $w[1], ' ', STR_PAD_LEFT)
            .str_pad($pu, $w[2], ' ', STR_PAD_LEFT).str_pad($total, $w[3], ' ', STR_PAD_LEFT);
        $resto = max(0, $ancho - array_sum($w));
        $fila = fn (string $cant, string $udm, string $pu, string $total) => str_repeat(' ', $resto).$columnas($cant, $udm, $pu, $total);
        $p->texto(($resto >= 11 ? mb_str_pad('Descripción', $resto) : 'Desc.'.str_repeat(' ', max(0, $resto - 5))).$columnas('Cant.', 'UDM.', 'P.U.', 'Total'))->linea('_');
        if ($cab->consumo) {
            $p->texto('POR CONSUMO')->texto($fila('1.00', 'NIU', $soles($cab->ccaitv), $soles($cab->ccaitv)));
        } else {
            foreach ($detalle as $d) {
                $l = Descuentos::linea($d);
                $p->parrafo((string) $d->cdedes.($l->cortesia ? ' (CORTESIA)' : ''));
                $p->texto($fila(self::cantidad((float) $d->cdecan), (string) ($d->umecod ?: 'NIU'), $soles($l->precio), $soles($l->total)));
                if (! empty($d->series)) {
                    $p->parrafo('  S/N: '.$d->series);
                }
            }
        }
        $p->linea('_');
    }

    /** Productos en una línea: Cant. U.M. Descrip. P.U. Total; la descripción que no entra sigue debajo en su columna */
    private static function productosEnLinea(Escpos $p, object $cab, $detalle): void
    {
        $ancho = $p->columnas();
        // Anchos de Cant., U.M., P.U. y Total (con un espacio después de Cant. y de U.M.); la descripción usa el resto
        [$wc, $wu, $wp, $wt] = $ancho >= 42 ? [6, 3, 7, 9] : [5, 3, 6, 7];
        $wd = max(6, $ancho - $wc - $wu - $wp - $wt - 2);
        $fila = fn (string $c, string $u, string $d, string $pu, string $t) => str_pad($c, $wc, ' ', STR_PAD_LEFT).' '.mb_str_pad(mb_substr($u, 0, $wu), $wu).' '
            .mb_str_pad($d, $wd).str_pad($pu, $wp, ' ', STR_PAD_LEFT).str_pad($t, $wt, ' ', STR_PAD_LEFT);
        $soles = fn ($n) => number_format((float) $n, 2, '.', '');

        $filas = $cab->consumo ? [(object) ['cdedes' => 'POR CONSUMO', 'cdecan' => 1, 'umecod' => 'NIU', 'cdepuni' => $cab->ccaitv, 'cdevve' => $cab->ccaitv, 'series' => null]] : $detalle;

        // Papel de 58 mm: no entran 5 columnas; Cant. U.M. y descripción en una línea, y debajo P.U. y Total a la derecha
        if ($ancho < 42) {
            $p->linea('_')->texto(mb_str_pad('Cant U.M Descrip', $ancho - 16).str_pad('P.U.', 7, ' ', STR_PAD_LEFT).str_pad('Total', 9, ' ', STR_PAD_LEFT))->linea('_');
            foreach ($filas as $d) {
                $l = Descuentos::linea($d);
                $p->parrafo(self::cantidad((float) $d->cdecan).' '.($d->umecod ?: 'NIU').' '.trim((string) $d->cdedes).($l->cortesia ? ' (CORTESIA)' : ''))
                    ->texto(str_pad($soles($l->precio), $ancho - 9, ' ', STR_PAD_LEFT).str_pad($soles($l->total), 9, ' ', STR_PAD_LEFT));
                if (! empty($d->series)) {
                    $p->parrafo('  S/N: '.$d->series);
                }
            }
            $p->linea('_');

            return;
        }

        $p->linea('_')->texto($fila('Cant.', 'U.M', 'Descrip.', 'P.U.', 'Total'))->linea('_');
        foreach ($filas as $d) {
            $l = Descuentos::linea($d);
            $partes = explode("\n", wordwrap(trim((string) $d->cdedes).($l->cortesia ? ' (CORTESIA)' : ''), $wd - 1, "\n", true));
            $p->texto($fila(self::cantidad((float) $d->cdecan), (string) ($d->umecod ?: 'NIU'), array_shift($partes), $soles($l->precio), $soles($l->total)));
            foreach ($partes as $resto) {
                $p->texto(str_repeat(' ', $wc + $wu + 2).$resto);
            }
            if (! empty($d->series)) {
                $p->parrafo('  S/N: '.$d->series);
            }
        }
        $p->linea('_');
    }

    // ------------------------------------------------------------------ cocina / bar

    /**
     * Comanda para cocina/bar: cada línea va a la impresora de la categoría del producto.
     * $lineas: [['IdProducto', 'nombre', 'cantidad', 'observacion']], $anulacion: true = ticket de ANULACIÓN.
     */
    /** $soloEn: ids de impresoras donde sale TODA la comanda (en vez de la impresora de cada categoría) */
    public static function comanda(int $pedId, array $lineas, bool $anulacion = false, string $motivo = '', ?array $soloEn = null): int
    {
        if (! $lineas) {
            return 0;
        }
        $pedido = DB::table('pedidos as p')->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')
            ->leftJoin('pisos as pi', 'pi.pis_id', '=', 'p.pis_id')
            ->where('p.ped_id', $pedId)->first(['p.*', 'm.mes_nom', 'pi.pis_nom']);
        if (! $pedido) {
            return 0;
        }

        $destino = $pedido->ped_tip === 'Hotel' ? (string) $pedido->ped_obs
            : ($pedido->mes_nom ? ($pedido->pis_nom ? $pedido->pis_nom.' / ' : '').$pedido->mes_nom : mb_strtoupper((string) $pedido->ped_tip));

        // Delivery: los datos de entrega van en la comanda (cliente, dirección, referencia, WhatsApp y cómo paga)
        // (y las del que pidió por la carta y pasa a recoger: quién es y a qué hora)
        $porEntregar = $pedido->ped_tip === 'Delivery' || ($pedido->ped_tip === 'Llevar' && $pedido->entrega_origen === 'CARTA');
        $entrega = $porEntregar && ! $anulacion ? Delivery::lineasComanda($pedido) : [];
        $atiende = $pedido->entrega_origen === 'CARTA' ? 'PEDIDO WEB (CARTA QR)' : null;
        $promotor = $pedido->promotor_id ? DB::table('users')->where('IdUsuario', $pedido->promotor_id)->value(DB::raw("COALESCE(NULLIF(apeusu, ''), name)")) : null;
        // "Atiende" es siempre el mozo de la mesa (aunque la comanda la envíe o la cobre el cajero)
        if (! $atiende && $pedido->mozo) {
            $atiende = DB::table('users')->where('IdUsuario', $pedido->mozo)->value(DB::raw("COALESCE(NULLIF(apeusu, ''), name)"));
        }

        return self::comandaPara((int) $pedido->id_empresa_negocio, $destino, 'Pedido N° '.$pedido->ped_id, $lineas, $anulacion, $motivo, $entrega, $atiende, $promotor, $soloEn);
    }

    /** ¿La sucursal imprime las comandas recién al cobrar? (empresa_negocios.comanda_al_cobrar) */
    public static function comandaAlCobrar(int $sucursal): bool
    {
        return (bool) DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('comanda_al_cobrar');
    }

    /**
     * Guarda lo enviado a cocina para imprimirlo al cobrar. Se acumula por producto e indicación; lo que se anula
     * antes de cobrar se descuenta (no sale nunca en papel).
     *
     * @param  array<int, array{IdProducto: ?int, nombre: string, cantidad: float, observacion?: ?string}>  $nuevos
     * @param  array<int, array{IdProducto: ?int, nombre: string, cantidad: float, observacion?: ?string}>  $anulaciones
     */
    public static function guardarComandaPendiente(int $pedId, array $nuevos, array $anulaciones): void
    {
        $pendiente = json_decode((string) DB::table('pedidos')->where('ped_id', $pedId)->value('comanda_pendiente'), true) ?: [];
        foreach ($nuevos as $l) {
            // Aún no salió nada a cocina: un "(adicional)" se suma a la misma línea
            $obs = trim(str_replace('(adicional)', '', (string) ($l['observacion'] ?? '')));
            $clave = ($l['IdProducto'] ?? '').'|'.$l['nombre'].'|'.$obs;
            $pendiente[$clave] ??= ['IdProducto' => $l['IdProducto'] ?? null, 'nombre' => $l['nombre'], 'cantidad' => 0, 'observacion' => $obs];
            $pendiente[$clave]['cantidad'] = round($pendiente[$clave]['cantidad'] + (float) $l['cantidad'], 3);
        }
        foreach ($anulaciones as $a) {
            $resta = (float) $a['cantidad'];
            foreach ($pendiente as $clave => $l) {
                if ($resta <= 0 || (int) $l['IdProducto'] !== (int) ($a['IdProducto'] ?? 0)) {
                    continue;
                }
                $quita = min($resta, (float) $l['cantidad']);
                $pendiente[$clave]['cantidad'] = round($l['cantidad'] - $quita, 3);
                $resta -= $quita;
                if ($pendiente[$clave]['cantidad'] <= 0) {
                    unset($pendiente[$clave]);
                }
            }
        }
        DB::table('pedidos')->where('ped_id', $pedId)->update(['comanda_pendiente' => $pendiente ? json_encode($pendiente, JSON_UNESCAPED_UNICODE) : null]);
    }

    /**
     * Al cobrar: imprime lo que quedó guardado de la comanda y lo limpia. Devuelve cuántos tickets salieron.
     * Con barra (la de la PC donde se cobra o la del cajero) la comanda sale solo en esa barra (varias barras con sus
     * cajas); si no, en la impresora de cada categoría.
     */
    public static function imprimirComandaPendiente(int $pedId, $cajero = null): int
    {
        $pendiente = json_decode((string) DB::table('pedidos')->where('ped_id', $pedId)->value('comanda_pendiente'), true);
        if (! $pendiente) {
            return 0;
        }
        DB::table('pedidos')->where('ped_id', $pedId)->update(['comanda_pendiente' => null]);
        $sucursal = (int) DB::table('pedidos')->where('ped_id', $pedId)->value('id_empresa_negocio');

        return self::comanda($pedId, array_values($pendiente), false, '', self::destinosComandaCaja($sucursal, $cajero));
    }

    /**
     * Imprime la comanda en la impresora de la categoría de cada producto.
     * Sirve para pedidos de mesa/llevar y para ventas directas (sin pedido).
     * $soloEn: los productos que se imprimen (su categoría tiene impresora) salen todos juntos en esas impresoras.
     */
    public static function comandaPara(int $sucursal, string $destino, string $referencia, array $lineas, bool $anulacion = false, string $motivo = '',
        array $entrega = [], ?string $atiende = null, ?string $promotor = null, ?array $soloEn = null): int
    {
        if (! $lineas) {
            return 0;
        }

        // Impresora(s) de cada producto según su categoría: la principal y, si tiene, la segunda (copia en otra ticketera)
        $impresorasDe = DB::table('productos as pr')->leftJoin('categorias as c', 'c.cat_id', '=', 'pr.cat_id')
            ->whereIn('pr.IdProducto', array_filter(array_column($lineas, 'IdProducto')))
            ->get(['pr.IdProducto', 'c.impresora', 'c.impresora2'])->keyBy('IdProducto');

        $grupos = [];
        foreach ($lineas as $l) {
            $cat = $impresorasDe[$l['IdProducto']] ?? null;
            $destinos = array_unique(array_filter([(int) ($cat->impresora ?? 0), (int) ($cat->impresora2 ?? 0)]));
            foreach ($destinos && $soloEn ? $soloEn : $destinos as $idImp) {
                $grupos[$idImp][] = $l;
            }
        }

        $usuario = NombreCorto::para($sucursal, $atiende ?? Auth::user()?->apeusu);
        $promotor = NombreCorto::para($sucursal, $promotor);
        $enviados = 0;

        foreach ($grupos as $idImp => $items) {
            $imp = self::impresora($idImp, $sucursal);
            if (! $imp) {
                continue;
            }
            $p = Escpos::para($imp);
            $p->alinear('centro');
            if ($anulacion) {
                $p->negrita()->tamano(2, 2)->texto('ANULACIÓN')->tamano()->negrita(false);
            } else {
                $p->negrita()->texto('COMANDA - '.mb_strtoupper($imp->descripcion))->negrita(false);
            }
            $p->tamano(2, 2)->negrita()->texto($destino)->negrita(false)->tamano()
                ->texto($referencia.' · '.now()->format('d/m/Y H:i'))
                ->texto('Atiende: '.($usuario ?? ''));
            if ($promotor) {
                $p->negrita()->texto('Promotor: '.$promotor)->negrita(false);
            }
            $p->alinear('izq')->linea('=');
            if ($entrega) {
                foreach ($entrega as $dato) {
                    $p->negrita()->parrafo($dato)->negrita(false);
                }
                $p->linea('=');
            }

            foreach ($items as $it) {
                $cant = rtrim(rtrim(number_format($it['cantidad'], 2, '.', ''), '0'), '.');
                $p->tamano(1, 2)->negrita()->parrafo($cant.'  '.$it['nombre'])->negrita(false)->tamano();
                if (! empty($it['observacion'])) {
                    $p->parrafo('   >> '.$it['observacion']);
                }
            }
            if ($anulacion && $motivo) {
                $p->linea()->parrafo('Motivo: '.$motivo);
            }
            $p->linea('=')->avanzar(3)->cortar();

            // Cocina con «Sonar con cada comanda»: pita (o suena su timbre) una vez, al terminar de imprimir
            $sonido = ($imp->sonar_comanda ?? 0) ? Escpos::para($imp)->sonar(! $imp->abrir_cajon)->bytes() : '';
            self::encolar($imp, self::conCopias($imp, $p->bytes(), self::copias($sucursal, 'copias_comanda'), false).$sonido, $anulacion ? 'ANULACION' : 'COMANDA', $referencia.' '.$destino);
            $enviados++;
        }

        return $enviados;
    }

    // ------------------------------------------------------------------ precuenta

    public static function precuenta(int $pedId): bool
    {
        $pedido = DB::table('pedidos as p')->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')
            ->leftJoin('pisos as pi', 'pi.pis_id', '=', 'p.pis_id')->leftJoin('users as u', 'u.IdUsuario', '=', 'p.mozo')
            ->where('p.ped_id', $pedId)->first(['p.*', 'm.mes_nom', 'pi.pis_nom', 'u.apeusu as mozo_nom']);
        if (! $pedido) {
            return false;
        }
        $imp = self::impresoraCaja((int) $pedido->id_empresa_negocio);
        if (! $imp) {
            return false;
        }

        $items = DB::table('pedidos_detalle')->where('ped_id', $pedId)->where('estadoitem', '!=', 'Eliminado')->get()
            ->groupBy(fn ($d) => $d->IdProducto.'|'.$d->ped_det_pre)
            ->map(fn ($g) => (object) ['descripcion' => $g->first()->descripcion, 'precio' => (float) $g->first()->ped_det_pre,
                'cantidad' => (float) $g->sum('ped_det_can'), 'pagado' => (float) $g->sum('item_facturado')]);
        $total = round($items->sum(fn ($i) => $i->cantidad * $i->precio), 2);
        $pagado = round($items->sum(fn ($i) => $i->pagado * $i->precio), 2);

        $p = Escpos::para($imp);
        self::encabezado($p, (int) $pedido->id_empresa_negocio);
        $p->linea('=')->tamano(2, 2)->negrita()->texto('PRECUENTA')->negrita(false)->tamano()
            ->tamano(1, 2)->texto($pedido->mes_nom ? trim(($pedido->pis_nom ?? '').' / '.$pedido->mes_nom, ' /') : mb_strtoupper((string) $pedido->ped_tip))->tamano()
            ->alinear('izq')->linea('=')
            ->texto('Fecha : '.now()->format('d/m/Y H:i'))->texto('Mozo  : '.NombreCorto::para((int) $pedido->id_empresa_negocio, $pedido->mozo_nom))->texto('Pedido: '.$pedido->ped_id)->linea();
        foreach ($items as $i) {
            $p->item($i->descripcion, $i->cantidad, $i->precio, $i->cantidad * $i->precio);
        }
        $promos = PromocionesVenta::delPedido($pedId);
        $ahorro = round(array_sum(array_column($promos, 'ahorro')), 2);
        $p->linea()->negrita()->tamano(1, 2)->dosColumnas($ahorro > 0 ? 'CONSUMO S/' : 'TOTAL S/', number_format($total, 2))->tamano()->negrita(false);
        if ($pagado > 0) {
            $p->dosColumnas('YA PAGADO', '-'.number_format($pagado, 2));
        }
        foreach ($promos as $pr) {
            $p->dosColumnas('PROMO '.mb_strtoupper(mb_substr($pr['nombre'], 0, 18)), '-'.number_format($pr['ahorro'], 2));
        }
        if ($pagado > 0 || $ahorro > 0) {
            $p->negrita()->tamano(1, 2)->dosColumnas('A PAGAR S/', number_format($total - $pagado - $ahorro, 2))->tamano()->negrita(false);
        }
        $p->linea()->alinear('centro');
        // QR de pago de la empresa, pequeño: el cliente puede pagar desde la mesa
        $ruc = (string) DB::table('empresa_negocios')->where('id_empresa_negocio', $pedido->id_empresa_negocio)->value('IdEmpresa');
        if ($qr = QrPago::de($ruc, QrPago::PRECUENTA)) {
            $p->logo(public_path($qr), 260, 340)->alinear('centro')->texto('Escanea y paga');
        }
        $p->texto('*** NO VÁLIDO COMO COMPROBANTE ***')->texto('Solicite su boleta o factura')->avanzar(3)->cortar();

        self::encolar($imp, $p->bytes(), 'PRECUENTA', 'Pedido '.$pedido->ped_id);
        RevisaEsto::anotarPrecuenta((int) $pedido->ped_id, (int) $pedido->id_empresa_negocio, $total);

        return true;
    }

    /**
     * Reporte del turno de caja directo en la ticketera (sin la vista del navegador). Solo si la sucursal tiene ticketera
     * y el agente está conectado: si no, la pantalla imprime con el navegador como siempre. Devuelve la impresora o null.
     *
     * @param  array<string, mixed>  $r  el resumen de TurnoController::resumen
     * @param  array<string, float>  $denominaciones
     */
    public static function turno(Turno $turno, array $r, array $denominaciones): ?string
    {
        $sucursal = (int) $turno->id_empresa_negocio;
        $imp = self::impresoraCaja($sucursal);
        if (! $imp || $imp->tip_conex_imp === 'WINDOWS' || ! self::agenteConectado($sucursal)) {
            return null;
        }
        $soles = fn ($n) => number_format((float) $n, 2);

        $p = Escpos::para($imp);
        self::encabezado($p, $sucursal);
        $p->linea('=')->negrita()->tamano(1, 2)->texto('REPORTE DE TURNO N° '.$turno->turno)->tamano()->negrita(false)
            ->texto(trim(($turno->usuario->apeusu ?? '').' - '.$turno->estado, ' -'))->alinear('izq')->linea('=')
            ->dosColumnas('Apertura', (string) $turno->apertura?->format('d/m/Y H:i'))
            ->dosColumnas('Cierre', $turno->cierre?->format('d/m/Y H:i') ?? '-')
            ->linea()->negrita()->texto('VENTAS POR MEDIO DE PAGO')->negrita(false);
        foreach ($r['ventasPorMedio'] as $v) {
            $p->dosColumnas((string) ($v->nom_med_pag ?? 'SIN MEDIO'), $soles($v->monto));
        }
        if ($r['ventasCredito'] > 0) {
            $p->dosColumnas('CREDITO', $soles($r['ventasCredito']));
        }
        $p->negrita()->dosColumnas('TOTAL VENTAS', $soles($r['ventasTotal']))->negrita(false);
        if ($r['comprobantes']->isNotEmpty()) {
            $p->linea()->negrita()->texto('COMPROBANTES')->negrita(false);
            foreach ($r['comprobantes'] as $c) {
                $p->dosColumnas($c->tdodes.' ('.$c->cantidad.')', $soles($c->total));
            }
        }
        if ($r['movimientos']->isNotEmpty()) {
            $p->linea()->negrita()->texto('MOVIMIENTOS DE CAJA')->negrita(false);
            foreach ($r['movimientos'] as $m) {
                $p->dosColumnas(($m->estado == 'ANULADO' ? '(ANULADO) ' : '').$m->tip_caj_nom.': '.$m->mov_com,
                    ($m->tipo == 'ENTRADA' ? '+' : '-').$soles($m->importe));
            }
        }
        $p->linea()->negrita()->texto('CUADRE DE EFECTIVO')->negrita(false)
            ->dosColumnas('Fondo inicial', $soles($turno->monto))
            ->dosColumnas('(+) Ventas en efectivo', $soles($r['ventasEfectivo']));
        if ($r['dolaresSoles'] > 0) {
            $p->dosColumnas('(-) Cobrado en dolares', $soles($r['dolaresSoles']));
        }
        $p->dosColumnas('(+) Otros ingresos', $soles($r['ingresos']))->dosColumnas('(-) Egresos', $soles($r['egresos']))
            ->negrita()->dosColumnas('EFECTIVO ESPERADO', $soles($r['efectivoEsperado']));
        if ($turno->estado == 'CERRADO') {
            if ($turno->montocierre === null) {
                $p->dosColumnas('EFECTIVO CONTADO', 'NO SE CONTO');
            } else {
                $dif = round($turno->montocierre - $r['efectivoEsperado'], 2);
                $p->dosColumnas('EFECTIVO CONTADO', $soles($turno->montocierre))
                    ->dosColumnas($dif < 0 ? 'FALTANTE' : ($dif > 0 ? 'SOBRANTE' : 'CUADRE EXACTO'), $soles($dif));
            }
        }
        $p->negrita(false);
        if ($r['dolaresUsd'] > 0) {
            $p->texto('Ademas, en dolares: US$ '.$soles($r['dolaresUsd']));
        }
        if ($r['propinas']->isNotEmpty()) {
            $p->linea()->negrita()->texto('PROPINAS (PARA LOS MOZOS)')->negrita(false);
            foreach ($r['propinas'] as $pr) {
                $p->dosColumnas(($pr->nom_med_pag ?? 'PAGO').' ('.$pr->cobros.')', $soles($pr->monto));
            }
            $p->negrita()->dosColumnas('TOTAL PROPINAS', $soles($r['propinas']->sum('monto')))->negrita(false);
        }
        if ($turno->estado == 'CERRADO') {
            $conteo = collect($denominaciones)->filter(fn ($v, $campo) => $turno->$campo > 0);
            if ($conteo->isNotEmpty()) {
                $p->linea()->negrita()->texto('ARQUEO')->negrita(false);
                foreach ($conteo as $campo => $valor) {
                    $p->dosColumnas($turno->$campo.' x '.($valor < 1 ? (int) round($valor * 100).' cent.' : 'S/ '.$valor), $soles($turno->$campo * $valor));
                }
            }
            $p->texto('Mesas ocupadas: '.(int) $turno->totalocupados.' - libres: '.(int) $turno->totallibres);
        }
        $p->linea()->alinear('centro')->texto('Impreso: '.now()->format('d/m/Y H:i'))->avanzar(3)->cortar();
        self::encolar($imp, $p->bytes(), 'TURNO', 'Turno '.$turno->turno);

        return (string) $imp->descripcion;
    }

    /**
     * Recibo de un cobro (cuentas por cobrar) o de un pago (cuentas por pagar) en la impresora de caja, sin ventana.
     * Devuelve el nombre de la impresora, o null si la sucursal no tiene impresora de caja.
     */
    public static function reciboCuenta(string $tipo, int $detId, int $sucursal): ?string
    {
        $imp = self::impresoraCaja($sucursal);
        $d = CuentaController::datosRecibo($tipo, $detId, $sucursal);
        if (! $imp || ! $d) {
            return null;
        }
        $pago = $d['pago'];
        $cuenta = $d['cuenta'];
        $referencia = ($tipo === 'cobrar' ? 'Cobro ' : 'Pago ').$pago->numero_recibo;
        if ($imp->tip_conex_imp === 'WINDOWS') {
            // Impresora A4: el mismo recibo de la pantalla, en PDF
            $pdf = new Dompdf;
            $pdf->loadHtml(view('empresas.cuentas.recibo', $d + ['paraPdf' => true])->render(), 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();
            self::encolar($imp, $pdf->output(), 'RECIBO', $referencia);

            return (string) $imp->descripcion;
        }
        $soles = fn ($n) => number_format((float) $n, 2);

        $p = Escpos::para($imp);
        self::encabezado($p, $sucursal);
        $p->linea('=')->negrita()->texto($tipo === 'cobrar' ? 'RECIBO DE COBRO' : 'CONSTANCIA DE PAGO')->tamano(1, 2)->texto((string) $pago->numero_recibo)->tamano()->negrita(false)
            ->alinear('izq')->linea('=')
            ->texto('Fecha: '.Carbon::parse($pago->fec_dep)->format('d/m/Y'))
            ->parrafo($d['tx']['persona'].': '.$cuenta->persona)
            ->texto('Doc.: '.$cuenta->doc_persona)
            ->parrafo('Por: '.($d['tiposDoc'][$cuenta->tdocod] ?? '').' '.$cuenta->serie.'-'.$cuenta->numero.' ('.Carbon::parse($cuenta->fecha)->format('d/m/Y').')')
            ->linea();
        foreach ($d['medios'] as $m) {
            $p->dosColumnas((string) ($m->nom_med_pag ?? 'PAGO'), $soles($m->monto));
        }
        if ($pago->num_oper) {
            $p->texto('N° operación: '.$pago->num_oper);
        }
        $p->linea()->dosColumnas('Total del documento', $soles($cuenta->total))
            ->negrita()->tamano(1, 2)->dosColumnas($tipo === 'cobrar' ? 'RECIBIDO S/' : 'PAGADO S/', $soles($pago->abono))->tamano()->negrita(false)
            ->dosColumnas('Saldo pendiente', $soles($pago->saldo_detalle));
        if ($pago->comentario) {
            $p->linea()->parrafo((string) $pago->comentario);
        }
        $p->linea()->alinear('centro')->texto('Atendido por: '.$d['usuario'])->texto('Registrado: '.Carbon::parse($pago->fec_reg)->format('d/m/Y H:i'))
            ->avanzar(2)->texto('______________________')->texto('Firma');
        self::firma($p);
        $p->avanzar(3)->cortar();
        self::encolar($imp, $p->bytes(), 'RECIBO', $referencia);

        return (string) $imp->descripcion;
    }

    /**
     * Proforma en la impresora de caja, sin ventana (como los comprobantes): ticket en la ticketera o PDF A4 en una
     * impresora de Windows. Devuelve el nombre de la impresora, o null si la sucursal no tiene impresora de caja.
     */
    public static function proforma(int $id, int $sucursal): ?string
    {
        $imp = self::impresoraCaja($sucursal);
        $p = DB::table('proformas')->where('id_proforma', $id)->where('id_empresa_negocio', $sucursal)->first();
        if (! $imp || ! $p) {
            return null;
        }
        $detalle = DB::table('proforma_detalle')->where('id_proforma', $id)->orderBy('id_proforma_detalle')->get();
        $numero = Proformas::numero($p);
        $usuario = (string) DB::table('users')->where('IdUsuario', $p->IdUsuario)->value('apeusu');

        if ($imp->tip_conex_imp === 'WINDOWS') {
            // Impresora A4: la misma proforma de la pantalla, en PDF
            $pdf = new Dompdf;
            $pdf->loadHtml(view('empresas.proformas.imprimir', ['p' => $p, 'detalle' => $detalle, 'negocio' => EmpresaNegocio::find($sucursal),
                'empresa' => Empresa::find($p->IdEmpresa), 'usuario' => $usuario, 'formato' => 'A4', 'paraPdf' => true])->render(), 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();
            self::encolar($imp, $pdf->output(), 'PROFORMA', 'Proforma '.$numero);

            return (string) $imp->descripcion;
        }

        $p2 = Escpos::para($imp);
        self::encabezado($p2, $sucursal);
        $p2->linea('=')->negrita()->texto('PROFORMA')->tamano(1, 2)->texto($numero)->tamano()->negrita(false)->alinear('izq')->linea('=')
            ->texto('Fecha: '.Carbon::parse($p->created_at)->format('d/m/Y H:i'))
            ->parrafo('Cliente: '.$p->clinom);
        if ($p->clinum !== '00000000') {
            $p2->texto(($p->tdicod === '6' ? 'RUC' : 'Doc').': '.$p->clinum);
        }
        if ($p->clidir) {
            $p2->parrafo('Dir: '.$p->clidir);
        }
        $p2->linea();
        foreach ($detalle as $d) {
            $p2->parrafo((string) $d->descripcion)
                ->dosColumnas('  '.rtrim(rtrim(number_format((float) $d->cantidad, 3), '0'), '.').' x '.number_format((float) $d->precio, 2), number_format((float) $d->total, 2));
        }
        $p2->linea()->negrita()->tamano(1, 2)->dosColumnas('TOTAL S/', number_format((float) $p->total, 2))->tamano()->negrita(false);
        if ($p->observaciones) {
            $p2->linea()->parrafo((string) $p->observaciones);
        }
        if ($validez = Proformas::validez($p)) {
            $p2->linea()->alinear('centro')->negrita()->parrafo($validez)->negrita(false)->alinear('izq');
        }
        $p2->linea()->alinear('centro')->texto('Atendido por: '.$usuario)->texto('*** NO VÁLIDO COMO COMPROBANTE ***');
        self::firma($p2);
        $p2->avanzar(3)->cortar();
        self::encolar($imp, $p2->bytes(), 'PROFORMA', 'Proforma '.$numero);

        return (string) $imp->descripcion;
    }

    /**
     * Aviso en la impresora de caja de una reserva de pasajes hecha por internet: con quién llamar para confirmar el pago.
     * En una impresora de Windows sale el boleto en PDF. Devuelve el nombre de la impresora, o null si no hay.
     */
    public static function reservaTransporte(string $grupo, int $sucursal): ?string
    {
        $imp = self::impresoraCaja($sucursal);
        $pasajes = Transportes::boletos($sucursal, $grupo);
        if (! $imp || ! $pasajes) {
            return null;
        }
        $primero = $pasajes[0];
        if ($imp->tip_conex_imp === 'WINDOWS') {
            self::encolar($imp, (string) Transportes::boletoPdf($sucursal, $grupo), 'RESERVA', 'Reserva web '.$grupo);

            return (string) $imp->descripcion;
        }
        $p = Escpos::para($imp);
        self::encabezado($p, $sucursal);
        $p->linea('=')->negrita()->tamano(1, 2)->texto('RESERVA POR INTERNET')->tamano()->negrita(false)->alinear('izq')->linea('=')
            ->parrafo($primero->tramo)
            ->texto('Salida: '.Carbon::parse($primero->salida)->format('d/m/Y H:i'))
            ->texto('Unidad: '.$primero->unidad)->linea();
        foreach ($pasajes as $x) {
            $p->dosColumnas('ASIENTO '.$x->asiento, number_format((float) $x->precio, 2))->parrafo('  '.$x->nombre.' '.$x->doc);
        }
        $total = array_sum(array_map(fn ($x) => (float) $x->precio, $pasajes));
        $p->linea()->negrita()->tamano(1, 2)->dosColumnas('TOTAL S/', number_format($total, 2))->tamano()->negrita(false)->linea()
            ->negrita()->texto('LLAMAR: '.($primero->telefono ?: '-'))->negrita(false)
            ->texto('Paga con: '.($primero->medio_web ?: '-'))
            ->texto('Operacion: '.($primero->operacion_web ?: '-'))
            ->texto('Vence: '.($primero->reservado_hasta ? Carbon::parse($primero->reservado_hasta)->format('d/m H:i') : '-'))
            ->linea()->alinear('centro')->texto('Confirma el pago y cobra la reserva')->texto('en Venta de pasajes')
            ->avanzar(3)->cortar();
        self::encolar($imp, $p->bytes(), 'RESERVA', 'Reserva web '.$grupo);

        return (string) $imp->descripcion;
    }

    // ------------------------------------------------------------------ prueba

    /** Prueba de sonido: un papelito corto y el pitido/timbre, para saber desde lejos si la ticketera suena */
    public static function pruebaSonido(object $imp): void
    {
        $p = Escpos::para($imp);
        $p->alinear('centro')->tamano(2, 2)->texto('PRUEBA DE SONIDO')->tamano()->texto(now()->format('d/m/Y H:i:s'))
            ->texto('Si no sonó: no tiene parlante.')->texto('Conecta un timbre al puerto')->texto('del cajón (Cash Drawer).')
            ->avanzar(3)->cortar()->sonar(! $imp->abrir_cajon);
        self::encolar($imp, $p->bytes(), 'PRUEBA', 'Prueba de sonido '.$imp->descripcion);
    }

    public static function prueba(object $imp): void
    {
        if ($imp->tip_conex_imp === 'WINDOWS') {
            $pdf = new Dompdf;
            $pdf->loadHtml('<div style="font-family:DejaVu Sans; text-align:center; margin-top:80px;"><h1>PRUEBA OK</h1><p>Impresora A4: '
                .e($imp->descripcion).'</p><p>'.now()->format('d/m/Y H:i:s').'</p><p>Tildes: áéíóú ÁÉÍÓÚ ñÑ ¿? ¡!</p></div>', 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();
            self::encolar($imp, $pdf->output(), 'PRUEBA A4', 'Prueba '.$imp->descripcion);

            return;
        }

        $p = Escpos::para($imp);
        self::encabezado($p, (int) $imp->id_empresa_negocio);
        $p->linea('=')->tamano(2, 2)->negrita()->texto('PRUEBA OK')->negrita(false)->tamano()
            ->texto('Impresora: '.$imp->descripcion)->texto(now()->format('d/m/Y H:i:s'))
            ->alinear('izq')->linea()->texto('Tildes: áéíóú ÁÉÍÓÚ ñÑ ¿? ¡!')
            ->texto(mb_substr(str_repeat('1234567890', 5), 0, $p->columnas()))->dosColumnas('Izquierda', 'Derecha')->linea()
            // Para saber si la ticketera tiene la letra invertida: la normal debe llenar el ancho y la pequeña quedar más angosta
            ->texto('LETRA NORMAL (debe llegar al borde):')->texto(mb_substr(str_repeat('1234567890', 5), 0, $p->columnas()))
            ->fuente('b')->texto('LETRA PEQUENA (debe ser mas chica):')->texto(mb_substr(str_repeat('1234567890', 5), 0, $p->columnas()))->fuente()
            ->texto('Si la normal salio chica, marca «Letra invertida».')->linea()
            ->alinear('centro')->qr('https://tushpa.app')->avanzar(3)->cortar();
        if ($imp->abrir_cajon) {
            $p->abrirCajon();
        }
        self::encolar($imp, $p->bytes(), 'PRUEBA', 'Prueba '.$imp->descripcion);
    }
}

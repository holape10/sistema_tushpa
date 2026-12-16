<?php

namespace App\Support\Sunat;

use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Support\AnulacionVenta;
use App\Support\Bitacora;
use App\Support\Comprobante;
use App\Support\ConsultaPeru;
use App\Support\Contingencia;
use App\Support\CuotasCredito;
use App\Support\Notas;
use App\Support\Tenancy\Tenancy;
use App\Support\Ubigeo;
use App\Support\Unidades;
use DateTime;
use DateTimeZone;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\CdrResponse;
use Greenter\Model\Sale\Cuota;
use Greenter\Model\Sale\Detraction;
use Greenter\Model\Sale\Document;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\FormaPagos\FormaPagoCredito;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Model\Summary\Summary;
use Greenter\Model\Summary\SummaryDetail;
use Greenter\Model\Voided\Voided;
use Greenter\Model\Voided\VoidedDetail;
use Greenter\See;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\Ws\Services\WsdlProvider;
use Greenter\Zip\ZipFileDecompress;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Envío de comprobantes a SUNAT con Greenter.
 *  - Individual (sendBill): facturas, boletas, notas de crédito y débito.
 *  - Resumen diario (sendSummary + ticket): boletas y sus notas. Se pueden enviar varios resúmenes del mismo día;
 *    cada uno toma solo lo que aún no fue aceptado y lleva su propio correlativo (RC-YYYYMMDD-001, -002, ...).
 *
 * Estados en cpe_cabecera.est_sunat: PENDIENTE | ACEPTADO | OBSERVADO | RECHAZADO | ERROR | EN RESUMEN
 */
class SunatService
{
    public const TIPOS_ELECTRONICOS = ['01', '03', '07', '08'];

    public const ESTADOS_REENVIABLES = ['PENDIENTE', 'ERROR', 'RECHAZADO'];

    /** Segundos que un envío espera a que termine otro envío del mismo comprobante (las pruebas lo bajan a 0) */
    public static int $esperaEnvio = 60;

    private const MAX_POR_RESUMEN = 500;

    /** OSE Nubefact (empresa con "Tipo de envío: OSE"): el mismo XML y las mismas operaciones SOAP que SUNAT */
    public const OSE_PRODUCCION = 'https://ose.nubefact.com/ol-ti-itcpe/billService';

    public const OSE_BETA = 'https://ose-demo.nubefact.com/ol-ti-itcpe/billService';

    /** Días que SUNAT da para comunicar la baja de una factura o boleta */
    public const PLAZO_BAJA_DIAS = 7;

    private ?See $see = null;

    public function __construct(private Empresa $empresa, private EmpresaNegocio $negocio) {}

    public static function paraUsuario($user): self
    {
        $negocio = EmpresaNegocio::findOrFail($user->id_empresa_negocio);

        return new self(Empresa::findOrFail($negocio->IdEmpresa), $negocio);
    }

    public function esProduccion(): bool
    {
        return (string) $this->empresa->produccion === '1';
    }

    // ------------------------------------------------------------------ configuración

    /** ¿Envía por OSE (Nubefact) en vez de directo a SUNAT? (en las empresas antiguas se guardó como '02' o '2') */
    public function esOse(): bool
    {
        return (int) ($this->empresa->tip_env_fac_id ?? 0) === 2;
    }

    /** A dónde se mandan facturas, boletas, notas, resúmenes y bajas */
    public function endpoint(): string
    {
        if ($this->esOse()) {
            return $this->esProduccion() ? self::OSE_PRODUCCION : self::OSE_BETA;
        }

        return $this->esProduccion() ? SunatEndpoints::FE_PRODUCCION : SunatEndpoints::FE_BETA;
    }

    private function see(): See
    {
        if ($this->see) {
            return $this->see;
        }
        // OSE Nubefact: con el usuario y la clave que Nubefact le dio a la empresa (en producción y en su demo)
        if ($this->esOse() && (! $this->empresa->wsusuario || ! $this->empresa->claveSunat)) {
            throw new RuntimeException('La empresa envía por OSE: configura el usuario y la clave del OSE (Nubefact) en Mantenimiento > Empresas > Editar.');
        }

        $pem = storage_path('app/certificados/'.$this->empresa->IdEmpresa.'.pem');
        if (! is_file($pem)) {
            throw new RuntimeException('Falta el certificado digital. Súbelo en Mantenimiento > Empresas > Editar.');
        }

        $see = new See;
        // Firma SHA-256: el servidor (OpenSSL 3 en AlmaLinux 10) ya no firma con SHA-1
        $firma = new FirmaSha256;
        $firma->setCertificate(file_get_contents($pem));
        $see->getFactory()->setSigner($firma);
        if ($this->esOse()) {
            $see->setService($this->endpoint());
            $see->setClaveSOL($this->empresa->IdEmpresa, $this->empresa->wsusuario, $this->empresa->claveSunat);
        } elseif ($this->esProduccion()) {
            if (! $this->empresa->wsusuario || ! $this->empresa->claveSunat) {
                throw new RuntimeException('Configura el usuario y la clave SOL de la empresa.');
            }
            $see->setService(SunatEndpoints::FE_PRODUCCION);
            $see->setClaveSOL($this->empresa->IdEmpresa, $this->empresa->wsusuario, $this->empresa->claveSunat);
        } else {
            // Beta de SUNAT: credenciales públicas de prueba
            $see->setService(SunatEndpoints::FE_BETA);
            $see->setClaveSOL($this->empresa->IdEmpresa, 'MODDATOS', 'moddatos');
        }

        return $this->see = $see;
    }

    private const DEPARTAMENTOS = ['AMAZONAS', 'ANCASH', 'APURIMAC', 'AREQUIPA', 'AYACUCHO', 'CAJAMARCA', 'CALLAO', 'CUSCO',
        'HUANCAVELICA', 'HUANUCO', 'ICA', 'JUNIN', 'LA LIBERTAD', 'LAMBAYEQUE', 'LIMA', 'LORETO', 'MADRE DE DIOS', 'MOQUEGUA',
        'PASCO', 'PIURA', 'PUNO', 'SAN MARTIN', 'TACNA', 'TUMBES', 'UCAYALI'];

    /**
     * Si la sucursal no tiene departamento/provincia/distrito se sacan de la dirección del padrón SUNAT
     * ("JR. ... LORETO - MAYNAS - IQUITOS") y se guardan para la próxima vez. Sin esto SUNAT observa (4097/4098).
     */
    private function completarUbicacion(): void
    {
        $n = $this->negocio;
        if ($n->departamento && $n->provincia && $n->distrito) {
            return;
        }
        $partes = array_map('trim', explode(' - ', strtoupper((string) ($n->direccion ?: $this->empresa->DirEmpresa))));
        if (count($partes) < 3) {
            return;
        }
        $distrito = array_pop($partes);
        $provincia = array_pop($partes);
        $resto = ' '.implode(' - ', $partes);
        $departamento = collect(self::DEPARTAMENTOS)->first(fn ($d) => str_ends_with($resto, ' '.$d));
        if (! $departamento) {
            return;
        }

        $n->departamento = $n->departamento ?: $departamento;
        $n->provincia = $n->provincia ?: $provincia;
        $n->distrito = $n->distrito ?: $distrito;
        $n->save();
    }

    private function company(): Company
    {
        $this->completarUbicacion();
        $n = $this->negocio;
        // Los nombres oficiales del ubigeo (catálogo INEI): una letra mal escrita en el distrito de la sucursal hacía que
        // SUNAT observara cada comprobante
        $oficial = Ubigeo::partes($n->ubigeo);
        $address = (new Address)
            ->setUbigueo($n->ubigeo ?: '150101')
            ->setDepartamento($oficial['departamento'] ?? ($n->departamento ?: '-'))
            ->setProvincia($oficial['provincia'] ?? ($n->provincia ?: '-'))
            ->setDistrito($oficial['distrito'] ?? ($n->distrito ?: '-'))
            ->setUrbanizacion('-')
            ->setDireccion($n->direccion ?: $this->empresa->DirEmpresa)
            ->setCodLocal(str_pad(preg_replace('/\D/', '', (string) $n->codigofiscal) ?: '0', 4, '0', STR_PAD_LEFT));

        return (new Company)
            ->setRuc($this->empresa->IdEmpresa)
            ->setRazonSocial($this->empresa->NomEmpresa)
            ->setNombreComercial($n->nombre_comercial ?: $this->empresa->NomEmpresa)
            ->setAddress($address);
    }

    /** Carpeta de los XML y CDR de la empresa. Dos envíos a la vez pueden querer crearla juntos: al segundo le basta con que ya exista */
    public static function carpeta(string $ruc): string
    {
        $dir = storage_path('app/sunat/'.$ruc);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException('No se pudo crear la carpeta de los XML de SUNAT. Avisa a soporte.');
        }

        return $dir;
    }

    public function rutaArchivo(string $nombre, string $tipo): string
    {
        return self::carpeta((string) $this->empresa->IdEmpresa).'/'.($tipo === 'cdr' ? 'R-'.$nombre.'.zip' : $nombre.'.xml');
    }

    // ------------------------------------------------------------------ armado del comprobante

    private function construirComprobante(object $cab): Invoice|Note
    {
        $detalles = DB::table('cpe_detalle')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->get();
        if ($detalles->isEmpty()) {
            throw new RuntimeException('El comprobante no tiene detalle.');
        }

        $esNota = in_array($cab->tdocod, ['07', '08'], true);
        $doc = $esNota ? new Note : new Invoice;
        // "Por consumo": SUNAT recibe lo mismo que sale impreso, una sola línea POR CONSUMO (una por afectación de IGV);
        // las cortesías siguen aparte porque van como operación gratuita
        if (! empty($cab->consumo) && ! $esNota) {
            $aparte = fn ($d) => ! empty($d->cortesia) || (float) ($d->icbper ?? 0) > 0;
            $detalles = $detalles->reject($aparte)->groupBy(fn ($d) => (string) $d->tigcod)
                ->map(fn ($g, $afecto) => (object) ['cdecan' => 1, 'cdepve' => round($g->sum('cdepve'), 2), 'cdeigv' => round($g->sum('cdeigv'), 2),
                    'cdevve' => round($g->sum('cdevve'), 2), 'tigcod' => $afecto, 'umecod' => 'NIU', 'cdedes' => 'POR CONSUMO',
                    'procod' => 'CONSUMO', 'IdProducto' => 0, 'cortesia' => false, 'precio_lista' => null])
                ->values()->concat($detalles->filter($aparte));
        }

        $fecha = new DateTime(($cab->ccafem).' '.date('H:i:s', strtotime((string) $cab->fecha_hora)), new DateTimeZone('America/Lima'));
        // Un comprobante pasado a la fecha de hoy conserva la hora de la venta: nunca más tarde que este momento
        $ahora = new DateTime('now', new DateTimeZone('America/Lima'));
        if ($fecha > $ahora) {
            $fecha = $ahora;
        }
        $client = (new Client)
            ->setTipoDoc((string) $cab->tdicod)
            ->setNumDoc((string) $cab->ccandi)
            ->setRznSocial(mb_substr((string) $cab->ccanom, 0, 100));

        $valorVenta = round($cab->ccatvg + $cab->ccatexo + $cab->ccatinaf, 2);

        $doc->setUblVersion('2.1')
            ->setTipoDoc($cab->tdocod)
            ->setSerie($cab->serdoc)
            ->setCorrelativo((string) $cab->numdoc)
            ->setFechaEmision($fecha)
            ->setTipoMoneda($cab->moncod ?: 'PEN')
            ->setCompany($this->company())
            ->setClient($client)
            ->setMtoOperGravadas((float) $cab->ccatvg)
            ->setMtoOperExoneradas((float) $cab->ccatexo)
            ->setMtoOperInafectas((float) $cab->ccatinaf)
            ->setMtoIGV((float) $cab->ccaigv)
            ->setTotalImpuestos(round((float) $cab->ccaigv + (float) ($cab->icbper ?? 0), 2))
            ->setValorVenta($valorVenta)
            ->setSubTotal((float) $cab->ccaitv)
            ->setMtoImpVenta((float) $cab->ccaitv)
            ->setLegends([(new Legend)->setCode('1000')->setValue(NumeroLetras::convertir((float) $cab->ccaitv))]);

        if ($esNota) {
            if (! $cab->tdocod_ref || ! $cab->serie_ref || ! $cab->num_ref || ! $cab->tipnot) {
                throw new RuntimeException('La nota no tiene el documento que modifica o el motivo.');
            }
            $motivo = $cab->tdocod === '07'
                ? DB::table('tipo_nota_credito')->where('nccod', $cab->tipnot)->value('ncdes')
                : DB::table('tipo_nota_debito')->where('ndcod', $cab->tipnot)->value('nddes');
            $doc->setTipDocAfectado($cab->tdocod_ref)
                ->setNumDocfectado($cab->serie_ref.'-'.(int) $cab->num_ref)
                ->setCodMotivo($cab->tipnot)
                ->setDesMotivo(mb_substr(trim(($motivo ?? '').' '.($cab->ccaobs ?? '')), 0, 250) ?: 'NOTA');
        } else {
            $doc->setTipoOperacion($cab->topcod ?: '0101');
            $detraccion = (float) ($cab->detraccion_monto ?? 0);
            if ($detraccion > 0) {
                // SPOT: bien o servicio (catálogo 54), porcentaje, monto y la cuenta del Banco de la Nación; medio 001 = depósito en cuenta
                $doc->setTipoOperacion('1001')
                    ->setDetraccion((new Detraction)->setCodBienDetraccion((string) $cab->detraccion_codigo)->setPercent((float) $cab->detraccion_porcentaje)
                        ->setMount($detraccion)->setCtaBanco((string) $this->empresa->detraccion_cuenta)->setCodMedioPago('001'))
                    ->setLegends(array_merge($doc->getLegends(), [(new Legend)->setCode('2006')->setValue('Operación sujeta a detracción')]));
            }
            if ($cab->estadopago === 'CREDITO' && $cab->ccafve) {
                // Al crédito va el neto pendiente de pago: el total menos la detracción
                $doc->setFormaPago(new FormaPagoCredito(round((float) $cab->ccaitv - $detraccion, 2)))
                    ->setCuotas(CuotasCredito::de($cab)->map(fn ($c) => (new Cuota)->setMonto($c->monto)
                        ->setFechaPago(new DateTime($c->fecha, new DateTimeZone('America/Lima'))))->all())
                    ->setFecVencimiento(new DateTime($cab->ccafve, new DateTimeZone('America/Lima')));
            } else {
                $doc->setFormaPago(new FormaPagoContado);
            }
        }

        $porcentajeIgv = round((Comprobante::factorDe($cab) - 1) * 100, 2);
        $items = [];
        $gratuitas = 0.0;
        $igvGratuitas = 0.0;
        foreach ($detalles as $d) {
            $cant = (float) $d->cdecan ?: 1;
            $valor = (float) $d->cdepve;            // valor de venta de la línea (sin IGV)
            $igv = (float) $d->cdeigv;
            $afecto = (string) $d->tigcod ?: '20';
            // Código vigente del catálogo 03 (Caja, Taper, Porción… salen en el ticket con su nombre, pero SUNAT recibe NIU)
            $unidad = Unidades::sunat($d->umecod);

            // Cortesía: operación gratuita (no se cobra). Va con su valor referencial y, si es gravada (13), el IGV que
            // correspondería; no suma al total ni al IGV cobrado (TaxScheme 9996 GRA y leyenda 1002)
            if (! empty($d->cortesia)) {
                $referencial = round($cant * (float) $d->precio_lista, 2);
                $gravada = $afecto === '13';
                $valorRef = $gravada ? round($referencial / Comprobante::factorDe($cab), 2) : $referencial;
                $igvRef = $gravada ? round($referencial - $valorRef, 2) : 0.0;
                $gratuitas += $valorRef;
                $igvGratuitas += $igvRef;
                $items[] = (new SaleDetail)
                    ->setCodProducto($d->procod ?: 'P'.$d->IdProducto)
                    ->setUnidad($unidad)
                    ->setCantidad($cant)
                    ->setDescripcion(mb_substr((string) $d->cdedes, 0, 250))
                    ->setMtoValorUnitario(0)
                    ->setMtoValorGratuito(round($valorRef / $cant, 10))
                    ->setMtoBaseIgv($valorRef)
                    ->setPorcentajeIgv($gravada ? $porcentajeIgv : 0)
                    ->setIgv($igvRef)
                    ->setTipAfeIgv($afecto)
                    ->setTotalImpuestos($igvRef)
                    ->setMtoValorVenta($valorRef)
                    ->setMtoPrecioUnitario(0);

                continue;
            }

            $icbper = round((float) ($d->icbper ?? 0), 2);
            $item = (new SaleDetail)
                ->setCodProducto($d->procod ?: 'P'.$d->IdProducto)
                ->setUnidad($unidad)
                ->setCantidad($cant)
                ->setDescripcion(mb_substr((string) $d->cdedes, 0, 250))
                ->setMtoBaseIgv($valor)
                ->setPorcentajeIgv($afecto === '10' ? $porcentajeIgv : 0)
                ->setIgv($igv)
                ->setTipAfeIgv($afecto)
                ->setTotalImpuestos(round($igv + $icbper, 2))
                ->setMtoValorVenta($valor)
                ->setMtoValorUnitario(round($valor / $cant, 10))
                ->setMtoPrecioUnitario(round((float) $d->cdevve / $cant, 10));
            // Bolsa plástica: su ICBPER (bolsas × tasa por bolsa)
            if ($icbper > 0) {
                $item->setIcbper($icbper)->setFactorIcbper(round($icbper / ($cant * (float) ($d->cpe_det_factor ?? 1 ?: 1)), 2));
            }
            $items[] = $item;
        }
        $doc->setDetails($items);
        if ((float) ($cab->icbper ?? 0) > 0) {
            $doc->setIcbper(round((float) $cab->icbper, 2));
        }
        if ($gratuitas > 0) {
            $doc->setMtoOperGratuitas(round($gratuitas, 2))->setMtoIGVGratuitas(round($igvGratuitas, 2))
                ->setLegends(array_merge($doc->getLegends(), [(new Legend)->setCode('1002')->setValue('TRANSFERENCIA GRATUITA DE UN BIEN Y/O SERVICIO PRESTADO GRATUITAMENTE')]));
        }

        return $doc;
    }

    // ------------------------------------------------------------------ envío individual

    /** @return array{ok: bool, estado: string, codigo: ?string, mensaje: string} */
    public function enviarComprobante(int $id): array
    {
        // Un doble clic, dos pestañas o el envío programado a la vez mandaban el mismo comprobante dos veces: el segundo
        // envío recibía "ya registrado" (1033). Mientras uno se envía, el otro espera su turno y ve el estado ya resuelto.
        $candado = Cache::lock('sunat-envio:'.DB::connection()->getDatabaseName().':'.$id, 150);
        try {
            $candado->block(self::$esperaEnvio);
        } catch (LockTimeoutException) {
            throw new RuntimeException('Ese comprobante ya se está enviando. Espera un momento y actualiza la página.');
        }
        try {
            return $this->enviarUno($id);
        } finally {
            $candado->release();
        }
    }

    private function enviarUno(int $id): array
    {
        $cab = DB::table('cpe_cabecera')
            ->where('IdCpe_cabecera', $id)
            ->where('id_empresa_negocio', $this->negocio->id_empresa_negocio)
            ->first();

        if (! $cab) {
            throw new RuntimeException('Comprobante no encontrado.');
        }
        if (! in_array($cab->tdocod, self::TIPOS_ELECTRONICOS, true)) {
            throw new RuntimeException('La nota de venta es un documento interno y no se envía a SUNAT.');
        }
        // Sin estado o escrito distinto (vacío, minúsculas, con espacios) cuenta como pendiente; la contingencia antigua también
        $reenviables = Contingencia::esSerie($cab->serdoc) ? Contingencia::porEnviar() : self::ESTADOS_REENVIABLES;
        if (! in_array(mb_strtoupper(trim((string) $cab->est_sunat)) ?: 'PENDIENTE', $reenviables, true)) {
            throw new RuntimeException("El comprobante {$cab->serdoc}-{$cab->numdoc} ya está {$cab->est_sunat}.");
        }
        if ($cab->ccabaj) {
            throw new RuntimeException("El comprobante {$cab->serdoc}-{$cab->numdoc} está anulado en el sistema: ya no se envía a SUNAT.");
        }

        Certificado::exigirVigente($this->empresa);
        $doc = $this->construirComprobante($cab);
        self::carpeta((string) $this->empresa->IdEmpresa);   // antes de enviar: si falla, SUNAT aún no recibió nada
        $see = $this->see();
        $resultado = $see->send($doc);

        $xml = $see->getFactory()->getLastXml();
        if ($xml) {
            file_put_contents($this->rutaArchivo($doc->getName(), 'xml'), $xml);
        }
        $hash = $xml && preg_match('/<ds:DigestValue>([^<]+)<\/ds:DigestValue>/', $xml, $m) ? $m[1] : null;

        $r = $this->interpretar($resultado);
        if ($resultado instanceof BillResult && $resultado->getCdrZip()) {
            file_put_contents($this->rutaArchivo($doc->getName(), 'cdr'), $resultado->getCdrZip());
        }

        // 1033 = "ya fue registrado anteriormente": el primer envío sí llegó, pero la respuesta se perdió (internet).
        // Se pide a SUNAT su constancia (CDR) original; si no se puede, se toma como aceptado.
        $r = $this->resolver1033($r, $cab, $doc->getName());
        $r = $this->resolver1032($r);

        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update([
            'est_sunat' => $r['estado'],
            'ccasunrescod' => $r['codigo'],
            'ccadessun' => mb_substr($r['mensaje'], 0, 500),
            'ccaqr' => $hash ?? $cab->ccaqr,
            'enviado' => in_array($r['estado'], ['ACEPTADO', 'OBSERVADO'], true) ? 1 : 0,
        ]);

        return $r;
    }

    /** Si SUNAT respondió 1033 (ya registrado), se recupera su constancia o se toma como aceptado */
    public function resolver1033(array $r, object $cab, ?string $nombre = null): array
    {
        if ($r['ok'] || (int) preg_replace('/\D/', '', (string) $r['codigo']) !== 1033) {
            return $r;
        }

        return $this->consultarCdr($cab, $nombre) ?? ['ok' => true, 'estado' => 'ACEPTADO', 'codigo' => '1033',
            'mensaje' => 'SUNAT indica que ya fue registrado anteriormente (1033): el primer envío sí llegó. Se toma como ACEPTADO.'];
    }

    /** 1032 = SUNAT ya tiene ese número como anulado o rechazado: reenviarlo no sirve, hay que anularlo en el sistema */
    private function resolver1032(array $r): array
    {
        if ($r['ok'] || (int) preg_replace('/\D/', '', (string) $r['codigo']) !== 1032) {
            return $r;
        }

        return ['ok' => false, 'estado' => 'RECHAZADO', 'codigo' => '1032',
            'mensaje' => 'SUNAT ya tiene este número como anulado o rechazado (1032): no se puede volver a enviar. Anúlalo en el sistema y, si la venta es válida, emite un comprobante nuevo.'];
    }

    /**
     * Pide a SUNAT la constancia (CDR) de un comprobante ya enviado (servicio de consulta, solo en producción).
     *
     * @return array{ok: bool, estado: string, codigo: ?string, mensaje: string}|null null si no se pudo obtener
     */
    public function consultarCdr(object $cab, ?string $nombre = null): ?array
    {
        if (! ($this->esProduccion() || $this->esOse()) || ! $this->empresa->wsusuario || ! $this->empresa->claveSunat) {
            return null;
        }
        try {
            // OSE: la constancia se pide al mismo servicio del OSE (getStatusCdr); directo: al servicio de consulta de SUNAT
            $ws = new SoapClient($this->esOse() ? WsdlProvider::getBillPath() : WsdlProvider::getConsultPath());
            $ws->setService($this->esOse() ? $this->endpoint() : SunatEndpoints::FE_CONSULTA_CDR);
            $ws->setCredentials($this->empresa->IdEmpresa.$this->empresa->wsusuario, $this->empresa->claveSunat);
            $servicio = new ConsultCdrService;
            $servicio->setClient($ws);
            $res = $servicio->getStatusCdr($this->empresa->IdEmpresa, $cab->tdocod, $cab->serdoc, (int) $cab->numdoc);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
        if (! $res->isSuccess() || ! $res->getCdrResponse()) {
            return null;
        }
        if ($res->getCdrZip()) {
            $nombre ??= $this->empresa->IdEmpresa.'-'.$cab->tdocod.'-'.$cab->serdoc.'-'.$cab->numdoc;
            file_put_contents($this->rutaArchivo($nombre, 'cdr'), $res->getCdrZip());
        }
        $r = $this->interpretarCdr($res->getCdrResponse());
        // La constancia es de ese número, pero puede ser de otro comprobante: el cliente ya usó esa serie con otro sistema.
        // Si SUNAT lo respondió antes de que existiera esta venta, no es nuestra: ese número ya está ocupado.
        $respondido = self::fechaCdr($res->getCdrZip());
        if ($r['ok'] && $respondido && $respondido < substr((string) $cab->ccafem, 0, 10)) {
            return ['ok' => false, 'estado' => 'RECHAZADO', 'codigo' => '1033',
                'mensaje' => "SUNAT ya tiene el número {$cab->serdoc}-".(int) $cab->numdoc.' de otro comprobante (aceptado el '
                    .date('d/m/Y', strtotime($respondido)).', antes de esta venta). Ese número ya se usó: cambia la serie y emite de nuevo.'];
        }
        $r['mensaje'] = 'Constancia recuperada de '.($this->esOse() ? 'el OSE' : 'SUNAT').': '.$r['mensaje'];

        return $r;
    }

    /** Fecha (Y-m-d) en que SUNAT respondió la constancia (CDR), leída del XML dentro del zip */
    public static function fechaCdr(?string $zip): ?string
    {
        if (! $zip) {
            return null;
        }
        try {
            foreach ((new ZipFileDecompress)->decompress($zip, fn ($n) => str_ends_with(strtolower($n), '.xml')) as $archivo) {
                if (preg_match('/<cbc:ResponseDate>(\d{4}-\d{2}-\d{2})/', $archivo['content'], $m)
                    || preg_match('/<cbc:IssueDate>(\d{4}-\d{2}-\d{2})/', $archivo['content'], $m)) {
                    return $m[1];
                }
            }
        } catch (\Throwable) {
            // Zip dañado: no se puede saber la fecha
        }

        return null;
    }

    /** Traduce la respuesta de SUNAT a un estado del sistema */
    private function interpretar($resultado): array
    {
        if (! $resultado->isSuccess()) {
            $error = $resultado->getError();
            $codigo = (string) ($error?->getCode() ?? '');
            $num = (int) preg_replace('/\D/', '', $codigo);
            // 2000-3999 = rechazo (hay que corregir y reenviar); lo demás = excepción o problema de conexión (reintentar)
            $estado = ($num >= 2000 && $num < 4000) ? 'RECHAZADO' : 'ERROR';

            return ['ok' => false, 'estado' => $estado, 'codigo' => $codigo ?: null,
                'mensaje' => trim(($codigo ? "[$codigo] " : '').($error?->getMessage() ?? 'Error desconocido'))];
        }

        return $this->interpretarCdr($resultado->getCdrResponse());
    }

    private function interpretarCdr(?CdrResponse $cdr): array
    {
        if (! $cdr) {
            return ['ok' => false, 'estado' => 'ERROR', 'codigo' => null, 'mensaje' => 'SUNAT no devolvió constancia (CDR).'];
        }

        $codigo = (int) $cdr->getCode();
        $notas = $cdr->getNotes() ?: [];
        $mensaje = trim($cdr->getDescription().($notas ? ' | Observaciones: '.implode(' | ', $notas) : ''));

        $estado = match (true) {
            $codigo === 0 => $notas ? 'OBSERVADO' : 'ACEPTADO',
            $codigo >= 4000 => 'OBSERVADO',
            $codigo >= 2000 => 'RECHAZADO',
            default => 'ERROR',
        };

        return ['ok' => in_array($estado, ['ACEPTADO', 'OBSERVADO'], true), 'estado' => $estado,
            'codigo' => (string) $cdr->getCode(), 'mensaje' => $mensaje];
    }

    // ------------------------------------------------------------------ resumen diario

    /** Boletas (y notas de boletas) de una fecha que todavía deben ir en un resumen */
    public function pendientesResumen(string $fecha)
    {
        return DB::table('cpe_cabecera')
            ->where('id_empresa_negocio', $this->negocio->id_empresa_negocio)
            ->where('ccafem', $fecha)
            ->where(function ($q) {
                $q->where('tdocod', '03')
                    ->orWhere(fn ($q2) => $q2->whereIn('tdocod', ['07', '08'])->where('serdoc', 'like', 'B%'));
            })
            ->whereIn('est_sunat', self::ESTADOS_REENVIABLES)
            ->whereNull('ccabaj')
            // La boleta de contingencia (papel, serie 0001) va sola como XML, no en el resumen
            ->where('serdoc', 'not regexp', Contingencia::PATRON_SQL)
            ->orderBy('tdocod')->orderBy('serdoc')->orderBy('numdoc')
            ->get();
    }

    /** Envía uno o más resúmenes (de 500 en 500) con lo pendiente de la fecha. Devuelve los res_id creados. */
    public function enviarResumen(string $fecha): array
    {
        $docs = $this->pendientesResumen($fecha);
        if ($docs->isEmpty()) {
            throw new RuntimeException('No hay boletas pendientes de resumen para esa fecha.');
        }
        Certificado::exigirVigente($this->empresa);

        $see = $this->see();
        $creados = [];

        foreach ($docs->chunk(self::MAX_POR_RESUMEN) as $lote) {
            $hoy = now()->toDateString();

            // Correlativo del día por RUC (bloqueado para que dos usuarios no usen el mismo número)
            $resId = DB::transaction(function () use ($hoy, $fecha, $lote) {
                $ultimo = DB::table('resumenes')->where('IdEmpresa', $this->empresa->IdEmpresa)
                    ->where('res_fec_gen', $hoy)->lockForUpdate()->max('res_cor');
                // Otro sistema del mismo RUC (bd_{RUC}_2) numera desde 101: así nunca repiten el nombre del resumen en SUNAT
                $cor = max((int) $ultimo, Tenancy::desfaseResumenes()) + 1;

                return DB::table('resumenes')->insertGetId([
                    'res_fec_com' => $fecha, 'res_fec_gen' => $hoy, 'res_tip' => 'RC', 'tip_res_com' => '03',
                    'res_cor' => $cor, 'IdEmpresa' => $this->empresa->IdEmpresa,
                    'id_empresa_negocio' => $this->negocio->id_empresa_negocio,
                    'nom_arch' => $this->empresa->IdEmpresa.'-RC-'.str_replace('-', '', $hoy).'-'.str_pad((string) $cor, 3, '0', STR_PAD_LEFT),
                    'res_cant' => $lote->count(), 'res_total' => round($lote->sum('ccaitv'), 2),
                    'est_sunat' => 'GENERADO', 'IdUsuario' => Auth::id(), 'fecha_hora' => now(),
                ]);
            });

            $res = DB::table('resumenes')->where('res_id', $resId)->first();

            $detalles = $lote->map(function ($c) {
                $d = (new SummaryDetail)
                    ->setTipoDoc($c->tdocod)
                    ->setSerieNro($c->serdoc.'-'.$c->numdoc)
                    ->setEstado('1') // 1 = adicionar
                    ->setClienteTipo((string) $c->tdicod)
                    ->setClienteNro((string) $c->ccandi)
                    ->setTotal((float) $c->ccaitv)
                    ->setMtoOperGravadas((float) $c->ccatvg)
                    ->setMtoOperExoneradas((float) $c->ccatexo)
                    ->setMtoOperInafectas((float) $c->ccatinaf)
                    ->setMtoIGV((float) $c->ccaigv);
                // Bolsas plásticas de la boleta: su ICBPER
                if ((float) ($c->icbper ?? 0) > 0) {
                    $d->setMtoIcbper((float) $c->icbper);
                }
                // Cortesías de la boleta: total de operaciones gratuitas (sin IGV)
                if ((float) ($c->ccagra ?? 0) > 0) {
                    $d->setMtoOperGratuitas((float) $c->ccagra);
                }
                if (in_array($c->tdocod, ['07', '08'], true)) {
                    $d->setDocReferencia((new Document)->setTipoDoc($c->tdocod_ref)->setNroDoc($c->serie_ref.'-'.(int) $c->num_ref));
                }

                return $d;
            })->values()->all();

            $summary = (new Summary)
                // ReferenceDate (fecGeneracion) = día de las boletas; IssueDate (fecResumen) = día en que se genera el resumen
                ->setFecGeneracion(new DateTime($fecha, new DateTimeZone('America/Lima')))
                ->setFecResumen(new DateTime($res->res_fec_gen, new DateTimeZone('America/Lima')))
                ->setCorrelativo(str_pad((string) $res->res_cor, 3, '0', STR_PAD_LEFT))
                ->setCompany($this->company())
                ->setDetails($detalles);

            // Con la tasa del IGV de cada boleta en su línea (SUNAT la exige: error 2992)
            [$resultado, $xml] = ResumenXml::enviar($see, $summary, $lote->map(fn ($c) => ResumenXml::tasa($c))->values()->all());
            file_put_contents($this->rutaArchivo($summary->getName(), 'xml'), $xml);

            if (! $resultado->isSuccess()) {
                $e = $resultado->getError();
                DB::table('resumenes')->where('res_id', $resId)->update([
                    'est_sunat' => 'ERROR', 'error_code' => $e?->getCode(), 'error' => $e?->getMessage(),
                    'res_est' => trim('['.$e?->getCode().'] '.$e?->getMessage()),
                ]);
                $creados[] = $resId;

                continue;
            }

            DB::table('resumenes')->where('res_id', $resId)->update([
                'res_ticket' => $resultado->getTicket(), 'est_sunat' => 'ENVIADO', 'res_est' => 'Enviado, esperando respuesta del ticket.',
            ]);
            DB::table('cpe_cabecera')->whereIn('IdCpe_cabecera', $lote->pluck('IdCpe_cabecera'))->update([
                'res_id' => $resId, 'est_sunat' => 'EN RESUMEN', 'ccasunrescod' => null,
                'ccadessun' => 'Enviado en resumen '.$res->nom_arch,
            ]);

            $creados[] = $resId;
        }

        // SUNAT suele responder el ticket en segundos: se espera un momento y se consulta una vez
        if ($creados) {
            sleep(2);
        }
        foreach ($creados as $id) {
            $this->consultarTicket($id);
        }

        return $creados;
    }

    // ------------------------------------------------------------------ comunicación de baja

    /**
     * Da de baja ante SUNAT una factura o boleta ya aceptada (hasta 7 días después de emitida):
     *  - Factura: Comunicación de Baja (RA-YYYYMMDD-NNN).
     *  - Boleta: Resumen Diario con estado 3 = anular (RC-YYYYMMDD-NNN).
     * La venta se anula en el sistema (stock, cobros) recién cuando SUNAT acepta el ticket.
     *
     * @return array{ok: bool, estado: string, mensaje: string}
     */
    public function comunicarBaja(int $id, string $motivo): array
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)
            ->where('id_empresa_negocio', $this->negocio->id_empresa_negocio)->first();
        if (! $cab) {
            throw new RuntimeException('Comprobante no encontrado.');
        }
        if (! in_array($cab->tdocod, ['01', '03', '07', '08'], true)) {
            throw new RuntimeException('La comunicación de baja es para facturas, boletas y sus notas de crédito o débito.');
        }
        if ($cab->ccabaj) {
            throw new RuntimeException('El comprobante ya está anulado.');
        }
        if (! in_array($cab->est_sunat, ['ACEPTADO', 'OBSERVADO'], true)) {
            throw new RuntimeException("El comprobante está {$cab->est_sunat} en SUNAT: primero envíalo y, cuando esté ACEPTADO, dale de baja.");
        }
        if ($cab->res_id_baja) {
            $previo = DB::table('resumenes')->where('res_id', $cab->res_id_baja)->first();
            if ($previo && ! in_array($previo->est_sunat, ['RECHAZADO', 'ERROR'], true)) {
                throw new RuntimeException("La baja ya se envió ({$previo->nom_arch}, {$previo->est_sunat}). Consulta su ticket en Resumen diario.");
            }
        }
        $limite = now()->subDays(self::PLAZO_BAJA_DIAS)->toDateString();
        if ($cab->ccafem < $limite) {
            throw new RuntimeException('SUNAT solo acepta la baja hasta '.self::PLAZO_BAJA_DIAS.' días después de emitido el comprobante. Emite una Nota de Crédito.');
        }

        // Facturas y sus notas (serie F): comunicación de baja (RA). Boletas y sus notas (serie B): resumen diario con estado 3 (RC)
        $esFactura = $cab->tdocod === '01' || (in_array($cab->tdocod, ['07', '08'], true) && str_starts_with((string) $cab->serdoc, 'F'));
        $tipo = $esFactura ? 'RA' : 'RC';
        $hoy = now()->toDateString();
        $motivo = mb_strtoupper(mb_substr(trim($motivo), 0, 70));

        $resId = DB::transaction(function () use ($hoy, $cab, $tipo) {
            $cor = max((int) DB::table('resumenes')->where('IdEmpresa', $this->empresa->IdEmpresa)
                ->where('res_fec_gen', $hoy)->lockForUpdate()->max('res_cor'), Tenancy::desfaseResumenes()) + 1;

            return DB::table('resumenes')->insertGetId([
                'res_fec_com' => $cab->ccafem, 'res_fec_gen' => $hoy, 'res_tip' => $tipo, 'tip_res_com' => $cab->tdocod,
                'res_cor' => $cor, 'IdEmpresa' => $this->empresa->IdEmpresa, 'es_baja' => 1,
                'id_empresa_negocio' => $this->negocio->id_empresa_negocio,
                'nom_arch' => $this->empresa->IdEmpresa.'-'.$tipo.'-'.str_replace('-', '', $hoy).'-'.str_pad((string) $cor, 3, '0', STR_PAD_LEFT),
                'res_cant' => 1, 'res_total' => round((float) $cab->ccaitv, 2),
                'est_sunat' => 'GENERADO', 'IdUsuario' => Auth::id(), 'fecha_hora' => now(),
            ]);
        });
        $res = DB::table('resumenes')->where('res_id', $resId)->first();
        $correlativo = str_pad((string) $res->res_cor, 3, '0', STR_PAD_LEFT);
        $zona = new DateTimeZone('America/Lima');

        if ($esFactura) {
            $documento = (new Voided)
                ->setCorrelativo($correlativo)
                ->setFecGeneracion(new DateTime($cab->ccafem, $zona))
                ->setFecComunicacion(new DateTime($hoy, $zona))
                ->setCompany($this->company())
                ->setDetails([(new VoidedDetail)
                    ->setTipoDoc($cab->tdocod)->setSerie($cab->serdoc)->setCorrelativo((string) (int) $cab->numdoc)
                    ->setDesMotivoBaja($motivo)]);
        } else {
            $detalle = new SummaryDetail;
            if (in_array($cab->tdocod, ['07', '08'], true) && ($cab->serie_ref ?? null)) {
                // La nota de una boleta va con la boleta que modifica
                $detalle->setDocReferencia((new Document)->setTipoDoc((string) ($cab->tdocod_ref ?: '03'))->setNroDoc($cab->serie_ref.'-'.$cab->num_ref));
            }
            $documento = (new Summary)
                ->setFecGeneracion(new DateTime($cab->ccafem, $zona))
                ->setFecResumen(new DateTime($hoy, $zona))
                ->setCorrelativo($correlativo)
                ->setCompany($this->company())
                ->setDetails([$detalle
                    ->setTipoDoc($cab->tdocod)
                    ->setSerieNro($cab->serdoc.'-'.$cab->numdoc)
                    ->setEstado('3') // 3 = anular
                    ->setClienteTipo((string) $cab->tdicod)
                    ->setClienteNro((string) $cab->ccandi)
                    ->setTotal((float) $cab->ccaitv)
                    ->setMtoOperGravadas((float) $cab->ccatvg)
                    ->setMtoOperExoneradas((float) $cab->ccatexo)
                    ->setMtoOperInafectas((float) $cab->ccatinaf)
                    ->setMtoIGV((float) $cab->ccaigv)
                    ->setMtoIcbper((float) ($cab->icbper ?? 0) > 0 ? (float) $cab->icbper : null)]);
        }

        Certificado::exigirVigente($this->empresa);
        $see = $this->see();
        if ($documento instanceof Summary) {
            // Baja de una boleta por resumen: también lleva la tasa del IGV en su línea (error 2992)
            [$resultado, $xml] = ResumenXml::enviar($see, $documento, [ResumenXml::tasa($cab)]);
        } else {
            $resultado = $see->send($documento);
            $xml = $see->getFactory()->getLastXml();
        }
        if ($xml) {
            file_put_contents($this->rutaArchivo($documento->getName(), 'xml'), $xml);
        }

        if (! $resultado->isSuccess()) {
            $e = $resultado->getError();
            $mensaje = trim('['.$e?->getCode().'] '.$e?->getMessage());
            DB::table('resumenes')->where('res_id', $resId)->update([
                'est_sunat' => 'ERROR', 'error_code' => $e?->getCode(), 'error' => $e?->getMessage(), 'res_est' => $mensaje,
            ]);

            return ['ok' => false, 'estado' => 'ERROR', 'mensaje' => 'SUNAT no recibió la baja: '.$mensaje];
        }

        DB::table('resumenes')->where('res_id', $resId)->update([
            'res_ticket' => $resultado->getTicket(), 'est_sunat' => 'ENVIADO', 'res_est' => 'Enviado, esperando respuesta del ticket.',
        ]);
        // El motivo y el usuario quedan guardados: se usan al anular la venta cuando SUNAT acepte
        DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->update([
            'res_id_baja' => $resId, 'motivo_baja' => $motivo, 'IdUsuario_baja' => Auth::id(),
        ]);

        sleep(2);
        $r = $this->consultarTicket($resId);

        return match ($r['estado']) {
            'ACEPTADO' => ['ok' => true, 'estado' => 'ACEPTADO', 'mensaje' => in_array($cab->tdocod, ['07', '08'], true)
                ? "Baja aceptada por SUNAT ({$res->nom_arch}). La nota quedó anulada y el comprobante que modificaba vuelve a estar vigente."
                : "Baja aceptada por SUNAT ({$res->nom_arch}). La venta quedó anulada y el stock volvió al almacén."],
            'RECHAZADO' => ['ok' => false, 'estado' => 'RECHAZADO', 'mensaje' => 'SUNAT rechazó la baja: '.$r['mensaje']],
            default => ['ok' => true, 'estado' => 'EN PROCESO', 'mensaje' => "Baja enviada ({$res->nom_arch}). SUNAT aún la procesa: consulta el ticket en Resumen diario en unos minutos; al aceptarse se anula la venta."],
        };
    }

    /** SUNAT aceptó la baja: el comprobante queda ANULADO y la venta se anula en el sistema */
    private function aplicarBaja(object $res, array $r): void
    {
        $cabs = DB::table('cpe_cabecera')->where('res_id_baja', $res->res_id)->get();
        foreach ($cabs as $cab) {
            DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cab->IdCpe_cabecera)->update([
                'est_sunat' => 'ANULADO',
                'ccadessun' => mb_substr('Baja aceptada en '.$res->nom_arch.'. '.$r['mensaje'], 0, 500),
            ]);
            if (in_array($cab->tdocod, ['07', '08'], true)) {
                // Nota de crédito o débito: queda sin efecto (lo que devolvió al stock vuelve a salir)
                Notas::anularPorBaja($cab);
            } else {
                AnulacionVenta::anular((int) $cab->IdCpe_cabecera, (string) ($cab->motivo_baja ?: 'COMUNICACIÓN DE BAJA'),
                    $cab->IdUsuario_baja ? (int) $cab->IdUsuario_baja : null, 'BAJA SUNAT');
            }
            Bitacora::registrar('venta.baja_aceptada', "SUNAT aceptó la baja de {$cab->serdoc}-{$cab->numdoc}: la venta quedó anulada", null, [
                'usuario' => null, 'nombre' => 'SUNAT', 'sucursal' => (int) $cab->id_empresa_negocio, 'empresa' => $cab->IdEmpresa,
                'referencia' => ['venta', $cab->IdCpe_cabecera],
            ]);
        }
    }

    /**
     * Resumen trabado en SUNAT (el ticket responde "98 en proceso"): se puede liberar en cualquier momento. Se consulta el ticket una última vez y,
     * si sigue igual, se pregunta a SUNAT por cada boleta (consulta de validez). La que SUNAT tiene queda ACEPTADA; la que
     * no tiene se libera (PENDIENTE, sin resumen) para mandarla en un resumen nuevo o de forma individual.
     *
     * @return array{aceptadas: int, liberadas: int, sin_respuesta: int, mensaje: string}
     */
    public function liberarResumen(int $resId): array
    {
        $res = DB::table('resumenes')->where('res_id', $resId)->where('id_empresa_negocio', $this->negocio->id_empresa_negocio)->first();
        if (! $res || ($res->es_baja ?? 0)) {
            throw new RuntimeException('Resumen no encontrado.');
        }
        if (! in_array($res->est_sunat, ['ENVIADO', 'EN PROCESO', 'GENERADO'], true)) {
            throw new RuntimeException("El resumen {$res->nom_arch} ya está {$res->est_sunat}: no hace falta liberarlo.");
        }
        // Una última consulta del ticket: si ya respondió, no hay nada que liberar
        if ($res->res_ticket) {
            try {
                $t = $this->consultarTicket($resId);
                if (in_array($t['estado'], ['ACEPTADO', 'RECHAZADO'], true)) {
                    return ['aceptadas' => 0, 'liberadas' => 0, 'sin_respuesta' => 0, 'mensaje' => "SUNAT ya respondió el ticket: {$t['estado']}. {$t['mensaje']}"];
                }
            } catch (\Throwable) {
                // Sin respuesta del ticket: se sigue con la consulta de cada boleta
            }
        }

        $hora = now()->format('d/m/Y H:i');
        $cuenta = ['aceptadas' => 0, 'liberadas' => 0, 'sin_respuesta' => 0];
        foreach (DB::table('cpe_cabecera')->where('res_id', $resId)->whereNull('ccabaj')->get() as $c) {
            $v = ConsultaPeru::estadoCpe((string) $c->IdEmpresa, $c->tdocod, $c->serdoc, (string) (int) $c->numdoc, (string) $c->ccafem, (float) $c->ccaitv);
            if (! $v) {
                $cuenta['sin_respuesta']++;

                continue;
            }
            if (str_starts_with($v['estado'], 'ACEPTADO')) {
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $c->IdCpe_cabecera)->update([
                    'est_sunat' => 'ACEPTADO', 'enviado' => 1, 'ccadessun' => "Consultado en SUNAT el {$hora}: ACEPTADO (resumen {$res->nom_arch} sin respuesta del ticket).",
                ]);
                $cuenta['aceptadas']++;
            } elseif (str_starts_with($v['estado'], 'ANULADO')) {
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $c->IdCpe_cabecera)->update([
                    'est_sunat' => 'ANULADO', 'ccadessun' => "Consultado en SUNAT el {$hora}: ANULADO.",
                ]);
                $cuenta['aceptadas']++;
            } else {
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $c->IdCpe_cabecera)->update([
                    'est_sunat' => 'PENDIENTE', 'res_id' => null, 'enviado' => 0,
                    'ccadessun' => mb_substr("Liberado del resumen {$res->nom_arch} (SUNAT no respondió el ticket y no la tiene): envíala de nuevo.", 0, 500),
                ]);
                $cuenta['liberadas']++;
            }
        }
        $mensaje = "Revisado el {$hora}: {$cuenta['aceptadas']} ya estaban en SUNAT, {$cuenta['liberadas']} liberadas para enviar de nuevo"
            .($cuenta['sin_respuesta'] ? ", {$cuenta['sin_respuesta']} sin respuesta de la consulta (vuelve a intentar)" : '').'.';
        DB::table('resumenes')->where('res_id', $resId)->update([
            'est_sunat' => $cuenta['sin_respuesta'] ? $res->est_sunat : 'LIBERADO', 'res_est' => mb_substr($mensaje, 0, 250),
        ]);

        return $cuenta + ['mensaje' => $mensaje];
    }

    /** Consulta el ticket del resumen y actualiza el estado de las boletas que incluye */
    public function consultarTicket(int $resId): array
    {
        $res = DB::table('resumenes')->where('res_id', $resId)
            ->where('id_empresa_negocio', $this->negocio->id_empresa_negocio)->first();
        if (! $res) {
            throw new RuntimeException('Resumen no encontrado.');
        }
        // Sin ticket o con respuesta final: no se vuelve a consultar (SUNAT da error al reconsultar un ticket cerrado)
        if (! $res->res_ticket || in_array($res->est_sunat, ['ACEPTADO', 'RECHAZADO'], true)) {
            return ['estado' => $res->est_sunat, 'mensaje' => $res->res_est ?? 'Sin ticket'];
        }

        $status = $this->see()->getStatus($res->res_ticket);
        $codigoTicket = (string) $status->getCode();

        if ($codigoTicket === '98') {
            DB::table('resumenes')->where('res_id', $resId)->update([
                'res_cod_est' => '98', 'est_sunat' => 'EN PROCESO', 'res_est' => 'SUNAT aún está procesando el resumen.',
            ]);

            return ['estado' => 'EN PROCESO', 'mensaje' => 'SUNAT aún está procesando el resumen. Consulta en unos minutos.'];
        }

        if (! $status->isSuccess() && ! $status->getCdrResponse()) {
            $e = $status->getError();
            DB::table('resumenes')->where('res_id', $resId)->update([
                'res_cod_est' => $codigoTicket, 'error_code_ticket' => $e?->getCode(), 'error_ticket' => $e?->getMessage(),
                'res_est' => trim('['.$e?->getCode().'] '.$e?->getMessage()),
            ]);

            return ['estado' => $res->est_sunat, 'mensaje' => trim('['.$e?->getCode().'] '.$e?->getMessage())];
        }

        if ($status->getCdrZip()) {
            file_put_contents($this->rutaArchivo($res->nom_arch, 'cdr'), $status->getCdrZip());
        }
        $r = $this->interpretarCdr($status->getCdrResponse());

        // Comunicación de baja: el comprobante sigue ACEPTADO hasta que SUNAT acepta la baja
        if ($res->es_baja ?? 0) {
            DB::table('resumenes')->where('res_id', $resId)->update($r['ok']
                ? ['res_cod_est' => $codigoTicket, 'est_sunat' => 'ACEPTADO', 'res_est' => $r['mensaje']]
                : ['res_cod_est' => $codigoTicket, 'est_sunat' => 'RECHAZADO', 'res_est' => $r['mensaje'],
                    'error_code_ticket' => $r['codigo'], 'error_ticket' => $r['mensaje']]);
            if ($r['ok']) {
                $this->aplicarBaja($res, $r);
            } else {
                DB::table('cpe_cabecera')->where('res_id_baja', $resId)->update([
                    'res_id_baja' => null,
                    'ccadessun' => mb_substr('Baja '.$res->nom_arch.' rechazada: '.$r['mensaje'], 0, 500),
                ]);
            }

            return ['estado' => $r['ok'] ? 'ACEPTADO' : 'RECHAZADO', 'mensaje' => $r['mensaje']];
        }

        if ($r['ok']) {
            DB::table('resumenes')->where('res_id', $resId)->update([
                'res_cod_est' => $codigoTicket, 'est_sunat' => 'ACEPTADO', 'res_est' => $r['mensaje'],
            ]);
            DB::table('cpe_cabecera')->where('res_id', $resId)->update([
                'est_sunat' => $r['estado'], 'ccasunrescod' => $r['codigo'], 'enviado' => 1,
                'ccadessun' => mb_substr('Aceptado en resumen '.$res->nom_arch.'. '.$r['mensaje'], 0, 500),
            ]);
        } else {
            // Rechazado: las boletas se liberan para poder ir en un nuevo resumen
            DB::table('resumenes')->where('res_id', $resId)->update([
                'res_cod_est' => $codigoTicket, 'est_sunat' => 'RECHAZADO', 'res_est' => $r['mensaje'],
                'error_code_ticket' => $r['codigo'], 'error_ticket' => $r['mensaje'],
            ]);
            DB::table('cpe_cabecera')->where('res_id', $resId)->update([
                'est_sunat' => 'RECHAZADO', 'res_id' => null, 'ccasunrescod' => $r['codigo'],
                'ccadessun' => mb_substr('Resumen '.$res->nom_arch.' rechazado: '.$r['mensaje'], 0, 500),
            ]);
        }

        return ['estado' => $r['ok'] ? 'ACEPTADO' : 'RECHAZADO', 'mensaje' => $r['mensaje']];
    }
}

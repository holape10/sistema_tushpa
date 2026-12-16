<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\EmpresaNegocio;
use App\Models\MedioPago;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Piso;
use App\Models\ProductoPresentacion;
use App\Models\Turno;
use App\Support\Bitacora;
use App\Support\ClienteDirecciones;
use App\Support\Clinica;
use App\Support\Cocina;
use App\Support\Comprobante;
use App\Support\ConsultaPeru;
use App\Support\CreditoExcedido;
use App\Support\Creditos;
use App\Support\Cupones;
use App\Support\Descuentos;
use App\Support\Fidelizacion;
use App\Support\Impresion\Impresion;
use App\Support\MesasUnidas;
use App\Support\OpcionesPlato;
use App\Support\PromocionesVenta;
use App\Support\Propinas;
use App\Support\VentaDirecta;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CobroController extends Controller
{
    // Se mantiene aquí porque SunatService lo usa; el valor vive en Comprobante

    private function autorizar(): void
    {
        abort_unless(Auth::user()->puedeCobrar(), 403, 'Solo Administrador o Caja pueden cobrar.');
    }

    private function itemsPendientes(int $pedId)
    {
        return PedidoDetalle::where('ped_id', $pedId)
            ->where('estadoitem', '!=', 'Eliminado')
            ->whereRaw('(ped_det_can - IFNULL(item_facturado, 0)) > 0')
            ->orderBy('ped_det_id')
            ->get();
    }

    /**
     * Agrupa las líneas pendientes por producto y precio: una sola línea por producto en el cobro y en el comprobante.
     * Cada grupo guarda sus líneas originales para repartir lo cobrado (item_facturado).
     */
    private function agrupar($items)
    {
        return $items->groupBy(fn ($d) => $d->IdProducto.'|'.$d->id_presentacion.'|'.substr(md5((string) $d->opciones), 0, 8).'|'.number_format((float) $d->ped_det_pre, 2, '.', ''))
            ->map(function ($lineas, $clave) {
                $primera = $lineas->first();

                return (object) [
                    'clave' => $clave,
                    'IdProducto' => $primera->IdProducto,
                    'id_presentacion' => $primera->id_presentacion,
                    'opciones' => $primera->opciones,
                    'opciones_texto' => OpcionesPlato::texto($primera->opciones),
                    'descripcion' => $primera->descripcion,
                    'ped_det_pre' => (float) $primera->ped_det_pre,
                    'item_obs' => $lineas->pluck('item_obs')->filter()->unique()->implode(' / '),
                    'cantidad_pendiente' => round($lineas->sum(fn ($d) => $d->ped_det_can - $d->item_facturado), 2),
                    'lineas' => $lineas,
                ];
            })->values();
    }

    /** A dónde vuelve el cajero: las habitaciones si es hotel, si no las mesas */
    private function volver(?Pedido $pedido): string
    {
        return match ($pedido?->ped_tip) {
            'Hotel' => route('hotel.index'),
            'Clinica' => route('clinica.agenda'),
            default => route('comandas.seleccion'),
        };
    }

    public function separadas($ped_id)
    {
        return $this->cobrar($ped_id, true);
    }

    public function cobrar($ped_id, bool $separadas = false)
    {
        $this->autorizar();
        $user = Auth::user();

        $turno = Turno::abiertoDe($user);
        if (! $turno) {
            return redirect()->route('turnos.index')->with('error', 'Debes aperturar tu turno antes de cobrar.');
        }

        $pedido = Pedido::where('ped_id', $ped_id)
            ->where('ped_est', 'Aperturado')
            ->where('id_empresa_negocio', $user->id_empresa_negocio)
            ->first();

        if (! $pedido) {
            return redirect()->route('comandas.seleccion');
        }
        $volver = $this->volver($pedido);

        $detalle = $this->agrupar($this->itemsPendientes($pedido->ped_id));
        if ($detalle->isEmpty()) {
            return redirect($volver)->with('error', 'El pedido no tiene productos pendientes de cobro.');
        }

        $total = round($detalle->sum(fn ($d) => $d->cantidad_pendiente * $d->ped_det_pre), 2);
        // Lo ya cobrado en cuentas separadas anteriores
        $cuentasPrevias = DB::table('cpe_cabecera')->where('ped_id', $pedido->ped_id)->whereNull('ccabaj')
            ->orderBy('IdCpe_cabecera')->get(['IdCpe_cabecera', 'serdoc', 'numdoc', 'ccanom', 'ccaitv']);

        $comprobantes = DB::table('tipo_documento')->where('caja', 1)->get();
        $documentos = DB::table('tipo_documento_identidad')->orderBy('orden')->get();
        $estadopagos = DB::table('credito_dias')->where('id_empresa_negocio', $user->id_empresa_negocio)->get();
        $mediospagos = MedioPago::where('id_empresa_negocio', $user->id_empresa_negocio)->get();
        $negocio = EmpresaNegocio::find($user->id_empresa_negocio);
        $mesa = $pedido->mes_id ? Mesa::find($pedido->mes_id) : null;
        $piso = $pedido->pis_id ? Piso::find($pedido->pis_id) : null;

        $promotores = ComandasController::promotores((int) $user->id_empresa_negocio);
        $mozos = ComandasController::mozos((int) $user->id_empresa_negocio);

        return view('empresas.cobros.cobrar', compact(
            'pedido', 'detalle', 'total', 'comprobantes', 'documentos',
            'estadopagos', 'mediospagos', 'negocio', 'mesa', 'piso', 'turno', 'separadas', 'cuentasPrevias', 'volver', 'promotores', 'mozos'
        ) + ['descuentos' => Descuentos::config((int) $user->id_empresa_negocio), 'promos' => $this->promosPara($pedido->ped_tip, $pedido->fecha_hora)]);
    }

    /**
     * Punto de venta desde Comandas: venta directa (sin mesa) con la misma pantalla del cobro de mesa.
     * Emite con VentaDirecta, igual que los otros puntos de venta, y usa la afectación de IGV de la sucursal.
     */
    public function directa()
    {
        $this->autorizar();
        $user = Auth::user();

        $turno = Turno::abiertoDe($user);
        if (! $turno) {
            return redirect()->route('turnos.index')->with('error', 'Debes aperturar tu turno antes de vender.');
        }

        return view('empresas.cobros.cobrar', [
            'directa' => true, 'separadas' => false,
            'volver' => request('desde') === 'hotel' ? route('hotel.index') : route('comandas.seleccion'), 'pedido' => null, 'detalle' => collect(), 'total' => 0,
            'cuentasPrevias' => collect(), 'mesa' => null, 'piso' => null, 'turno' => $turno,
            'promotores' => ComandasController::promotores((int) $user->id_empresa_negocio),
            'mozos' => ComandasController::mozos((int) $user->id_empresa_negocio),
            'descuentos' => Descuentos::config((int) $user->id_empresa_negocio), 'promos' => $this->promosPara('PVCOMANDA', null),
            'comprobantes' => DB::table('tipo_documento')->where('caja', 1)->get(),
            'documentos' => DB::table('tipo_documento_identidad')->orderBy('orden')->get(),
            'estadopagos' => DB::table('credito_dias')->where('id_empresa_negocio', $user->id_empresa_negocio)->get(),
            'mediospagos' => MedioPago::where('id_empresa_negocio', $user->id_empresa_negocio)->get(),
            'negocio' => EmpresaNegocio::find($user->id_empresa_negocio),
            'categorias' => DB::table('categorias')->where('id_empresa_negocio', $user->id_empresa_negocio)->where('visible', 1)->get(),
        ]);
    }

    /**
     * El administrador cambia el precio de un producto al cobrar (adelantos de la clínica, un precio mal puesto).
     * Solo lo que aún no se cobró en parte; en la clínica, la sesión del tratamiento queda con el monto nuevo.
     *
     * @param  array<string, float|string>  $precios  [clave de la pantalla => precio nuevo]
     * @return array<string, string> clave de antes => clave nueva
     */
    private function cambiarPrecios(Pedido $pedido, $items, array $precios): array
    {
        $claves = [];
        $cambios = [];
        foreach ($this->agrupar($items) as $g) {
            if (! isset($precios[$g->clave])) {
                continue;
            }
            $nuevo = round((float) $precios[$g->clave], 2);
            if (abs($nuevo - (float) $g->ped_det_pre) < 0.001) {
                continue;
            }
            if ($g->lineas->contains(fn ($l) => (float) $l->item_facturado > 0)) {
                throw new \RuntimeException("De {$g->descripcion} ya se cobró una parte: su precio se cambia en la comanda.");
            }
            PedidoDetalle::whereIn('ped_det_id', $g->lineas->pluck('ped_det_id'))->update(['ped_det_pre' => $nuevo]);
            $cambios[] = [$g->descripcion, number_format((float) $g->ped_det_pre, 2, '.', ''), number_format($nuevo, 2, '.', '')];
            $claves[$g->clave] = preg_replace('/\|[^|]*$/', '|'.number_format($nuevo, 2, '.', ''), $g->clave);
        }
        if (! $claves) {
            return [];
        }
        Bitacora::registrar('venta.precio', 'Cambió el precio de '.count($cambios).' producto(s) al cobrar el pedido N° '.$pedido->ped_id, null, [
            'referencia' => ['pedido', $pedido->ped_id], 'alerta' => collect($cambios)->contains(fn ($c) => (float) $c[2] < (float) $c[1]),
            'datos' => ['precios' => $cambios],
        ]);
        $total = (float) PedidoDetalle::where('ped_id', $pedido->ped_id)->where('estadoitem', '!=', 'Eliminado')->sum(DB::raw('ped_det_can * ped_det_pre'));
        $pedido->update(['ped_tot' => round($total, 2)]);
        // Adelanto de un tratamiento de la clínica: la sesión queda con lo que de verdad se cobra (y el saldo se recalcula)
        if ($pedido->ped_tip === 'Clinica') {
            Clinica::ajustarAdelanto((int) $pedido->ped_id, $total);
        }

        return $claves;
    }

    /** Promociones que la pantalla de cobro muestra antes de cobrar (al registrar se vuelven a calcular en el servidor) */
    private function promosPara(?string $origen, mixed $abierto): array
    {
        if (! in_array(mb_strtoupper((string) $origen), PromocionesVenta::ORIGENES, true)) {
            return [];
        }

        return PromocionesVenta::paraPantalla(PromocionesVenta::vigentes((int) Auth::user()->id_empresa_negocio,
            array_filter([now(), $abierto ? Carbon::parse($abierto) : null])));
    }

    /**
     * Cada intento de cobro trae una clave única (la pantalla la crea al abrirse y después de cada venta).
     * Si la misma clave llega dos veces (doble clic, doble toque, reintento de la red), la segunda no se registra.
     */
    private function claveCobroRepetida(Request $request): bool
    {
        $clave = (string) $request->input('clave_cobro');
        if (! preg_match('/^[A-Za-z0-9-]{8,64}$/', $clave)) {
            return false;
        }

        return ! Cache::add('cobro:'.Auth::id().':'.$clave, 1, now()->addMinutes(10));
    }

    /** Promotor que eligió el cajero (solo usuarios con rol Promotor de la sucursal); null = ninguno */
    private function promotorElegido(Request $request): ?int
    {
        $id = (int) $request->input('promotor_id');

        return $id && ComandasController::promotores((int) Auth::user()->id_empresa_negocio)->contains('IdUsuario', $id) ? $id : null;
    }

    /** Mozo que eligió el cajero (solo usuarios con rol Mozo de la sucursal); null = ninguno */
    private function mozoElegido(Request $request): ?int
    {
        $id = (int) $request->input('mozo_id');

        return $id && ComandasController::mozos((int) Auth::user()->id_empresa_negocio)->contains('IdUsuario', $id) ? $id : null;
    }

    private function liberarClaveCobro(Request $request): void
    {
        Cache::forget('cobro:'.Auth::id().':'.(string) $request->input('clave_cobro'));
    }

    public function registrarDirecta(Request $request)
    {
        $this->autorizar();
        $user = Auth::user();
        $datos = $request->validate(VentaDirecta::REGLAS + [
            'items.*.observacion' => 'nullable|string|max:100',
            'enviar_cocina' => 'nullable|boolean',
            'imprimir' => 'nullable|boolean',
        ], VentaDirecta::MENSAJES, VentaDirecta::NOMBRES);
        if ($this->claveCobroRepetida($request)) {
            return response()->json(['estado' => 'duplicado', 'mensaje' => 'Esta venta ya se está registrando (doble clic). No se registró otra vez.']);
        }

        try {
            $cabId = VentaDirecta::registrar($user, $datos, 'PVCOMANDA');
            if ($promotor = $this->promotorElegido($request)) {
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->update(['promotor_id' => $promotor]);
            }
            if ($mozo = $this->mozoElegido($request)) {
                DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->update(['mozo' => $mozo, 'IdUsuario_ven' => $mozo]);
            }
        } catch (\RuntimeException $e) {
            $this->liberarClaveCobro($request);

            return response()->json(['estado' => 'error', 'mensaje' => $e->getMessage()]
                + ($e instanceof CreditoExcedido && Auth::user()->esAdmin() ? ['credito_excedido' => true] : []));
        } catch (\Throwable $e) {
            $this->liberarClaveCobro($request);
            report($e);

            return response()->json(['estado' => 'error', 'mensaje' => config('app.debug') ? $e->getMessage() : 'Error al registrar la venta.']);
        }

        $respuesta = VentaDirecta::respuesta($cabId);

        // Platos a cocina (pantalla y comanda impresa), con el número del comprobante como referencia
        if ($request->boolean('enviar_cocina')) {
            try {
                $nombres = DB::table('productos')->whereIn('IdProducto', collect($datos['items'])->pluck('id')->filter())->pluck('pronom', 'IdProducto');
                $presentaciones = ProductoPresentacion::whereIn('id_presentacion', collect($datos['items'])->pluck('presentacion')->filter())->pluck('nombre', 'id_presentacion');
                $lineas = collect($datos['items'])->filter(fn ($i) => ! empty($i['id']))->map(fn ($i) => [
                    'IdProducto' => (int) $i['id'], 'cantidad' => (float) $i['cantidad'],
                    'nombre' => ($nombres[$i['id']] ?? '').(isset($presentaciones[$i['presentacion'] ?? 0]) ? ' - '.$presentaciones[$i['presentacion']] : ''),
                    'observacion' => $i['observacion'] ?? null,
                ])->values()->all();
                $destino = 'PUNTO DE VENTA';
                // "Atiende": el mozo que eligió el cajero (si no, el cajero)
                $mozo = $this->mozoElegido($request);
                $atiende = $mozo ? DB::table('users')->where('IdUsuario', $mozo)->value(DB::raw("COALESCE(NULLIF(apeusu, ''), name)")) : null;
                Impresion::comandaPara($user->id_empresa_negocio, $destino, $respuesta['numero'], $lineas, atiende: $atiende,
                    soloEn: Impresion::destinosComandaCaja((int) $user->id_empresa_negocio, $user));
                Cocina::registrarDirecta($user->id_empresa_negocio, $destino.' '.$respuesta['numero'], $lineas, $atiende);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Comprobante directo a la impresora; si el agente no está conectado, la pantalla lo imprime con el navegador
        $impreso = false;
        if ($request->boolean('imprimir')) {
            try {
                $impreso = Impresion::comprobante($cabId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json($respuesta + ['impreso' => $impreso]);
    }

    /** El cajero escribe un cupón: si vale para esta cuenta, cuánto descuenta (al cobrar se vuelve a revisar) */
    public function cupon(Request $request)
    {
        $this->autorizar();
        $d = $request->validate(['codigo' => 'required|string|max:30', 'total' => 'required|numeric|min:0']);
        try {
            $cupon = Cupones::vigente((int) Auth::user()->id_empresa_negocio, $d['codigo'], round((float) $d['total'], 2));
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()]);
        }

        return response()->json(['ok' => true, 'codigo' => $cupon->codigo, 'tipo' => $cupon->tipo, 'valor' => (float) $cupon->valor,
            'monto' => Cupones::monto($cupon, round((float) $d['total'], 2)),
            'mensaje' => 'Cupón '.$cupon->codigo.': '.Cupones::texto($cupon).' de descuento'.($cupon->descripcion ? ' · '.$cupon->descripcion : '')]);
    }

    /** Búsqueda predictiva de clientes por nombre o número de documento (solo la BD propia) */
    public function sugerirClientes(Request $request)
    {
        $q = trim((string) $request->get('q'));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $clientes = Cliente::where('rucemp', Auth::user()->IdEmpresa)
            ->where('clinum', '!=', '00000000')
            ->where(fn ($w) => $w->where('clinom', 'like', '%'.$q.'%')->orWhere('clinum', 'like', $q.'%'))
            ->orderByRaw('clinom LIKE ? DESC', [$q.'%']) // primero los que empiezan con lo escrito
            ->orderBy('clinom')
            ->limit(10)
            ->get(['clinum', 'clinom', 'clidir', 'clicor', 'telefono', 'tdicod', 'fecha_nac', ...(Schema::hasColumn('cliente', 'lista_precio') ? ['lista_precio'] : [])]);

        return response()->json($clientes->map(fn ($c) => [
            'num' => $c->clinum, 'nom' => $c->clinom, 'dir' => $c->clidir, 'cor' => $c->clicor,
            'tel' => $c->telefono, 'tdicod' => $c->tdicod, 'nac' => $c->fecha_nac, 'lista' => $c->lista_precio ?? null,
        ]));
    }

    public function buscarCliente($doc)
    {
        $user = Auth::user();
        $doc = trim($doc);

        $cli = Cliente::where('clinum', $doc)->where('rucemp', $user->IdEmpresa)->first();
        if ($cli) {
            return response()->json([
                'nom' => $cli->clinom, 'dir' => $cli->clidir, 'tdicod' => $cli->tdicod,
                'cor' => $cli->clicor, 'tel' => $cli->telefono, 'nac' => $cli->fecha_nac, 'lista' => $cli->lista_precio ?? null,
                // Lo que debe y su límite de crédito (la caja lo muestra si debe algo o tiene límite)
                'credito' => Creditos::estado((string) $user->IdEmpresa, (string) $cli->clinum),
                // Todas sus direcciones (cliente con varias sucursales) para elegir en el comprobante
                'dirs' => ClienteDirecciones::de($cli->clicod, $cli->clidir),
            ]);
        }

        // RUC y DNI: el padrón de SUNAT propio y, de respaldo, apiperu.dev
        if ($r = ConsultaPeru::ruc($doc)) {
            return response()->json(['nom' => $r['nombre'], 'dir' => $r['direccion'], 'tdicod' => '6']);
        }
        if ($r = ConsultaPeru::dni($doc)) {
            return response()->json(['nom' => $r['nombre'], 'dir' => '', 'tdicod' => '1']);
        }

        return response()->json(['error' => 'No se encontró el documento. Ingresa los datos manualmente.']);
    }

    public function registrar(Request $request)
    {
        $this->autorizar();

        $request->validate([
            'ped_id' => 'required|integer',
            'tdocod' => 'required|in:01,03,13',
            'estadopago' => 'required|integer',
            'fecEmi' => 'required|date',
            'tdicod' => 'required|string|size:1',
            'clinum' => 'required|string|max:15',
            'clinom' => 'required|string|max:120',
            'cortesias' => 'nullable|array|max:200',
            'cortesias.*.cantidad' => 'nullable|numeric|min:0|max:99999',
            'cortesias.*.motivo' => 'nullable|string|max:80',
            'descuento_tipo' => 'nullable|in:S,P',
            'descuento_valor' => 'nullable|numeric|min:0|max:999999',
            'descuento_motivo' => 'nullable|string|max:80',
            'clave_admin' => 'nullable|string|max:100',
            'cupon' => 'nullable|string|max:30',
            'propina' => 'nullable|numeric|min:0|max:'.Propinas::MAXIMO,
            'propina_medio' => 'nullable|integer',
            'usd_med_pag' => 'nullable|array|max:10',
            'usd_med_pag.*' => 'nullable|boolean',
            'precios' => 'nullable|array|max:200',
            'precios.*' => 'numeric|min:0.01|max:999999',
        ], [], [
            'clinum' => 'DNI / RUC', 'clinom' => 'Nombre o razón social', 'fecEmi' => 'Fecha de emisión', 'precios.*' => 'precio',
        ]);

        $user = Auth::user();
        if ($this->claveCobroRepetida($request)) {
            return response()->json(['estado' => 'duplicado', 'mensaje' => 'Este cobro ya se está registrando (doble clic). No se registró otra vez.']);
        }

        try {
            $cabId = DB::transaction(function () use ($request, $user) {
                $tdocod = $request->tdocod;

                // Sin turno abierto no se cobra: toda venta queda amarrada a un turno de caja
                $turno = Turno::where('IdUsuario', $user->IdUsuario)
                    ->where('id_empresa_negocio', $user->id_empresa_negocio)
                    ->where('estado', 'ABIERTO')->lockForUpdate()->first();
                if (! $turno) {
                    throw new \RuntimeException('Debes aperturar tu turno antes de cobrar.');
                }

                $pedido = Pedido::where('ped_id', $request->ped_id)
                    ->where('ped_est', 'Aperturado')
                    ->where('id_empresa_negocio', $user->id_empresa_negocio)
                    ->lockForUpdate()->first();

                if (! $pedido) {
                    throw new \RuntimeException('El pedido ya fue cobrado o no existe.');
                }

                $promotor = $request->has('promotor_id') ? $this->promotorElegido($request) : ($pedido->promotor_id ? (int) $pedido->promotor_id : null);
                if ($request->has('promotor_id') && (int) $pedido->promotor_id !== (int) $promotor) {
                    $pedido->update(['promotor_id' => $promotor]);
                }

                // El cajero puede corregir el mozo que atendió (vacío = se queda el del pedido)
                if ($mozo = $this->mozoElegido($request)) {
                    if ((int) $pedido->mozo !== $mozo) {
                        $pedido->update(['mozo' => $mozo]);
                    }
                }

                $items = $this->itemsPendientes($pedido->ped_id);
                if ($items->isEmpty()) {
                    throw new \RuntimeException('El pedido no tiene ítems pendientes de cobro.');
                }

                // ---- El administrador cambia el precio ahí mismo (las claves de la pantalla llevan el precio: se traducen) ----
                $claves = [];
                if ($user->esAdmin() && $request->filled('precios')) {
                    $claves = $this->cambiarPrecios($pedido, $items, (array) $request->input('precios'));
                    $items = $this->itemsPendientes($pedido->ped_id);
                }
                $traducir = fn ($lista) => is_array($lista) ? collect($lista)->mapWithKeys(fn ($v, $k) => [$claves[$k] ?? $k => $v])->all() : $lista;

                // ---- Qué se cobra: todo lo pendiente, o solo lo elegido (cuentas separadas) ----
                $seleccion = $traducir($request->input('separadas')); // [clave => cantidad] o null = todo
                $aCobrar = collect();
                foreach ($this->agrupar($items) as $g) {
                    $cant = $seleccion === null ? $g->cantidad_pendiente : round((float) ($seleccion[$g->clave] ?? 0), 2);
                    if ($cant <= 0) {
                        continue;
                    }
                    if ($cant > $g->cantidad_pendiente + 0.001) {
                        throw new \RuntimeException("De {$g->descripcion} solo quedan {$g->cantidad_pendiente} por cobrar. Actualiza la pantalla.");
                    }
                    $g->cantidad_cobrar = $cant;
                    $aCobrar->push($g);
                }
                if ($aCobrar->isEmpty()) {
                    throw new \RuntimeException('Elige al menos un producto para esta cuenta.');
                }

                // ---- Comprobante: cliente, serie, totales, medios de pago, detalle y kardex ----
                // Presentación (TORTA ENTERA = 8 tajadas): del stock salen cantidad x factor unidades base
                $presentaciones = ProductoPresentacion::whereIn('id_presentacion', $aCobrar->pluck('id_presentacion')->filter())->get()->keyBy('id_presentacion');
                // Cortesías: de cada producto, cuántos van gratis y por qué ({clave: {cantidad, motivo}})
                $cortesias = (array) $traducir((array) $request->input('cortesias', []));
                $lineas = [];
                foreach ($aCobrar as $g) {
                    $base = [
                        'IdProducto' => $g->IdProducto, 'descripcion' => $g->descripcion, 'precio' => (float) $g->ped_det_pre,
                        'factor' => (float) ($presentaciones[$g->id_presentacion]->factor ?? 1),
                        'umecod' => $presentaciones[$g->id_presentacion]->umecod ?? null,
                        'opciones' => OpcionesPlato::kardexDe($g->opciones),
                    ];
                    $gratis = round(min((float) ($cortesias[$g->clave]['cantidad'] ?? 0), (float) $g->cantidad_cobrar), 2);
                    if ($gratis > 0) {
                        $lineas[] = $base + ['cantidad' => $gratis, 'cortesia' => true, 'motivo' => $cortesias[$g->clave]['motivo'] ?? null];
                    }
                    if ($g->cantidad_cobrar - $gratis > 0.0001) {
                        $lineas[] = $base + ['cantidad' => round($g->cantidad_cobrar - $gratis, 2)];
                    }
                }
                // Nunca un comprobante en cero (salvo que todo sea cortesía: va como operación gratuita)
                $aCobrarTotal = round(collect($lineas)->filter(fn ($l) => empty($l['cortesia']))->sum(fn ($l) => $l['cantidad'] * $l['precio']), 2);
                if ($aCobrarTotal <= 0 && ! collect($lineas)->contains(fn ($l) => ! empty($l['cortesia']))) {
                    throw new \RuntimeException('El total a cobrar es S/ 0.00: no se emite un comprobante en cero. Revisa los precios del pedido.');
                }

                $cabId = Comprobante::emitir($user, $turno, $request->all(), $lineas, [
                    'ped_id' => $pedido->ped_id, 'ped_tip' => $pedido->ped_tip,
                    'pis_id' => $pedido->pis_id, 'mes_id' => $pedido->mes_id, 'mozo' => $pedido->mozo,
                    'IdUsuario_ven' => $pedido->mozo, 'promotor_id' => $promotor,
                ]);

                // Lo cobrado se reparte entre las líneas originales de cada producto
                foreach ($aCobrar as $it) {
                    $resta = (float) $it->cantidad_cobrar;
                    foreach ($it->lineas as $linea) {
                        if ($resta <= 0) {
                            break;
                        }
                        $toma = min($resta, (float) $linea->ped_det_can - (float) $linea->item_facturado);
                        if ($toma > 0) {
                            PedidoDetalle::where('ped_det_id', $linea->ped_det_id)->increment('item_facturado', $toma);
                            $resta = round($resta - $toma, 2);
                        }
                    }
                }

                // ---- Cerrar pedido y liberar mesa (solo cuando ya no queda nada por cobrar) ----
                // En hotel el pedido sigue abierto hasta "Dar salida": el huésped puede pagar al entrar y seguir pidiendo
                if ($pedido->ped_tip !== 'Hotel' && $this->itemsPendientes($pedido->ped_id)->isEmpty()) {
                    $pedido->update(['ped_est' => 'Cerrado', 'fecha_hora_modificacion' => now()]);
                    if ($pedido->mes_id) {
                        Mesa::where('mes_id', $pedido->mes_id)->update(['mes_est' => 'Libre']);
                    }
                    MesasUnidas::liberar($pedido->ped_id);
                } else {
                    $pedido->update(['fecha_hora_modificacion' => now()]);
                }

                return $cabId;
            });
        } catch (\RuntimeException $e) {
            $this->liberarClaveCobro($request);

            return response()->json(['estado' => 'error', 'mensaje' => $e->getMessage()]
                + ($e instanceof CreditoExcedido && Auth::user()->esAdmin() ? ['credito_excedido' => true] : []));
        } catch (\Throwable $e) {
            $this->liberarClaveCobro($request);
            report($e);

            return response()->json([
                'estado' => 'error',
                'mensaje' => config('app.debug') ? $e->getMessage() : 'Error al procesar el cobro.',
            ]);
        }

        // Puntos del cliente: la pantalla siguiente los muestra en un aviso grande
        if ($puntos = Fidelizacion::resumen($cabId)) {
            session()->flash('puntos', $puntos);
        }

        // Sucursal que imprime las comandas al cobrar: ahora salen a cocina/bar
        try {
            Impresion::imprimirComandaPendiente((int) $request->ped_id);
        } catch (\Throwable $e) {
            report($e);
        }

        // Impresión directa (sin vista previa) si el agente de impresión está conectado
        $impreso = false;
        if ($request->imprimir) {
            try {
                $impreso = Impresion::comprobante($cabId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($impreso) {
            $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->first(['serdoc', 'numdoc', 'ped_id', 'ped_tip']);
            $sigueAbierto = $cab->ped_id && $cab->ped_tip !== 'Hotel' && Pedido::where('ped_id', $cab->ped_id)->where('ped_est', 'Aperturado')->exists();
            session()->flash('success', 'Comprobante '.$cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT).' enviado a la impresora.');

            return response()->json([
                'estado' => 'success',
                'mensaje' => 'Comprobante emitido e impreso',
                // Cuentas separadas con saldo: vuelve a separadas para cobrar a la siguiente persona
                'redirect' => $sigueAbierto ? route('cobros.separadas', $cab->ped_id)
                    : ['Hotel' => route('hotel.index'), 'Clinica' => route('clinica.agenda')][$cab->ped_tip] ?? route('comandas.seleccion'),
            ]);
        }

        return response()->json([
            'estado' => 'success',
            'mensaje' => 'Comprobante emitido',
            'redirect' => route('cobros.voucher', $cabId).'?imprimir='.($request->imprimir ? 1 : 0),
        ]);
    }

    public function voucher($id)
    {
        $user = Auth::user();

        $cab = DB::table('cpe_cabecera')
            ->where('IdCpe_cabecera', $id)
            ->where('id_empresa_negocio', $user->id_empresa_negocio)->first();
        abort_unless($cab, 404);

        $detalle = DB::table('cpe_detalle')->where('IdCpe_cabecera', $id)->get();
        $medios = DB::table('venta_medio_pago')
            ->join('medios_pagos', 'medios_pagos.id_med_pag', '=', 'venta_medio_pago.id_med_pag')
            ->where('IdCpe_cabecera', $id)->get();
        $empresa = Empresa::find($cab->IdEmpresa);
        $negocio = EmpresaNegocio::find($cab->id_empresa_negocio);
        $tdodes = DB::table('tipo_documento')->where('tdocod', $cab->tdocod)->value('tdodes');

        // Si fue una cuenta separada y aún queda algo por cobrar, se ofrece cobrar la siguiente
        $pedidoPendiente = $cab->ped_id && $cab->ped_tip !== 'Hotel' && Pedido::where('ped_id', $cab->ped_id)->where('ped_est', 'Aperturado')->exists()
            ? $cab->ped_id : null;

        // Formato: el de la sucursal (ticket o A4), salvo que se pida el otro con ?formato=
        $formato = strtoupper((string) request('formato', $negocio->formato_impresion ?: 'TICKET')) === 'A4' ? 'A4' : 'TICKET';
        // Vista previa del diseño A4 (Impresoras › Diseño y vista previa): solo para esta vista, no se guarda
        if ($formato === 'A4' && in_array(request('diseno_a4'), ['MODERNO', 'SIMPLE'], true)) {
            $negocio->diseno_a4 = request('diseno_a4');
        }
        $datos = compact('cab', 'detalle', 'medios', 'empresa', 'negocio', 'tdodes', 'pedidoPendiente');

        return view($formato === 'A4' ? 'empresas.cobros.comprobante_a4' : 'empresas.cobros.voucher', $datos);
    }

    /**
     * El ticket en ESC/POS (base64) para imprimirlo directo desde Android con la app RawBT, sin vista previa.
     * El ancho lo elige el equipo (58 mm = 32 columnas, 80 mm = 48); el diseño es el de la ticketera de caja.
     */
    public function rawbt(Request $request, $id): JsonResponse
    {
        $user = Auth::user();
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->first();
        abort_unless($cab, 404);
        $caja = Impresion::impresoraCaja((int) $cab->id_empresa_negocio);
        $ticketera = (object) [
            'columnas' => in_array($request->integer('columnas'), [32, 42, 48], true) ? $request->integer('columnas') : 32,
            'diseno' => $caja && $caja->tip_conex_imp !== 'WINDOWS' ? ($caja->diseno ?? 'CLASICO') : 'CLASICO',
            'abrir_cajon' => 0,
        ];
        $copias = Impresion::copias((int) $cab->id_empresa_negocio, 'copias_comprobante');

        return response()->json(['datos' => base64_encode(Impresion::ticketComprobante($cab, $ticketera, $copias))]);
    }
}

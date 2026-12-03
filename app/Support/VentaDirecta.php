<?php

namespace App\Support;

use App\Models\MedioPago;
use App\Models\Producto;
use App\Models\ProductoPresentacion;
use App\Models\Turno;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Venta directa sin mesa ni pedido (Punto Venta y PV Móvil): arma las líneas del carrito y emite el comprobante.
 * Nombre y código de los productos salen de la BD; el precio y la descripción pueden ajustarse en caja.
 */
class VentaDirecta
{
    public const REGLAS = [
        'tdocod' => 'required|in:01,03,13',
        // Quién vendió (si la sucursal elige el vendedor en el Punto Venta)
        'vendedor' => 'nullable|integer',
        'estadopago' => 'required|integer',
        'fecEmi' => 'required|date',
        // Comprobante de contingencia (en papel, serie numérica) que se pasa al sistema después
        'contingencia' => 'nullable|array',
        'contingencia.serie' => 'required_with:contingencia|string|max:4',
        'contingencia.numero' => 'required_with:contingencia|integer|min:1|max:99999999',
        'tdicod' => 'required|string|size:1',
        'clinum' => 'required|string|max:15',
        'clinom' => 'required|string|max:120',
        'clidir' => 'nullable|string|max:150',
        // Factura con detracción: código del catálogo 54 (vacío = sin detracción; sin enviarlo, lo decide la empresa)
        'detraccion_codigo' => 'nullable|string|max:3',
        // El administrador vende al crédito aunque el cliente pase su límite (la caja se lo pregunta)
        'forzar_credito' => 'nullable|boolean',
        'observaciones' => 'nullable|string|max:100',
        // Contacto y cumpleaños del cliente; "por consumo" = el comprobante sale con una sola línea POR CONSUMO
        'clicor' => 'nullable|string|max:100',
        'telefono' => 'nullable|string|max:30',
        'fecha_nac' => 'nullable|date',
        'consumo' => 'nullable|boolean',
        'items' => 'required|array|min:1|max:200',
        'items.*.id' => 'nullable|integer',
        'items.*.descripcion' => 'nullable|string|max:150',
        'items.*.cantidad' => 'required|numeric|min:0.001|max:99999',
        'items.*.importe' => 'nullable|numeric|min:0.01|max:999999',
        // En S/ 0 solo las líneas libres de texto (el detalle de un servicio en varias líneas): ver lineas()
        'items.*.precio' => 'required|numeric|min:0|max:999999',
        'items.*.lote' => 'nullable|string|max:50',
        'items.*.series' => 'nullable|array|max:500',
        'items.*.series.*' => 'string|max:80',
        'items.*.presentacion' => 'nullable|integer',
        'items.*.umecod' => 'nullable|string|max:3',
        'proforma_id' => 'nullable|integer',
        // Atención de la clínica que se cobra desde el Punto Venta (pedido 'Clinica')
        'pedido_id' => 'nullable|integer',
        'placa' => 'nullable|string|max:10',
        'guia_remision' => 'nullable|string|max:20',
        'id_med_pag' => 'nullable|array|max:10',
        'mon_med_pag' => 'nullable|array|max:10',
        'op_med_pag' => 'nullable|array|max:10',
        'op_med_pag.*' => 'nullable|string|max:30',
        'paga' => 'nullable|numeric|min:0',
        // Descuento a la cuenta y cortesías (restaurante; la sucursal debe tenerlos activados: ver Descuentos)
        'items.*.cortesia' => 'nullable|boolean',
        // Bonificación del Punto de venta: la línea va gratis (si la sucursal la tiene activada)
        'items.*.bonificacion' => 'nullable|boolean',
        // Descuento por producto, en soles (Punto de venta)
        'items.*.descuento' => 'nullable|numeric|min:0|max:999999',
        'items.*.motivo_cortesia' => 'nullable|string|max:80',
        'descuento_tipo' => 'nullable|in:S,P',
        'descuento_valor' => 'nullable|numeric|min:0|max:999999',
        'descuento_motivo' => 'nullable|string|max:80',
        'clave_admin' => 'nullable|string|max:100',
        // Cupón de descuento, propina (aparte del comprobante) y medios pagados en dólares
        'cupon' => 'nullable|string|max:30',
        'propina' => 'nullable|numeric|min:0|max:'.Propinas::MAXIMO,
        'propina_medio' => 'nullable|integer',
        'usd_med_pag' => 'nullable|array|max:10',
        'usd_med_pag.*' => 'nullable|boolean',
        // Pago por partes: al crédito, con lo que paga hoy como primer abono
        'fecVen' => 'nullable|date',
        // Crédito en cuotas: fecha y monto de cada una (sin cuotas, una sola por el total al vencimiento)
        'cuotas' => 'nullable|array|max:'.CuotasCredito::MAXIMO,
        'cuotas.*.fecha' => 'nullable|date',
        'cuotas.*.monto' => 'nullable|numeric|min:0|max:9999999',
        'partes' => 'nullable|boolean',
        'a_cuenta' => 'nullable|numeric|min:0|max:999999',
        'a_cuenta_medio' => 'nullable|integer',
    ];

    public const MENSAJES = ['items.required' => 'El carrito está vacío.'];

    public const NOMBRES = ['clinum' => 'DNI / RUC', 'clinom' => 'Nombre o razón social', 'fecEmi' => 'Fecha de emisión'];

    /**
     * @param  string  $origen  se guarda en cpe_cabecera.ped_tip (POS, PV)
     * @param  bool  $recargos  suma la comisión de cada medio de pago como una línea del comprobante
     * @return int IdCpe_cabecera
     */
    public static function registrar(User $user, array $datos, string $origen, bool $recargos = false): int
    {
        $cabId = DB::transaction(function () use ($user, $datos, $origen, $recargos) {
            // Sin turno abierto no se vende: toda venta queda amarrada a un turno de caja
            $turno = Turno::where('IdUsuario', $user->IdUsuario)
                ->where('id_empresa_negocio', $user->id_empresa_negocio)
                ->where('estado', 'ABIERTO')->lockForUpdate()->first();
            if (! $turno) {
                throw new \RuntimeException('Tu turno ya no está abierto. Apertura un turno para seguir vendiendo.');
            }

            // Cobrar una proforma: se bloquea para que no se cobre dos veces
            $proformaId = (int) ($datos['proforma_id'] ?? 0);
            if ($proformaId) {
                Proformas::bloquearPendiente($user, $proformaId);
            }
            // Atención de la clínica: se bloquea para que no se cobre dos veces (recepción y el doctor a la vez)
            $pedidoClinica = ! empty($datos['pedido_id']) ? Clinica::bloquearPorCobrar($user, (int) $datos['pedido_id']) : null;

            // Pago por partes: va al crédito (con lo que paga hoy como primer abono) y el resto hasta la fecha que se eligió
            if (! empty($datos['partes'])) {
                $datos['estadopago'] = Comprobante::creditoDe($user);
                $datos['fecVen'] = ($datos['fecVen'] ?? null) ?: now()->addDays(Gimnasio::DIAS_SALDO)->toDateString();
                $datos['id_med_pag'] = $datos['mon_med_pag'] = [];
                $datos['paga'] = 0;
            }
            $lineas = self::juntarTextos(self::lineas($user, collect($datos['items'])));
            // Cobrar más barato o más caro que el de lista: cada uno con su permiso (la proforma y la clínica ya traen su precio)
            $distintos = self::preciosDistintos($lineas);
            if (! $proformaId && ! $pedidoClinica) {
                foreach (['cambiar_precio' => $distintos, 'subir_precio' => null] as $accion => $lista) {
                    if (! $user->puede($accion) && ($lista ??= self::preciosDistintos($lineas, true))) {
                        throw new \RuntimeException(Acciones::mensaje($accion)." {$lista[0][0]} se vende a S/ {$lista[0][1]}.");
                    }
                }
                self::topeBajarPrecio($user, $distintos);
            }
            if ($recargos) {
                [$lineas, $datos] = self::aplicarRecargos($user, $lineas, $datos);
            }

            $cabId = Comprobante::emitir($user, $turno, $datos, $lineas, array_merge([
                'ped_tip' => $origen, 'IdUsuario_ven' => self::vendedorElegido($user, $datos['vendedor'] ?? null) ?? $user->IdUsuario,
                'placa' => mb_strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) ($datos['placa'] ?? ''))) ?: null,
                'guia_remision' => mb_strtoupper(trim((string) ($datos['guia_remision'] ?? ''))) ?: null,
            ], $pedidoClinica ? [
                // Queda como venta de la clínica, a nombre del doctor que atendió (reportes por doctor)
                'ped_id' => $pedidoClinica->ped_id, 'ped_tip' => 'Clinica',
                'mozo' => $pedidoClinica->mozo, 'IdUsuario_ven' => $pedidoClinica->mozo ?: $user->IdUsuario,
            ] : []));

            self::bitacoraPrecios($user, $cabId, $distintos);
            if ($proformaId) {
                Proformas::marcarFacturada($proformaId, $cabId);
            }
            if ($pedidoClinica) {
                // Adelanto de un tratamiento: la sesión queda con lo que de verdad se cobró (si se cambió el precio)
                Clinica::ajustarAdelanto((int) $pedidoClinica->ped_id, (float) DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->value('ccaitv'));
                Clinica::marcarCobrado((int) $pedidoClinica->ped_id);
            }

            return $cabId;
        });
        // Cliente que también usa el sistema: su PDF le llega por Telegram (solo las empresas propias, al terminar)
        ComprobantesTelegram::encolar($cabId);

        return $cabId;
    }

    /**
     * Productos cobrados MÁS BARATO que su precio de lista (el de ese momento, con su precio por horario o el de su
     * presentación): [[descripción, lista, cobrado], ...]. Cobrar más caro no cuenta (eso siempre se puede), ni las
     * cortesías ni la venta por importe (grifo).
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    /** Rol «Vendedor» */
    public const ROL_VENDEDOR = 5;

    /**
     * Los que pueden figurar como vendedor en el Punto Venta: los usuarios activos de la sucursal con rol Vendedor.
     *
     * @return list<array{id: int, nombre: string}>
     */
    public static function vendedores(User $user): array
    {
        return DB::table('users as u')->join('role_user as r', 'r.user_IdUsuario', '=', 'u.IdUsuario')
            ->where('r.role_id', self::ROL_VENDEDOR)->where('u.IdEmpresa', $user->IdEmpresa)->where('u.id_empresa_negocio', $user->id_empresa_negocio)
            ->where('u.estusu', 1)->distinct()->orderBy('u.apeusu')->get(['u.IdUsuario', 'u.apeusu', 'u.name'])
            ->map(fn ($u) => ['id' => (int) $u->IdUsuario, 'nombre' => trim((string) ($u->apeusu ?: $u->name))])->values()->all();
    }

    /** El vendedor elegido, si la sucursal lo permite y es un usuario activo de ella (si no, null) */
    public static function vendedorElegido(User $user, mixed $id): ?int
    {
        if (! $id || ! DB::table('empresa_negocios')->where('id_empresa_negocio', $user->id_empresa_negocio)->value('pv_elegir_vendedor')) {
            return null;
        }

        return in_array((int) $id, array_column(self::vendedores($user), 'id'), true) ? (int) $id : null;
    }

    /**
     * Quien tiene permiso para bajar el precio de lista (y no es administrador) solo puede bajarlo hasta el máximo por
     * producto de la sucursal (Sucursales › Descuentos: «Máximo por producto», en soles por unidad o en %).
     * Sin máximo configurado (0) no hay tope.
     *
     * @param  array<int, array{0: string, 1: string, 2: string}>  $distintos  [descripción, lista, cobrado]
     */
    private static function topeBajarPrecio(User $user, array $distintos): void
    {
        if (! $distintos || $user->esAdmin()) {
            return;
        }
        $config = Descuentos::config((int) $user->id_empresa_negocio);
        if ($config->itemMax <= 0) {
            return;
        }
        foreach ($distintos as [$descripcion, $lista, $cobrado]) {
            $baja = (float) $lista - (float) $cobrado;
            $pasa = $config->itemTipo === 'S' ? $baja > $config->itemMax + 0.001 : $baja / (float) $lista * 100 > $config->itemMax + 0.001;
            if ($pasa) {
                $tope = $config->itemTipo === 'S'
                    ? 'S/ '.number_format($config->itemMax, 2)
                    : rtrim(rtrim(number_format($config->itemMax, 2), '0'), '.').'%';
                $minimo = $config->itemTipo === 'S' ? (float) $lista - $config->itemMax : (float) $lista * (1 - $config->itemMax / 100);

                throw new \RuntimeException("{$descripcion}: su precio es S/ {$lista} y solo puedes bajarlo hasta {$tope} (mínimo S/ "
                    .number_format(max(0, $minimo), 2).'). Para bajarlo más, que lo cobre el administrador.');
            }
        }
    }

    public static function preciosDistintos(array $lineas, bool $mayores = false): array
    {
        try {
            $conProducto = array_values(array_filter($lineas, fn ($l) => ! empty($l['IdProducto']) && empty($l['cortesia']) && ! isset($l['importe'])));
            if (! $conProducto) {
                return [];
            }
            $productos = Producto::whereIn('IdProducto', array_unique(array_column($conProducto, 'IdProducto')))->get()->keyBy('IdProducto');
            $vigentes = Precios::vigentes($productos);
            $presentaciones = ProductoPresentacion::whereIn('id_presentacion', array_filter(array_column($conProducto, 'presentacion')))->get()->keyBy('id_presentacion');
            $distintos = [];
            foreach ($conProducto as $l) {
                $base = (float) ($vigentes[$l['IdProducto']] ?? 0);
                $pres = ! empty($l['presentacion']) ? ($presentaciones[$l['presentacion']] ?? null) : null;
                $lista = $pres ? ((float) $pres->precio > 0 ? (float) $pres->precio : round($base * (float) $pres->factor, 2)) : $base;
                // El precio 2 o 3 del producto también es de lista (la caja lo elige)
                $alternos = array_column(CatalogoVenta::preciosExtra($pres ?? $productos[$l['IdProducto']] ?? (object) []), 'precio');
                $esAlterno = collect($alternos)->contains(fn ($a) => abs((float) $l['precio'] - $a) < 0.01);
                $diferencia = $mayores ? (float) $l['precio'] - $lista : $lista - (float) $l['precio'];
                if ($lista > 0 && ! $esAlterno && $diferencia >= 0.01) {
                    $distintos[] = [$l['descripcion'], number_format($lista, 2, '.', ''), number_format((float) $l['precio'], 2, '.', '')];
                }
            }

            return $distintos;
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** Bitácora: lo cobrado a otro precio; más barato que el de lista es alerta */
    private static function bitacoraPrecios(User $user, int $cabId, array $distintos): void
    {
        if (! $distintos) {
            return;
        }
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->first(['serdoc', 'numdoc']);
        Bitacora::registrar('venta.precio', 'Cobró '.count($distintos).' producto(s) a un precio distinto al de lista en '.$cab->serdoc.'-'.$cab->numdoc, null, [
            'usuario' => $user, 'referencia' => ['venta', $cabId], 'alerta' => collect($distintos)->contains(fn ($d) => (float) $d[2] < (float) $d[1]),
            'datos' => ['precios' => $distintos],
        ]);
    }

    /**
     * Mismo producto, presentación, descripción y precio = una sola línea en el comprobante.
     * Con presentación (SACO x 50) la línea lleva su factor: del stock sale cantidad x factor. También lo usan las proformas.
     */
    public static function lineas(User $user, $items): array
    {
        $productos = Producto::whereIn('IdProducto', $items->pluck('id')->filter())
            ->where('id_empresa_negocio', $user->id_empresa_negocio)
            ->where('proest', 'Activo')->whereNotIn('promocion', Producto::NO_VENDIBLES)
            ->get()->keyBy('IdProducto');
        $presentaciones = ProductoPresentacion::whereIn('id_presentacion', $items->pluck('presentacion')->filter())
            ->where('estado', 1)->get()->keyBy('id_presentacion');

        $lineas = [];
        foreach ($items as $i) {
            $umeLibre = null;
            $descripcion = mb_strtoupper(trim((string) ($i['descripcion'] ?? '')));

            if (! empty($i['id'])) {
                $prod = $productos[$i['id']] ?? null;
                if (! $prod) {
                    throw new \RuntimeException('Un producto del detalle ya no está disponible. Quítalo y vuelve a intentar.');
                }
                $idProducto = $prod->IdProducto;
                $descripcion = $descripcion ?: $prod->pronom;

                if (! empty($i['presentacion'])) {
                    $pres = $presentaciones[$i['presentacion']] ?? null;
                    if (! $pres || (int) $pres->IdProducto !== (int) $prod->IdProducto) {
                        throw new \RuntimeException("La presentación elegida de {$prod->pronom} ya no está disponible. Elígela de nuevo.");
                    }
                    if (! str_contains($descripcion, $pres->nombre)) {
                        $descripcion = mb_substr($descripcion.' ('.$pres->nombre.')', 0, 150);
                    }
                }
            } else {
                // Línea libre (botón +): se vende con la descripción escrita y no mueve stock
                if ($descripcion === '') {
                    throw new \RuntimeException('Escribe la descripción de las líneas agregadas a mano.');
                }
                $idProducto = null;
                // La unidad que eligió la caja (si no existe, Unidad)
                $umeLibre = strtoupper(trim((string) ($i['umecod'] ?? '')));
                $umeLibre = $umeLibre !== '' && DB::table('unidad_medida')->where('umecod', $umeLibre)->exists() ? $umeLibre : 'NIU';
            }
            $pres = $idProducto && ! empty($i['presentacion']) ? $presentaciones[$i['presentacion']] : null;

            $precio = round((float) $i['precio'], 2);
            // Línea libre en S/ 0: es texto (se imprime con el ítem de al lado, no va a SUNAT); un producto sí lleva precio
            $bonificacion = ! empty($i['bonificacion']);
            if ($bonificacion && $precio <= 0) {
                throw new \RuntimeException("La bonificación de {$descripcion} necesita su precio (es el valor de referencia para SUNAT).");
            }
            if ($precio <= 0 && empty($i['cortesia']) && ! $bonificacion) {
                if ($idProducto) {
                    throw new \RuntimeException("Pon el precio de {$descripcion}: debe ser mayor a 0.");
                }
                $lineas['texto|'.count($lineas)] = ['IdProducto' => null, 'descripcion' => $descripcion, 'cantidad' => (float) $i['cantidad'], 'precio' => 0.0,
                    'texto' => true, 'lote' => null, 'presentacion' => null, 'factor' => 1, 'umecod' => $umeLibre ?? 'NIU'];

                continue;
            }
            // Lote elegido en el PV Farmacia (vacío = el sistema elige el que vence antes)
            $lote = $idProducto ? (trim((string) ($i['lote'] ?? '')) ?: null) : null;
            // Venta por importe (PV Grifo: S/ 20 de combustible): el total de la línea es el importe y la cantidad lleva 3 decimales
            $importe = isset($i['importe']) && $i['importe'] !== null && $i['importe'] !== '' ? round((float) $i['importe'], 2) : null;
            // Tolerancia: lo que mueve redondear la cantidad a 3 decimales (precios altos) o redondear el total a 10 céntimos
            // (al más cercano mueve hasta 5 céntimos; hacia abajo, hasta 9)
            if ($importe !== null && abs($importe - round((float) $i['cantidad'], 3) * $precio) > max(0.0999, $precio * 0.0005 + 0.001) + 0.0001) {
                throw new \RuntimeException("El importe de {$descripcion} no corresponde a la cantidad por el precio.");
            }

            // Cortesía (restaurante): la línea va gratis, aparte de la que se cobra del mismo producto
            $cortesia = ! empty($i['cortesia']) || $bonificacion;
            $descuentoItem = $cortesia ? 0.0 : round((float) ($i['descuento'] ?? 0), 2);
            $clave = ($idProducto ?? 'libre-'.($umeLibre ?? 'NIU')).'|'.($pres->id_presentacion ?? '').'|'.$descripcion.'|'.number_format($precio, 2, '.', '').'|'.$lote
                .($importe !== null ? '|importe'.count($lineas) : '').($cortesia ? '|cortesia' : '').($descuentoItem > 0 ? '|dscto'.count($lineas) : '');
            $lineas[$clave] ??= ['IdProducto' => $idProducto, 'descripcion' => $descripcion, 'cantidad' => 0, 'precio' => $precio, 'lote' => $lote,
                'presentacion' => $pres?->id_presentacion, 'factor' => $pres ? (float) $pres->factor : 1, 'umecod' => $pres?->umecod ?? ($idProducto ? null : ($umeLibre ?? 'NIU'))]
                + ($cortesia ? ['cortesia' => true, 'motivo' => $i['motivo_cortesia'] ?? null] + ($bonificacion ? ['bonificacion' => true] : []) : [])
                + ($descuentoItem > 0 ? ['descuento_item' => $descuentoItem] : []);
            $lineas[$clave]['cantidad'] = round($lineas[$clave]['cantidad'] + (float) $i['cantidad'], 3);
            // Electrodomésticos: las series elegidas de cada unidad (si el mismo producto va en dos líneas, se juntan)
            if ($idProducto && ! empty($i['series'])) {
                $lineas[$clave]['series'] = array_merge($lineas[$clave]['series'] ?? [], Series::lista($i['series']));
            }
            if ($importe !== null) {
                $lineas[$clave]['importe'] = $importe;
            }
        }

        if (! collect($lineas)->contains(fn ($l) => empty($l['texto']))) {
            throw new \RuntimeException('Las líneas en S/ 0 son solo texto: agrega al menos una con precio.');
        }

        return array_values($lineas);
    }

    /**
     * Las líneas de texto (líneas libres en S/ 0) se juntan con el ítem que las sigue (o, si van al final, con el anterior):
     * se imprimen con él en descripcion_impresa y a SUNAT va solo el ítem.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array<int, array<string, mixed>>
     */
    public static function juntarTextos(array $lineas): array
    {
        if (! collect($lineas)->contains(fn ($l) => ! empty($l['texto']))) {
            return $lineas;
        }
        $items = [];
        $antes = [];
        foreach ($lineas as $l) {
            if (! empty($l['texto'])) {
                $antes[] = $l['descripcion'];

                continue;
            }
            $l['impreso'] = [...$antes, $l['descripcion']];
            $antes = [];
            $items[] = $l;
        }
        if ($antes && $items) {
            $items[count($items) - 1]['impreso'] = [...$items[count($items) - 1]['impreso'], ...$antes];
        }

        return array_map(function ($l) {
            $l['descripcion_impresa'] = count($l['impreso']) > 1 ? implode("\n", $l['impreso']) : null;
            unset($l['impreso']);

            return $l;
        }, $items);
    }

    /**
     * Comisión por medio de pago (medios_pagos.comision, en %), calculada aquí y no en el navegador.
     * Los montos llegan sin comisión; cada recargo se suma a su medio y entra al comprobante como una línea.
     */
    public static function aplicarRecargos(User $user, array $lineas, array $datos): array
    {
        $ids = array_values((array) ($datos['id_med_pag'] ?? []));
        $montos = array_values((array) ($datos['mon_med_pag'] ?? []));
        $contado = DB::table('credito_dias')->where('cre_dia_id', $datos['estadopago'] ?? 0)
            ->where('id_empresa_negocio', $user->id_empresa_negocio)->value('cre_dia_tip') === 'CONTADO';
        if (! $ids || ! $contado) {
            return [$lineas, $datos];
        }

        $medios = MedioPago::where('id_empresa_negocio', $user->id_empresa_negocio)
            ->whereIn('id_med_pag', $ids)->get()->keyBy('id_med_pag');

        foreach ($ids as $k => $id) {
            $medio = $medios[$id] ?? null;
            $porcentaje = (float) ($medio->comision ?? 0);
            $recargo = round((float) ($montos[$k] ?? 0) * $porcentaje / 100, 2);
            if ($recargo > 0) {
                $montos[$k] = round((float) $montos[$k] + $recargo, 2);
                $lineas[] = [
                    'IdProducto' => null, 'cantidad' => 1, 'precio' => $recargo,
                    'descripcion' => 'RECARGO PAGO CON '.mb_strtoupper($medio->nom_med_pag).' ('.rtrim(rtrim(number_format($porcentaje, 2), '0'), '.').'%)',
                ];
            }
        }

        $datos['mon_med_pag'] = $montos;

        return [$lineas, $datos];
    }

    /** Respuesta común para la pantalla de venta */
    public static function respuesta(int $cabId): array
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->first(['serdoc', 'numdoc', 'ccaitv', 'vuelto']);

        return [
            'estado' => 'success',
            'id' => $cabId,
            'numero' => $cab->serdoc.'-'.str_pad($cab->numdoc, 8, '0', STR_PAD_LEFT),
            'total' => (float) $cab->ccaitv,
            'vuelto' => (float) $cab->vuelto,
            'ticket' => route('cobros.voucher', $cabId).'?origen=pos&embed=1',
            // Puntos del cliente (todas las pantallas de venta lo muestran en un aviso grande)
            'fidelizacion' => Fidelizacion::resumen($cabId),
        ];
    }
}

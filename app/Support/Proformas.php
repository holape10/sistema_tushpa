<?php

namespace App\Support;

use App\Models\EmpresaNegocio;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Proformas (cotizaciones) de los puntos de venta: no emiten comprobante, no mueven stock ni caja.
 * Llevan serie y correlativo propios de la sucursal (empresa_negocios.SerProforma / NumProforma).
 * Al cobrarla en una caja se emite el comprobante y la proforma queda FACTURADA con su enlace.
 */
class Proformas
{
    public const ORIGENES = ['PV' => 'Punto Venta', 'FARMACIA' => 'PV Farmacia', 'POS' => 'PV Móvil', 'TACTIL' => 'PV Táctil', 'GRIFO' => 'PV Grifo', 'WEB' => 'Tienda virtual', 'AVICOLA' => 'PV Avícola', 'WHATSAPP' => 'Pedido de WhatsApp', 'PEDIDO' => 'Pedido'];

    /** Serie interna de los pedidos (su número del día es pedido_dia: vuelve a 1 cada día) */
    public const SERIE_PEDIDO = 'PEDI';

    public const REGLAS = [
        'id' => 'nullable|integer',
        'origen' => 'required|in:PV,FARMACIA,POS,TACTIL,GRIFO,WEB,AVICOLA,WHATSAPP,PEDIDO',
        'tdicod' => 'required|string|size:1',
        'clinum' => 'required|string|max:15',
        'clinom' => 'required|string|max:120',
        'clidir' => 'nullable|string|max:150',
        'observaciones' => 'nullable|string|max:100',
        'items' => 'required|array|min:1|max:200',
        'items.*.id' => 'nullable|integer',
        'items.*.presentacion' => 'nullable|integer',
        'items.*.descripcion' => 'nullable|string|max:150',
        'items.*.cantidad' => 'required|numeric|min:0.001|max:99999',
        'items.*.importe' => 'nullable|numeric|min:0.01|max:999999',
        // En S/ 0 solo las líneas libres de texto (se imprimen; al cobrarla van con su ítem)
        'items.*.precio' => 'required|numeric|min:0|max:999999',
        'items.*.lote' => 'nullable|string|max:50',
    ];

    public static function numero(object $p): string
    {
        // El pedido se nombra por su número del día
        if (! empty($p->pedido_dia)) {
            return 'PEDIDO N° '.$p->pedido_dia;
        }

        return $p->serie.'-'.str_pad($p->numero, 8, '0', STR_PAD_LEFT);
    }

    /** Último día en que vale la proforma (null = sin vencimiento: pedidos, o la sucursal no puso días) */
    public static function vence(object $p): ?Carbon
    {
        $dias = (int) ($p->validez_dias ?? 0);

        return $dias > 0 ? Carbon::parse($p->fecha)->addDays($dias)->startOfDay() : null;
    }

    /** "VÁLIDA POR 7 DÍAS (HASTA EL 06/11/2026)", o vacío si no vence */
    public static function validez(object $p): string
    {
        $vence = self::vence($p);

        return $vence ? 'VÁLIDA POR '.$p->validez_dias.((int) $p->validez_dias === 1 ? ' DÍA' : ' DÍAS').' (HASTA EL '.$vence->format('d/m/Y').')' : '';
    }

    /** Crea (o actualiza si trae id) una proforma; devuelve su id */
    public static function guardar(User $user, array $datos): int
    {
        return DB::transaction(function () use ($user, $datos) {
            // Mismas reglas de líneas que una venta: productos activos de la sucursal y presentaciones vigentes
            $lineas = VentaDirecta::lineas($user, collect($datos['items']));
            // Línea por importe (combustible S/ 20): su total es el importe
            $totalDe = fn (array $l) => isset($l['importe']) ? round((float) $l['importe'], 2) : round($l['cantidad'] * $l['precio'], 2);
            $total = round(array_sum(array_map($totalDe, $lineas)), 2);

            $cabecera = [
                'tdicod' => $datos['tdicod'],
                'clinum' => trim($datos['clinum']),
                'clinom' => mb_strtoupper(trim($datos['clinom'])),
                'clidir' => trim((string) ($datos['clidir'] ?? '')) ?: null,
                'observaciones' => trim((string) ($datos['observaciones'] ?? '')) ?: null,
                'total' => $total,
                'updated_at' => now(),
            ];

            if (! empty($datos['id'])) {
                $proforma = self::bloquearPendiente($user, (int) $datos['id']);
                $id = $proforma->id_proforma;
                DB::table('proformas')->where('id_proforma', $id)->update($cabecera);
                DB::table('proforma_detalle')->where('id_proforma', $id)->delete();
            } else {
                // Correlativo bloqueado para que dos cajas no repitan número
                $sucursal = EmpresaNegocio::where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
                if (($datos['origen'] ?? null) === 'PEDIDO') {
                    // Pedido: número del día (1, 2, 3… y vuelve a 1 al día siguiente); no usa el correlativo de las proformas
                    [$serie, $numero] = [self::SERIE_PEDIDO, (int) DB::table('proformas')->where('id_empresa_negocio', $user->id_empresa_negocio)
                        ->where('serie', self::SERIE_PEDIDO)->max('numero') + 1];
                    $cabecera['pedido_dia'] = (int) DB::table('proformas')->where('id_empresa_negocio', $user->id_empresa_negocio)
                        ->where('fecha', now()->toDateString())->max('pedido_dia') + 1;
                } else {
                    $sucursal->NumProforma = (int) $sucursal->NumProforma + 1;
                    $sucursal->save();
                    [$serie, $numero] = [$sucursal->SerProforma ?: 'PR01', $sucursal->NumProforma];
                    // Los días se guardan en la proforma: cambiar la configuración no cambia las ya entregadas
                    if ((int) ($sucursal->proforma_dias ?? 0) > 0) {
                        $cabecera['validez_dias'] = (int) $sucursal->proforma_dias;
                    }
                }

                $id = DB::table('proformas')->insertGetId($cabecera + [
                    'serie' => $serie, 'numero' => $numero,
                    'fecha' => now()->toDateString(), 'estado' => 'PENDIENTE', 'origen' => $datos['origen'],
                    'IdUsuario' => $user->IdUsuario, 'IdEmpresa' => $user->IdEmpresa,
                    'id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now(),
                ]);
            }

            $unidades = DB::table('productos')->whereIn('IdProducto', array_filter(array_column($lineas, 'IdProducto')))->pluck('umecod', 'IdProducto');
            DB::table('proforma_detalle')->insert(array_map(fn ($l) => [
                'id_proforma' => $id,
                'IdProducto' => $l['IdProducto'],
                'id_presentacion' => $l['presentacion'] ?? null,
                'descripcion' => $l['descripcion'],
                'umecod' => ($l['umecod'] ?? null) ?: ($unidades[$l['IdProducto']] ?? 'NIU'),
                'factor' => $l['factor'] ?? 1,
                'cantidad' => $l['cantidad'],
                'precio' => $l['precio'],
                'total' => $totalDe($l),
                'lote' => $l['lote'] ?? null,
            ], $lineas));

            return $id;
        });
    }

    /** Bloquea la proforma para editarla o cobrarla; falla si no es de la sucursal o ya se cobró. Dentro de una transacción. */
    public static function bloquearPendiente(User $user, int $id): object
    {
        $proforma = DB::table('proformas')->where('id_proforma', $id)
            ->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
        if (! $proforma) {
            throw new \RuntimeException('La proforma ya no existe.');
        }
        if ($proforma->estado !== 'PENDIENTE') {
            throw new \RuntimeException('La proforma '.self::numero($proforma).' ya fue cobrada.');
        }

        return $proforma;
    }

    /**
     * El pedido de hoy con ese número, listo para la caja (como una proforma). Si no está pendiente, el motivo.
     *
     * @return array<string, mixed>|string
     */
    public static function pedidoDelDia(User $user, int $numero): array|string
    {
        $p = DB::table('proformas')->where('id_empresa_negocio', $user->id_empresa_negocio)->where('fecha', now()->toDateString())
            ->where('pedido_dia', $numero)->first();
        if (! $p) {
            return "No hay un pedido N° {$numero} de hoy en esta sucursal.";
        }
        if ($p->estado === 'ANULADO') {
            return "El pedido N° {$numero} fue anulado.";
        }
        if ($p->estado !== 'PENDIENTE') {
            return "El pedido N° {$numero} ya se cobró.";
        }

        return self::paraCaja($user, (int) $p->id_proforma) ?? "El pedido N° {$numero} ya se cobró.";
    }

    /**
     * Anula un pedido que el cliente ya no quiere. No se borra: su número del día queda usado (no se le da a otro cliente)
     * y en la caja dice que fue anulado.
     */
    public static function anularPedido(User $user, int $id): object
    {
        return DB::transaction(function () use ($user, $id) {
            $p = self::bloquearPendiente($user, $id);
            if (empty($p->pedido_dia)) {
                throw new \RuntimeException('Eso no es un pedido.');
            }
            DB::table('proformas')->where('id_proforma', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
            Bitacora::registrar('venta.pedido_anulado', 'Anuló el pedido N° '.$p->pedido_dia.' (S/ '.number_format((float) $p->total, 2).')', null,
                ['referencia' => ['proforma', $id]]);

            return $p;
        });
    }

    public static function marcarFacturada(int $id, int $cabId): void
    {
        DB::table('proformas')->where('id_proforma', $id)->update(['estado' => 'FACTURADA', 'IdCpe_cabecera' => $cabId, 'updated_at' => now()]);
    }

    /**
     * Proforma pendiente lista para cargarla en una caja: cada línea con los datos actuales del producto
     * (stock, presentaciones, lotes) pero con la cantidad y el precio cotizados. null si no existe o ya se cobró.
     */
    public static function paraCaja(User $user, int $id): ?array
    {
        $p = DB::table('proformas')->where('id_proforma', $id)
            ->where('id_empresa_negocio', $user->id_empresa_negocio)->where('estado', 'PENDIENTE')->first();
        if (! $p) {
            return null;
        }
        $detalle = DB::table('proforma_detalle')->where('id_proforma', $id)->orderBy('id_proforma_detalle')->get();
        $productos = CatalogoVenta::porIds($user, $detalle->pluck('IdProducto')->filter()->unique()->values()->all());

        $items = $detalle->map(function ($d) use ($productos) {
            $prod = $d->IdProducto ? ($productos[$d->IdProducto] ?? null) : null;
            $presentaciones = collect($prod['presentaciones'] ?? []);
            // Si la presentación ya no existe, la línea vuelve a la unidad base (el cajero revisa el precio)
            $pres = $d->id_presentacion ? $presentaciones->firstWhere('id', (int) $d->id_presentacion) : null;

            return [
                'producto' => $prod,
                'id' => $prod ? (int) $d->IdProducto : null,
                'presentacion' => $pres['id'] ?? null,
                'factor' => $pres['factor'] ?? 1,
                'descripcion' => $d->descripcion,
                'cantidad' => (float) $d->cantidad,
                'precio' => (float) $d->precio,
                // Vendida por importe (combustible): el total no es exactamente cantidad x precio
                'importe' => abs((float) $d->total - round($d->cantidad * $d->precio, 2)) > 0.001 ? (float) $d->total : null,
                'lote' => $d->lote,
                // El producto se desactivó o borró después de cotizar
                'no_disponible' => $d->IdProducto && ! $prod,
            ];
        })->values();

        return [
            'id' => $p->id_proforma,
            'numero' => self::numero($p),
            'pedido' => ! empty($p->pedido_dia) ? (int) $p->pedido_dia : null,
            'cliente' => ['tdicod' => $p->tdicod, 'num' => $p->clinum, 'nom' => $p->clinom, 'dir' => $p->clidir ?? ''],
            'observaciones' => $p->observaciones ?? '',
            'items' => $items,
        ];
    }
}

<?php

namespace App\Support;

use App\Models\EmpresaNegocio;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\User;
use App\Support\Impresion\Impresion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pedido que hace el cliente desde la carta, fuera del local: delivery o recojo.
 *
 * Nada entra solo a cocina: queda esperando (carta_solicitudes, igual que el QR de la mesa) y a caja le suena con los
 * datos del cliente. Al confirmarlo se crea el pedido ("Delivery" o "Llevar"), sale la comanda y, si es delivery, el
 * cliente recibe su enlace de seguimiento. Los precios y productos se toman de la carta, no de lo que manda el navegador.
 */
class PedidoCarta
{
    public const TIPOS = ['DELIVERY', 'RECOJO'];

    /** ¿La sucursal recibe pedidos de fuera por la carta? (para mostrar los avisos en las pantallas de caja) */
    public static function recibe(?object $negocio): bool
    {
        return $negocio && ($negocio->carta_activa ?? false) && (($negocio->carta_delivery ?? false) || ($negocio->carta_recojo ?? false));
    }

    /**
     * El cliente manda su pedido: queda esperando que caja lo confirme.
     *
     * @param  array<int, array{id: int, cantidad: int, presentacion?: ?int, nota?: ?string, opciones?: ?array}>  $items
     * @param  array{cliente: string, telefono: string, pago: string, direccion?: ?string, referencia?: ?string, lat?: ?float, lng?: ?float, paga_con?: ?float, hora?: ?string, nota?: ?string}  $datos
     * @return array{token: string, tipo: string, total: float, envio: ?float}
     *
     * @throws \RuntimeException con un mensaje para el cliente
     */
    public static function solicitar(EmpresaNegocio $negocio, string $tipo, array $items, array $datos): array
    {
        $suc = (int) $negocio->id_empresa_negocio;
        $delivery = $tipo === 'DELIVERY';
        if (! ($delivery ? $negocio->carta_delivery : $negocio->carta_recojo) || ! Schema::hasColumn('carta_solicitudes', 'datos')) {
            throw new \RuntimeException('Por ahora no recibimos pedidos '.($delivery ? 'delivery' : 'para recoger').' por la carta. Llámanos o escríbenos.');
        }
        if (! Carta::abierto($negocio)) {
            throw new \RuntimeException(trim('Ahora estamos cerrados. '.Carta::proximaAtencion($negocio)));
        }

        // Productos y precios de la carta (lo único que se puede pedir), con la entrada elegida si la lleva
        $lineas = CartaMesa::lineasDeCarta($suc, $items);
        $subtotal = self::sumar($lineas);
        $envio = ['km' => null, 'costo' => null];
        if ($delivery) {
            if ((float) $negocio->delivery_minimo > 0 && $subtotal < (float) $negocio->delivery_minimo) {
                throw new \RuntimeException('El pedido mínimo para delivery es S/ '.number_format((float) $negocio->delivery_minimo, 2).'.');
            }
            $envio = Delivery::costoEnvio($suc, isset($datos['lat']) ? (float) $datos['lat'] : null, isset($datos['lng']) ? (float) $datos['lng'] : null);
            if ($envio['fuera']) {
                throw new \RuntimeException('Lo sentimos, tu ubicación está fuera de nuestra zona de reparto ('.number_format($envio['km'], 1).' km).');
            }
        }
        $aPagar = round($subtotal + (float) $envio['costo'], 2);
        $pagaCon = $delivery && $datos['pago'] === 'EFECTIVO' && ! empty($datos['paga_con']) ? (float) $datos['paga_con'] : null;
        if ($pagaCon !== null && $pagaCon < $aPagar) {
            throw new \RuntimeException('El monto con el que pagas (S/ '.number_format($pagaCon, 2).') es menor al total S/ '.number_format($aPagar, 2).'.');
        }
        // Lo agotado se avisa al momento, sin hacer esperar al cliente (al confirmar se vuelve a revisar)
        try {
            self::revisarStock($suc, $lineas);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Lo sentimos: '.strtok($e->getMessage(), '.').'. Quítalo o cambia la cantidad.');
        }

        $token = Str::random(32);
        $cliente = mb_strtoupper(trim($datos['cliente']));
        DB::table('carta_solicitudes')->insert([
            'id_empresa_negocio' => $suc, 'mes_id' => null, 'tipo' => $tipo, 'items' => json_encode($lineas, JSON_UNESCAPED_UNICODE), 'total' => $subtotal,
            'nombre' => mb_substr($cliente, 0, 60), 'nota' => mb_substr(mb_strtoupper(trim((string) ($datos['nota'] ?? ''))), 0, 150) ?: null,
            'datos' => json_encode([
                'cliente' => $cliente, 'telefono' => trim($datos['telefono']), 'pago' => $datos['pago'], 'paga_con' => $pagaCon,
                'direccion' => $delivery ? mb_strtoupper(trim((string) ($datos['direccion'] ?? ''))) : null,
                'referencia' => $delivery ? (mb_strtoupper(trim((string) ($datos['referencia'] ?? ''))) ?: null) : null,
                'lat' => $delivery ? ($datos['lat'] ?? null) : null, 'lng' => $delivery ? ($datos['lng'] ?? null) : null,
                'km' => $envio['km'], 'envio' => $envio['costo'], 'hora' => $delivery ? null : ($datos['hora'] ?? null),
            ], JSON_UNESCAPED_UNICODE),
            'estado' => 'PENDIENTE', 'token' => $token, 'created_at' => now(), 'updated_at' => now(),
        ]);
        TiempoReal::avisar($suc, ['solicitudes']);
        AvisosCelular::pedidoWeb($suc, $delivery ? '🛵 Delivery' : '🛍️ Recojo', $cliente, $aPagar);

        return ['token' => $token, 'tipo' => $tipo, 'total' => $aPagar, 'envio' => $envio['costo']];
    }

    /**
     * Caja confirma el pedido: se crea, sale la comanda a cocina y el cliente lo ve en su celular.
     *
     * @param  array<int, float|int>|null  $cantidades  lo que caja dejó de cada línea (puede bajar o quitar); null = todo
     * @param  ?float  $envio  costo de envío que puso caja; null = el que se le mostró al cliente
     *
     * @throws \RuntimeException
     */
    public static function aceptar(User $usuario, int $id, ?array $cantidades = null, ?float $envio = null): string
    {
        $suc = (int) $usuario->id_empresa_negocio;
        if (! $usuario->esAdminOCaja()) {
            throw new \RuntimeException('Los pedidos de la carta los confirma caja.');
        }

        [$pedId, $lineas, $delivery] = DB::transaction(function () use ($usuario, $suc, $id, $cantidades, $envio) {
            $s = DB::table('carta_solicitudes')->where('id', $id)->where('id_empresa_negocio', $suc)->whereIn('tipo', self::TIPOS)->lockForUpdate()->first();
            if (! $s || $s->estado !== 'PENDIENTE') {
                throw new \RuntimeException('Otra persona ya atendió este pedido.');
            }
            $d = json_decode((string) $s->datos, true) ?: [];
            $delivery = $s->tipo === 'DELIVERY';
            $lineas = json_decode((string) $s->items, true) ?: [];
            if ($cantidades !== null) {
                $lineas = CartaMesa::ajustarLineas($lineas, $cantidades);
            }
            self::revisarStock($suc, $lineas);

            $nota = collect([$delivery ? null : 'RECOGE EN EL LOCAL'.(! empty($d['hora']) ? ' '.$d['hora'] : ''), $s->nota])->filter()->implode(' · ');
            $pedido = Pedido::create([
                'ped_tip' => $delivery ? 'Delivery' : 'Llevar', 'ped_fec' => now()->toDateString(), 'fecha_hora' => now(), 'IdEmpresa' => $usuario->IdEmpresa,
                'id_empresa_negocio' => $suc, 'ped_est' => 'Aperturado', 'IdUsuario' => $usuario->IdUsuario,
                'ped_cli_nom' => $d['cliente'] ?? $s->nombre, 'ped_tel' => $d['telefono'] ?? null, 'ped_dir' => $d['direccion'] ?? null,
                'ped_obs' => mb_substr($nota, 0, 255) ?: null, 'ped_tot' => self::sumar($lineas),
            ]);
            $pedId = (int) $pedido->ped_id;
            DB::table('pedidos')->where('ped_id', $pedId)->update([
                'entrega_ref' => $d['referencia'] ?? null, 'entrega_lat' => $d['lat'] ?? null, 'entrega_lng' => $d['lng'] ?? null,
                'entrega_pago' => $d['pago'] ?? null, 'entrega_paga_con' => $d['paga_con'] ?? null, 'entrega_origen' => 'CARTA',
            ]);
            foreach ($lineas as $l) {
                PedidoDetalle::create(CartaMesa::detalle($pedId, (string) $usuario->IdEmpresa, $l));
            }
            if ($delivery) {
                Delivery::iniciar($pedId);
                $costo = $envio ?? (isset($d['envio']) ? (float) $d['envio'] : null);
                if ($costo !== null) {
                    Delivery::ponerEnvio($pedId, round($costo, 2));
                }
            }
            DB::table('carta_solicitudes')->where('id', $id)->update(['estado' => 'ACEPTADA', 'ped_id' => $pedId, 'items' => json_encode($lineas, JSON_UNESCAPED_UNICODE),
                'total' => self::sumar($lineas), 'IdUsuario_atiende' => $usuario->IdUsuario, 'atendido_en' => now(), 'updated_at' => now()]);

            return [$pedId, $lineas, $delivery];
        });

        // Comanda en la ticketera de cada categoría y en la pantalla de cocina. Un fallo aquí no pierde el pedido.
        $cocina = collect($lineas)->map(fn ($l) => ['IdProducto' => $l['IdProducto'], 'nombre' => $l['nombre'], 'cantidad' => $l['cantidad'],
            'observacion' => collect([$l['opciones_texto'] ?? '', $l['nota']])->filter()->implode(' · ')])->all();
        try {
            Impresion::comanda($pedId, $cocina);
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            Cocina::registrar($pedId, $cocina);
        } catch (\Throwable $e) {
            report($e);
        }

        return "Pedido #{$pedId} enviado a cocina. Está en ".($delivery ? 'Delivery en vivo.' : 'Para llevar.');
    }

    /**
     * Los datos del cliente como los ve caja en la tarjeta del pedido.
     *
     * @return array<string, mixed>
     */
    public static function datosCaja(object $solicitud): array
    {
        $d = json_decode((string) $solicitud->datos, true) ?: [];
        $tel = preg_replace('/\D/', '', (string) ($d['telefono'] ?? ''));
        $pago = Delivery::MEDIOS_PAGO[$d['pago'] ?? ''] ?? '';

        return [
            'telefono' => $d['telefono'] ?? null, 'whatsapp' => strlen($tel) >= 9 ? 'https://wa.me/'.(strlen($tel) === 9 ? '51'.$tel : $tel) : null,
            'direccion' => $d['direccion'] ?? null, 'referencia' => $d['referencia'] ?? null, 'hora' => $d['hora'] ?? null,
            'mapa' => isset($d['lat'], $d['lng']) ? 'https://www.google.com/maps?q='.(float) $d['lat'].','.(float) $d['lng'] : null,
            'km' => isset($d['km']) ? (float) $d['km'] : null, 'envio' => isset($d['envio']) ? (float) $d['envio'] : null,
            'pago' => $solicitud->tipo === 'RECOJO' && ($d['pago'] ?? '') === 'TARJETA' ? 'Tarjeta' : $pago,
            'paga_con' => isset($d['paga_con']) ? (float) $d['paga_con'] : null,
        ];
    }

    /** @param  array<int, array<string, mixed>>  $lineas */
    private static function sumar(array $lineas): float
    {
        return round(collect($lineas)->sum(fn ($l) => $l['precio'] * $l['cantidad']), 2);
    }

    /** @param  array<int, array<string, mixed>>  $lineas */
    private static function revisarStock(int $suc, array $lineas): void
    {
        DB::transaction(function () use ($suc, $lineas) {
            if ($falta = Porciones::faltante($suc, CartaMesa::porciones($lineas), true)) {
                throw new \RuntimeException($falta);
            }
            CartaMesa::asegurarStock($suc, $lineas);
        });
    }
}

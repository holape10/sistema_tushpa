<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Avisos al celular (Web Push), aunque la pantalla esté apagada. Se mandan después de responder y si algo falla no se
 * rompe nada. Dos tipos, y un celular puede recibir uno o los dos:
 *  - mozo: pedido del QR, llaman al mozo, piden la cuenta y plato listo, a todos los mozos de la sucursal. Solo en las
 *    sucursales que usan el QR de mesas (carta_pedido_mesa).
 *  - dueno: lo que el dueño debe saber al momento (anulaciones, platos quitados de cocina, cortesías, descuentos y
 *    faltantes de caja). Lo activa el administrador en el panel del dueño.
 */
class AvisosCelular
{
    public const TIPOS = ['mozo', 'dueno'];

    /** @var array<int, array{sucursal: int, para: string, aviso: array<string, mixed>, caja: bool}> */
    private static array $pendientes = [];

    public static function configurado(): bool
    {
        return (bool) config('services.push.publica') && (bool) config('services.push.privada');
    }

    /**
     * Guarda el celular para un tipo de avisos (sin quitarle el otro si ya lo tenía)
     *
     * @param  array{endpoint: string, keys: array{p256dh: string, auth: string}}  $suscripcion
     */
    public static function suscribir(int $usuario, int $sucursal, array $suscripcion, ?string $equipo, string $para = 'mozo'): void
    {
        $huella = hash('sha256', $suscripcion['endpoint']);
        $antes = DB::table('push_suscripciones')->where('huella', $huella)->first(['mozo', 'dueno']);
        DB::table('push_suscripciones')->updateOrInsert(['huella' => $huella], [
            'IdUsuario' => $usuario, 'id_empresa_negocio' => $sucursal, 'endpoint' => $suscripcion['endpoint'],
            'p256dh' => $suscripcion['keys']['p256dh'], 'auth' => $suscripcion['keys']['auth'],
            'equipo' => mb_substr((string) $equipo, 0, 150) ?: null, 'updated_at' => now(), 'created_at' => now(),
            'mozo' => $para === 'mozo' || (bool) ($antes->mozo ?? false), 'dueno' => $para === 'dueno' || (bool) ($antes->dueno ?? false),
        ]);
    }

    public static function quitar(string $endpoint): void
    {
        DB::table('push_suscripciones')->where('huella', hash('sha256', $endpoint))->delete();
    }

    /** Pedido, mozo o cuenta desde la carta QR: a todos los equipos con avisos de la sucursal */
    public static function solicitudCarta(int $sucursal, string $mesa, string $tipo, ?float $total = null): void
    {
        [$titulo, $cuerpo] = match ($tipo) {
            'PEDIDO' => ['🛎️ Pedido nuevo · '.$mesa, 'Pidieron desde la carta'.($total ? ' · S/ '.number_format($total, 2) : '').'. Toca para revisarlo.'],
            'CUENTA' => ['🧾 Piden la cuenta · '.$mesa, 'El cliente quiere pagar.'],
            default => ['🙋 Llaman al mozo · '.$mesa, 'El cliente necesita atención.'],
        };
        self::encolar($sucursal, 'mozo', ['titulo' => $titulo, 'cuerpo' => $cuerpo, 'url' => route('comandas.seleccion'), 'etiqueta' => 'carta-'.$tipo.'-'.$mesa]);
    }

    /** Delivery o recojo por la carta: solo a caja y al administrador, que son quienes lo confirman */
    public static function pedidoWeb(int $sucursal, string $tipo, string $cliente, float $total): void
    {
        self::encolar($sucursal, 'mozo', ['titulo' => $tipo.' por confirmar · S/ '.number_format($total, 2), 'cuerpo' => $cliente.' pidió por la carta. Toca para confirmarlo.',
            'url' => route('comandas.seleccion'), 'etiqueta' => 'carta-web-'.uniqid()], true);
    }

    /** Cocina despachó platos: a todos los mozos de la sucursal */
    public static function platoListo(int $ticketId, array $itemIds): void
    {
        $ticket = DB::table('cocina_tickets')->where('id', $ticketId)->first();
        if (! $ticket || ! $itemIds) {
            return;
        }
        $platos = DB::table('cocina_items')->whereIn('id', $itemIds)->where('anulado', 0)->get(['descripcion', 'cantidad'])
            ->map(fn ($i) => rtrim(rtrim(number_format((float) $i->cantidad, 2, '.', ''), '0'), '.').' '.$i->descripcion)->implode(', ');
        if ($platos === '') {
            return;
        }
        self::encolar((int) $ticket->id_empresa_negocio, 'mozo', ['titulo' => '🍽️ Listo para llevar · '.($ticket->destino ?: 'Pedido'),
            'cuerpo' => mb_strimwidth($platos, 0, 160, '…'), 'url' => route('comandas.seleccion'), 'etiqueta' => 'listo-'.$ticketId]);
    }

    /**
     * Para el dueño: algo que conviene saber al momento. Sale solo si lo que lo causó se guardó (después del commit).
     */
    public static function alDueno(int $sucursal, string $titulo, string $cuerpo, ?string $url = null, bool $telegram = true): void
    {
        $aviso = ['titulo' => $titulo, 'cuerpo' => mb_strimwidth($cuerpo, 0, 180, '…'), 'url' => $url ?? route('dueno.index', ['ver' => 'alertas']),
            'etiqueta' => 'dueno-'.substr(md5($titulo.$cuerpo), 0, 10)];
        DB::afterCommit(fn () => self::encolar($sucursal, 'dueno', $aviso));
        // También al Telegram de los administradores que pidieron las alertas (Mantenimiento › Avisos por Telegram).
        // $telegram = false: avisos que en Telegram tienen su propia opción (resumen, pedidos de almacén, encuestas…)
        if ($telegram) {
            DB::afterCommit(fn () => AvisosTelegram::alerta($sucursal, $titulo, $cuerpo));
        }
    }

    /** @param  array{titulo: string, cuerpo: string, url: string, etiqueta: string}  $aviso */
    private static function encolar(int $sucursal, string $para, array $aviso, bool $soloCaja = false): void
    {
        if (! self::configurado() || ! $sucursal || ($para === 'mozo' && ! self::usaQrDeMesas($sucursal))) {
            return;
        }
        if (! self::$pendientes) {
            app()->terminating(fn () => self::enviar());
        }
        self::$pendientes[] = ['sucursal' => $sucursal, 'para' => $para, 'aviso' => $aviso, 'caja' => $soloCaja];
    }

    /** Solo las sucursales que reciben pedidos por la carta (en la mesa o de fuera) tienen avisos al celular */
    public static function usaQrDeMesas(int $sucursal): bool
    {
        $negocio = $sucursal ? DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first() : null;

        return $negocio && ($negocio->carta_pedido_mesa || PedidoCarta::recibe($negocio));
    }

    /** Manda lo acumulado y borra los equipos que ya no aceptan avisos (desinstalaron o quitaron el permiso) */
    public static function enviar(): void
    {
        $pendientes = self::$pendientes;
        self::$pendientes = [];
        if (! $pendientes) {
            return;
        }
        try {
            if (! Schema::hasTable('push_suscripciones')) {
                return;
            }
            $push = null;
            foreach ($pendientes as $p) {
                $equipos = DB::table('push_suscripciones')->where('id_empresa_negocio', $p['sucursal'])->where($p['para'], true)
                    ->when($p['caja'], fn ($q) => $q->whereIn('IdUsuario', DB::table('role_user')->whereIn('role_id', [2, 4])->select('user_IdUsuario')))->get();
                if ($equipos->isEmpty()) {
                    continue;
                }
                $push ??= new WebPush(['VAPID' => ['subject' => config('services.push.contacto'),
                    'publicKey' => config('services.push.publica'), 'privateKey' => config('services.push.privada')]], ['TTL' => 600, 'urgency' => 'high'], logger: app('log'));
                foreach ($equipos as $e) {
                    $push->queueNotification(Subscription::create(['endpoint' => $e->endpoint, 'keys' => ['p256dh' => $e->p256dh, 'auth' => $e->auth]]),
                        json_encode($p['aviso'], JSON_UNESCAPED_UNICODE));
                }
            }
            if (! $push) {
                return;
            }
            foreach ($push->flush() as $reporte) {
                if ($reporte->isSubscriptionExpired()) {
                    self::quitar($reporte->getEndpoint());
                }
            }
        } catch (\Throwable) {
            // Sin aviso al celular igual queda la campanita en mesas y la alerta en el panel del dueño
        }
    }
}

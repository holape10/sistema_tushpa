<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La comanda que se está armando (mesa, productos, mozo...), guardada aparte y con una clave por pantalla abierta.
 *
 * Antes vivía solo en la sesión, que es una para todo el navegador: abrir las mesas en otra pestaña la borraba, y el
 * refresco de las mesas (cada 10 s) podía volver a escribir la sesión de antes, sin la mesa elegida. El mozo veía sus
 * productos y al enviar salía "La sesión de la comanda expiró".
 */
class ComandaAbierta
{
    public const CLAVES = ['comanda_cart', 'comanda_order_type', 'comanda_mesa_id', 'comanda_mesa_nombre', 'comanda_pedido_id', 'comanda_eliminados', 'comanda_reserva_id', 'comanda_mot_id', 'comanda_prom_id', 'comanda_mozo_id'];

    private const HORAS = 12;

    /** Clave de la comanda de la pantalla que hace la petición (cabecera X-Comanda o ?c= al recargar) */
    public static function clave(Request $request): ?string
    {
        $clave = (string) ($request->header('X-Comanda') ?: $request->query('c'));

        return preg_match('/^[A-Za-z0-9]{20}$/', $clave) ? $clave : null;
    }

    /** Por base de datos y usuario: nadie abre la comanda de otro */
    public static function llave(string $clave): string
    {
        return 'comanda:'.DB::connection()->getDatabaseName().':'.Auth::id().':'.$clave;
    }

    /**
     * Pone en la sesión la comanda de esa pantalla, para trabajar con ella en esta petición.
     *
     * @return array{enviada?: array<string, mixed>}|null null si ya no existe; con 'enviada' si ya se mandó a cocina
     */
    public static function cargar(string $clave): ?array
    {
        $guardada = Cache::get(self::llave($clave));
        if (! is_array($guardada)) {
            // Se limpió la caché (una actualización del sistema): sirve la de la sesión si es de esta misma pantalla
            return session('comanda_clave') === $clave && session('comanda_order_type') ? [] : null;
        }
        if (isset($guardada['enviada'])) {
            return $guardada;
        }
        session()->forget(self::CLAVES);
        session()->put($guardada + ['comanda_clave' => $clave]);

        return [];
    }

    public static function guardar(string $clave): void
    {
        session()->put('comanda_clave', $clave);
        Cache::put(self::llave($clave), array_filter(session()->only(self::CLAVES), fn ($v) => $v !== null), now()->addHours(self::HORAS));
    }

    /**
     * Ya se mandó: si la respuesta se perdió por el internet y vuelven a tocar "Enviar", no se duplica el pedido
     *
     * @param  array<string, mixed>  $respuesta
     */
    public static function enviada(string $clave, array $respuesta): void
    {
        Cache::put(self::llave($clave), ['enviada' => $respuesta], now()->addHours(self::HORAS));
    }
}

<?php

namespace App\Support;

use App\Jobs\AvisoTelegramRastreo;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Rastreo por Telegram: quien sigue una guía del courier toca "Avisarme por Telegram", da Iniciar al bot (el de la marca
 * de la empresa, o el de TUSHPA) y desde ahí le llega un mensaje cada vez que el envío avanza. Al entregarse (o anularse)
 * se le avisa por última vez y deja de seguirlo.
 */
class TelegramRastreo
{
    /** Cuántos Telegram pueden seguir una misma guía (remitente, destinatario y alguien más) */
    public const MAXIMO = 5;

    /** Estados con los que el envío termina: después de avisar, ya no se sigue */
    private const FINALES = ['ENTREGADO', 'ANULADO', 'DEVUELTO'];

    public static function disponible(): bool
    {
        return Schema::connection('central')->hasTable('telegram_seguimientos');
    }

    /** ¿Hay un bot por el que avisar? (el de la marca de la empresa o el de TUSHPA); sin bot, el botón no se muestra */
    public static function hayBot(): bool
    {
        if (! self::disponible()) {
            return false;
        }
        $marca = DB::connection('central')->table('clientes')->where('base_datos', Tenancy::baseActual())->value('marca_id');

        return (bool) (TelegramCitas::tokenDeMarca($marca ? (int) $marca : null) ?: TelegramCitas::token());
    }

    /** El enlace t.me/bot?start=CODIGO para seguir una guía (null si no hay bot o ya la siguen demasiados) */
    public static function enlace(string $guia): ?string
    {
        if (! self::disponible()) {
            return null;
        }
        $base = Tenancy::baseActual();
        $marca = DB::connection('central')->table('clientes')->where('base_datos', $base)->value('marca_id');
        $propio = TelegramCitas::tokenDeMarca($marca ? (int) $marca : null);
        $bot = TelegramCitas::bot($propio);
        if (! $bot) {
            return null;
        }
        $tabla = DB::connection('central')->table('telegram_seguimientos');
        if ((clone $tabla)->where('base', $base)->where('referencia', $guia)->whereNotNull('chat_id')->count() >= self::MAXIMO) {
            return null;
        }
        // Los enlaces que nadie usó en un día ya no sirven
        (clone $tabla)->whereNull('chat_id')->where('created_at', '<', now()->subDay())->delete();
        $codigo = Str::lower(Str::random(16));
        $tabla->insert(['codigo' => $codigo, 'base' => $base, 'referencia' => $guia, 'marca_id' => $propio ? (int) $marca : null, 'created_at' => now()]);

        return "https://t.me/{$bot}?start={$codigo}";
    }

    /** ¿Algún Telegram ya sigue esta guía? */
    public static function siguiendo(string $guia): bool
    {
        return self::disponible() && DB::connection('central')->table('telegram_seguimientos')->where('base', Tenancy::baseActual())
            ->where('referencia', $guia)->whereNotNull('chat_id')->exists();
    }

    /**
     * El /start de un enlace de rastreo (lo llama TelegramCitas al leer los mensajes del bot). Devuelve false si el
     * código no es de un rastreo.
     */
    public static function vincular(string $codigo, string $chat, string $nombre): bool
    {
        if (! self::disponible()) {
            return false;
        }
        $fila = DB::connection('central')->table('telegram_seguimientos')->where('codigo', $codigo)->first();
        if (! $fila) {
            return false;
        }
        // El mismo Telegram que ya seguía la guía: se queda uno solo
        DB::connection('central')->table('telegram_seguimientos')->where('base', $fila->base)->where('referencia', $fila->referencia)
            ->where('chat_id', $chat)->where('id', '!=', $fila->id)->delete();
        DB::connection('central')->table('telegram_seguimientos')->where('id', $fila->id)
            ->update(['chat_id' => $chat, 'nombre' => mb_substr($nombre, 0, 120) ?: null, 'vinculado_at' => now()]);
        $estado = Tenancy::en($fila->base, fn () => self::estadoActual($fila->referencia));
        TelegramCitas::enviar($chat, "✅ Listo. Te aviso aquí cada vez que tu envío {$fila->referencia} avance.".($estado ? "\n\nAhora: {$estado}" : ''));

        return true;
    }

    /** "En camino (LIMA → CUSCO)" del envío, para el mensaje de bienvenida */
    private static function estadoActual(string $guia): ?string
    {
        $e = DB::table('cou_envios')->where('codigo', $guia)->first(['estado', 'origen_id', 'destino_id']);
        if (! $e) {
            return null;
        }
        $ciudades = DB::table('cou_agencias')->whereIn('age_id', [$e->origen_id, $e->destino_id])->pluck('ciudad', 'age_id');

        return (Courier::ESTADOS[$e->estado][0] ?? $e->estado).' ('.($ciudades[$e->origen_id] ?? '').' → '.($ciudades[$e->destino_id] ?? '').')';
    }

    /**
     * Avisa a quienes siguen la guía que su envío avanzó (en segundo plano: no hace esperar a la agencia).
     */
    public static function avisar(object $envio, string $estado, ?string $detalle): void
    {
        if (! self::disponible()) {
            return;
        }
        $base = Tenancy::baseActual();
        $chats = DB::connection('central')->table('telegram_seguimientos')->where('base', $base)->where('referencia', $envio->codigo)
            ->whereNotNull('chat_id')->get(['chat_id', 'marca_id'])
            ->map(fn ($c) => ['chat' => (string) $c->chat_id, 'marca' => $c->marca_id ? (int) $c->marca_id : null])->all();
        if (! $chats) {
            return;
        }
        $icono = ['EN_TRANSITO' => '🚚', 'EN_DESTINO' => '🏢', 'EN_REPARTO' => '🛵', 'ENTREGADO' => '✅', 'DEVUELTO' => '↩️', 'ANULADO' => '🚫'][$estado] ?? '📦';
        $texto = "{$icono} Envío {$envio->codigo}: ".($detalle ?: (Courier::ESTADOS[$estado][0] ?? $estado))
            ."\n".Courier::urlRastreo($envio->codigo);
        if (in_array($estado, self::FINALES, true)) {
            DB::connection('central')->table('telegram_seguimientos')->where('base', $base)->where('referencia', $envio->codigo)->delete();
        }
        Colas::despachar(new AvisoTelegramRastreo($chats, $texto));
    }
}

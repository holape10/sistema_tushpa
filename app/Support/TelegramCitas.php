<?php

namespace App\Support;

use App\Models\Central\Marca;
use App\Support\Asistente\TelegramAsistente;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Recordatorios de citas por Telegram, gratis: un bot (uno para todas las empresas) le escribe al doctor. Telegram solo
 * deja que un bot le escriba a quien antes le escribió, por eso cada doctor se vincula una vez: abre el enlace
 * t.me/elbot?start=CODIGO y toca Iniciar; el sistema lee ese mensaje (getUpdates) y anota su chat.
 *
 * Una marca puede tener su propio bot (ALERTAS WS): sus clientes se vinculan con ese y sus avisos salen por él. Cada
 * vínculo guarda su bot (marca_id; sin marca = el de TUSHPA), porque un bot solo le escribe a quien le dio Iniciar.
 */
class TelegramCitas
{
    /** Mientras se leen los mensajes de un bot, las respuestas salen por ese mismo bot */
    private static ?string $tokenEnUso = null;

    /** El bot de TUSHPA */
    public static function token(): ?string
    {
        return config('services.telegram.citas_token') ?: (config('services.telegram.token') ?: null);
    }

    public static function configurado(): bool
    {
        return self::token() !== null;
    }

    /** Usuario del bot (para el enlace t.me/...), se pregunta una vez al día */
    public static function bot(?string $token = null): ?string
    {
        $token ??= self::token();
        if (! $token) {
            return null;
        }

        return Cache::remember('telegram-citas-bot:'.md5($token), now()->addDay(), function () use ($token) {
            try {
                return Http::timeout(8)->get('https://api.telegram.org/bot'.$token.'/getMe')->json('result.username');
            } catch (\Throwable) {
                return null;
            }
        });
    }

    /** El bot propio de una marca (null si no tiene: se usa el de TUSHPA) */
    public static function tokenDeMarca(?int $marca): ?string
    {
        if (! $marca || ! Schema::connection('central')->hasColumn('marcas', 'telegram_token')) {
            return null;
        }
        try {
            return Marca::where('id', $marca)->where('activa', true)->first()?->telegram_token ?: null;
        } catch (\Throwable) {
            // Un token que ya no se puede descifrar (cambió la APP_KEY): se sigue con el de TUSHPA
            return null;
        }
    }

    /** La marca de una empresa (por su base) o, en el panel, la del usuario */
    public static function marcaDe(string $base, int $usuario): ?int
    {
        $marca = $base === self::PANEL
            ? DB::connection('central')->table('superadmins')->where('id', $usuario)->value('marca_id')
            : DB::connection('central')->table('clientes')->where('base_datos', $base)->value('marca_id');

        return $marca ? (int) $marca : null;
    }

    /**
     * Por qué bot se le escribe a un chat: el que lee sus mensajes en este momento o, si no, aquel con el que se vinculó
     * (primero su vínculo en la empresa conectada). Los chats sin vínculo (los antiguos) siguen con el de TUSHPA.
     */
    public static function tokenPara(string $chat): ?string
    {
        if (self::$tokenEnUso) {
            return self::$tokenEnUso;
        }
        if ($chat !== '' && Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id')) {
            $vinculo = DB::connection('central')->table('telegram_vinculos')->where('chat_id', $chat)
                ->orderByRaw('base = ? desc', [Tenancy::baseActual()])->orderByDesc('id')->first(['marca_id']);
            if ($vinculo?->marca_id && ($propio = self::tokenDeMarca((int) $vinculo->marca_id))) {
                return $propio;
            }
        }

        return self::token();
    }

    /** Base "de mentira" de los usuarios del panel TUSHPA (su agenda), para no confundirlos con los de una empresa */
    public const PANEL = 'panel';

    /**
     * El enlace para que el doctor (o un usuario del panel, con $base = PANEL) se vincule. Cada vez uno nuevo; el
     * anterior deja de servir.
     */
    public static function enlace(int $usuario, ?string $base = null): ?string
    {
        $base ??= Tenancy::baseActual();
        // Los clientes de una marca con bot propio se vinculan con ese bot
        $marca = Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id') ? self::marcaDe($base, $usuario) : null;
        $propio = self::tokenDeMarca($marca);
        $bot = self::bot($propio);
        if (! $bot) {
            return null;
        }
        $codigo = Str::lower(Str::random(16));
        DB::connection('central')->table('telegram_vinculos')->where('base', $base)->where('IdUsuario', $usuario)->whereNull('chat_id')->delete();
        DB::connection('central')->table('telegram_vinculos')->insert(['codigo' => $codigo, 'base' => $base, 'IdUsuario' => $usuario, 'created_at' => now()]
            + ($propio ? ['marca_id' => $marca] : []));

        return "https://t.me/{$bot}?start={$codigo}";
    }

    /**
     * Lee lo que le escribieron al bot: cada "/start CODIGO" vincula al doctor de ese código (de cualquier empresa).
     * Devuelve cuántos se vincularon.
     */
    public static function recibir(): int
    {
        if (! Schema::connection('central')->hasTable('telegram_vinculos')) {
            return 0;
        }
        $vinculados = 0;
        foreach (self::bots() as $marca => $token) {
            self::$tokenEnUso = $token;
            try {
                $vinculados += self::recibirDe($token, $marca ?: null);
            } finally {
                self::$tokenEnUso = null;
            }
        }

        return $vinculados;
    }

    /**
     * El bot de TUSHPA (clave 0) y el de cada marca que tiene uno propio.
     *
     * @return array<int, string>
     */
    private static function bots(): array
    {
        $bots = self::token() ? [0 => self::token()] : [];
        if (Schema::connection('central')->hasColumn('marcas', 'telegram_token') && Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id')) {
            foreach (Marca::where('activa', true)->whereNotNull('telegram_token')->pluck('id') as $id) {
                if (($propio = self::tokenDeMarca((int) $id)) && ! in_array($propio, $bots, true)) {
                    $bots[(int) $id] = $propio;
                }
            }
        }

        return $bots;
    }

    /** Lee los mensajes de un bot; quien se vincula con él queda anotado con ese bot ($marca, o null el de TUSHPA) */
    private static function recibirDe(string $token, ?int $marca): int
    {
        $clave = 'telegram-citas-offset:'.md5($token);
        try {
            $r = Http::timeout(10)->get('https://api.telegram.org/bot'.$token.'/getUpdates', ['offset' => (int) Cache::get($clave, 0), 'timeout' => 0]);
        } catch (\Throwable) {
            return 0;
        }
        $vinculados = 0;
        foreach ((array) $r->json('result') as $u) {
            Cache::forever($clave, (int) $u['update_id'] + 1);
            $mensaje = $u['message'] ?? null;
            if (! $mensaje || ! preg_match('#^/start\s+([a-z0-9]{16})$#i', trim((string) ($mensaje['text'] ?? '')), $m)) {
                // Un Telegram ya vinculado le pregunta al Asistente IA de su empresa; si no, se le pide vincularlo
                if ($mensaje && isset($mensaje['chat']['id'])
                    && ! TelegramAsistente::recibir((string) $mensaje['chat']['id'], (string) ($mensaje['text'] ?? ''))) {
                    self::enviar((string) $mensaje['chat']['id'], 'Hola 👋 Para recibir aquí tus avisos, toca "Vincular Telegram" en el sistema.');
                }

                continue;
            }
            $nombre = trim(($mensaje['from']['first_name'] ?? '').' '.($mensaje['from']['last_name'] ?? ''));
            // Un cliente que sigue su envío del courier (no es usuario del sistema)
            if (TelegramRastreo::vincular(Str::lower($m[1]), (string) $mensaje['chat']['id'], $nombre)) {
                continue;
            }
            $fila = DB::connection('central')->table('telegram_vinculos')->where('codigo', Str::lower($m[1]))->first();
            if (! $fila) {
                self::enviar((string) $mensaje['chat']['id'], 'Ese enlace ya no sirve. Pide uno nuevo en el sistema de tu clínica.');

                continue;
            }
            $chat = (string) $mensaje['chat']['id'];
            // El mismo Telegram vinculado otra vez: se queda el nuevo vínculo (no se cuenta dos veces). Hasta 3 por usuario
            DB::connection('central')->table('telegram_vinculos')->where('base', $fila->base)->where('IdUsuario', $fila->IdUsuario)
                ->where('chat_id', $chat)->where('id', '!=', $fila->id)->delete();
            $ya = DB::connection('central')->table('telegram_vinculos')->where('base', $fila->base)->where('IdUsuario', $fila->IdUsuario)
                ->whereNotNull('chat_id')->where('id', '!=', $fila->id)->count();
            if ($ya >= self::MAX_PANEL) {
                DB::connection('central')->table('telegram_vinculos')->where('id', $fila->id)->delete();
                self::enviar($chat, 'Ese usuario ya tiene '.self::MAX_PANEL.' Telegram vinculados. Quita uno '
                    .($fila->base === self::PANEL ? 'en la Agenda del panel' : 'en Mantenimiento › Avisos por Telegram').' y vuelve a intentarlo.');

                continue;
            }
            DB::connection('central')->table('telegram_vinculos')->where('id', $fila->id)
                ->update(['chat_id' => (string) $mensaje['chat']['id'], 'nombre' => mb_substr($nombre, 0, 120) ?: null, 'vinculado_at' => now()]
                    + (Schema::connection('central')->hasColumn('telegram_vinculos', 'marca_id') ? ['marca_id' => $marca] : []));
            self::enviar((string) $mensaje['chat']['id'], '✅ Listo'.($nombre ? ", {$nombre}" : '').'. Desde ahora te llegarán aquí tus avisos: '
                .($fila->base === self::PANEL ? 'los recordatorios de tu agenda y las alertas de tus empresas.'
                    : 'tus avisos del sistema. Si eres el administrador, también puedes preguntarme por tu negocio: "¿cuánto vendí hoy?"'));
            if ($fila->base === self::PANEL) {
                DB::connection('central')->table('superadmins')->where('id', $fila->IdUsuario)->whereNull('telegram_chat_id')->update(['telegram_chat_id' => $chat]);
            }
            $vinculados++;
        }

        return $vinculados;
    }

    /** Cuántos Telegram puede vincular cada usuario, del panel o de una empresa (por ejemplo su celular, el de su socio y el de su encargado) */
    public const MAX_PANEL = 3;

    /**
     * Los Telegram vinculados de un usuario del panel (id, chat_id, nombre, vinculado_at).
     *
     * @return Collection<int, object>
     */
    public static function vinculosPanel(int $usuario): Collection
    {
        if (! Schema::connection('central')->hasTable('telegram_vinculos')) {
            return collect();
        }

        return DB::connection('central')->table('telegram_vinculos')->where('base', self::PANEL)->where('IdUsuario', $usuario)
            ->whereNotNull('chat_id')->orderBy('id')->get(['id', 'chat_id', 'nombre', 'vinculado_at'])->unique('chat_id')->values();
    }

    /**
     * Los chats a los que se le avisa a un usuario del panel: sus Telegram vinculados (y el antiguo, si quedó solo en su ficha).
     *
     * @return list<string>
     */
    public static function chatsPanel(int $usuario): array
    {
        $chats = self::vinculosPanel($usuario)->pluck('chat_id')->map(fn ($c) => (string) $c);
        if ($chats->isEmpty() && ($antiguo = DB::connection('central')->table('superadmins')->where('id', $usuario)->value('telegram_chat_id'))) {
            $chats->push((string) $antiguo);
        }

        return $chats->unique()->values()->all();
    }

    /** Quita uno de los Telegram del usuario del panel (o todos); su ficha queda con otro que siga vinculado */
    public static function quitarPanel(int $usuario, ?int $vinculo = null): void
    {
        DB::connection('central')->table('telegram_vinculos')->where('base', self::PANEL)->where('IdUsuario', $usuario)
            ->when($vinculo, fn ($q) => $q->where('id', $vinculo))->delete();
        DB::connection('central')->table('superadmins')->where('id', $usuario)
            ->update(['telegram_chat_id' => self::vinculosPanel($usuario)->first()?->chat_id]);
    }

    /**
     * Los Telegram vinculados de un usuario de la empresa conectada (id, chat_id, nombre).
     *
     * @return Collection<int, object>
     */
    public static function vinculos(int $usuario): Collection
    {
        if (! Schema::connection('central')->hasTable('telegram_vinculos')) {
            return collect();
        }

        return DB::connection('central')->table('telegram_vinculos')->where('base', Tenancy::baseActual())->where('IdUsuario', $usuario)
            ->whereNotNull('chat_id')->orderBy('id')->get(['id', 'chat_id', 'nombre'])->unique('chat_id')->values();
    }

    /**
     * Todos los Telegram a los que se le avisa a un usuario de la empresa: los vinculados y el de su ficha.
     *
     * @return list<string>
     */
    public static function chatsDe(int $usuario, ?string $principal = null): array
    {
        $vinculados = self::vinculos($usuario)->pluck('chat_id')->map(fn ($c) => (string) $c)->all();

        return array_values(array_unique(array_filter([...$vinculados, (string) $principal])));
    }

    /** Quita uno de los Telegram del usuario de la empresa; su ficha queda con otro que siga vinculado */
    public static function quitarVinculo(int $usuario, int $vinculo): void
    {
        DB::connection('central')->table('telegram_vinculos')->where('base', Tenancy::baseActual())->where('IdUsuario', $usuario)->where('id', $vinculo)->delete();
        DB::table('users')->where('IdUsuario', $usuario)->update(['telegram_chat_id' => self::vinculos($usuario)->first()?->chat_id]);
    }

    /** Pasa a los usuarios de la empresa conectada los chats que se vincularon */
    public static function sincronizar(): void
    {
        if (! Schema::connection('central')->hasTable('telegram_vinculos') || ! Schema::hasColumn('users', 'telegram_chat_id')) {
            return;
        }
        // La ficha guarda el primero que se vinculó (los demás se leen con chatsDe)
        foreach (DB::connection('central')->table('telegram_vinculos')->where('base', Tenancy::baseActual())->whereNotNull('chat_id')
            ->orderByDesc('id')->get()->unique('IdUsuario') as $v) {
            $primero = DB::connection('central')->table('telegram_vinculos')->where('base', Tenancy::baseActual())->where('IdUsuario', $v->IdUsuario)
                ->whereNotNull('chat_id')->orderBy('id')->value('chat_id');
            DB::table('users')->where('IdUsuario', $v->IdUsuario)->update(['telegram_chat_id' => $primero]);
        }
    }

    public static function desvincular(int $usuario): void
    {
        DB::table('users')->where('IdUsuario', $usuario)->update(['telegram_chat_id' => null]);
        DB::connection('central')->table('telegram_vinculos')->where('base', Tenancy::baseActual())->where('IdUsuario', $usuario)->delete();
    }

    /** @return array{0: bool, 1: string} */
    public static function enviar(string $chat, string $texto): array
    {
        $token = self::tokenPara($chat);
        if (! $token) {
            return [false, 'Telegram no está configurado en el servidor.'];
        }
        try {
            $r = Http::timeout(10)->asForm()->post('https://api.telegram.org/bot'.$token.'/sendMessage',
                ['chat_id' => $chat, 'text' => mb_substr($texto, 0, 4000), 'disable_web_page_preview' => 'true']);
        } catch (\Throwable $e) {
            return [false, mb_substr('Sin conexión con Telegram: '.$e->getMessage(), 0, 250)];
        }

        return $r->json('ok') ? [true, 'Telegram'] : [false, mb_substr('Telegram: '.($r->json('description') ?: 'error '.$r->status()), 0, 250)];
    }
}

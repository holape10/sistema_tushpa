<?php

namespace App\Support;

use App\Models\Central\Cliente;
use App\Models\Central\Marca;
use App\Support\Impresion\ComprobantePdf;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobantes por Telegram a los clientes que también usan el sistema: cuando la empresa dueña del sistema (la de una
 * marca, ej. WILCAT SYSTEMS, o las de TELEGRAM_EMISORES) le emite una factura o boleta a una empresa que usa el sistema,
 * el PDF le llega solo a los administradores de esa empresa que activaron Avisos por Telegram (el mismo bot).
 * Solo esas empresas pueden mandar por el bot: una tienda cualquiera no le escribe a otra. Se activa en la sucursal.
 * Se manda al terminar la petición (no hace esperar la venta) y cada envío queda anotado en envios_telegram.
 */
class ComprobantesTelegram
{
    /** Comprobantes que se mandan */
    public const TIPOS = ['01', '03', '07', '08'];

    /** @var list<array{base: string, id: int}> */
    private static array $pendientes = [];

    /** ¿Esta empresa puede mandar comprobantes por el bot? (la de una marca o una de TELEGRAM_EMISORES) */
    public static function emisorPermitido(string $ruc): bool
    {
        if ($ruc === '' || ! TelegramCitas::configurado()) {
            return false;
        }
        $propias = array_filter(array_map('trim', explode(',', (string) config('services.telegram.emisores'))));

        return in_array($ruc, $propias, true) || rescue(fn () => Marca::where('ruc', $ruc)->exists(), false, false);
    }

    /** ¿La sucursal tiene prendido el envío y puede usarlo? */
    public static function activo(int $sucursal): bool
    {
        if (! Schema::hasColumn('empresa_negocios', 'telegram_comprobantes')) {
            return false;
        }
        $s = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first(['IdEmpresa', 'telegram_comprobantes']);

        return $s && $s->telegram_comprobantes && self::emisorPermitido((string) $s->IdEmpresa);
    }

    /** Recién emitido: si corresponde, se manda al terminar la petición (fuera de cualquier transacción) */
    public static function encolar(int $cabId): void
    {
        try {
            $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->first(['tdocod', 'ccandi', 'IdEmpresa', 'id_empresa_negocio']);
            if (! $cab || ! in_array($cab->tdocod, self::TIPOS, true) || ! preg_match('/^\d{8}$|^\d{11}$/', (string) $cab->ccandi)
                || $cab->ccandi === $cab->IdEmpresa || ! self::activo((int) $cab->id_empresa_negocio)) {
                return;
            }
        } catch (\Throwable $e) {
            report($e);

            return;
        }
        if (! self::$pendientes) {
            app()->terminating(fn () => self::enviarPendientes());
        }
        self::$pendientes[] = ['base' => Tenancy::baseActual(), 'id' => $cabId];
    }

    public static function enviarPendientes(): void
    {
        $pendientes = self::$pendientes;
        self::$pendientes = [];
        foreach ($pendientes as $p) {
            try {
                self::enBase($p['base'], fn () => self::enviar($p['id']));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Los chats de Telegram de los administradores de esa empresa (en cada sistema activo de ese RUC o DNI).
     *
     * @return list<string>
     */
    public static function destinos(string $documento): array
    {
        if (! preg_match('/^\d{8}$|^\d{11}$/', $documento)) {
            return [];
        }
        $chats = [];
        foreach (Cliente::where('ruc', $documento)->where('estado', 'ACTIVO')->pluck('base_datos') as $base) {
            try {
                $chats = [...$chats, ...self::enBase((string) $base, fn () => Schema::hasColumn('users', 'telegram_chat_id')
                    ? AvisosTelegram::administradores($documento)->filter(fn ($a) => $a->telegram_chat_id)
                        ->flatMap(fn ($a) => TelegramCitas::chatsDe((int) $a->IdUsuario, (string) $a->telegram_chat_id))->all() : [])];
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return array_values(array_unique($chats));
    }

    /**
     * Manda el PDF del comprobante a los administradores de la empresa cliente y lo anota. Solo, una vez; con $forzar
     * (el botón del Panel de ventas) se vuelve a mandar.
     *
     * @return int a cuántos chats llegó
     */
    public static function enviar(int $cabId, bool $forzar = false): int
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cabId)->first();
        if (! $cab || (! $forzar && DB::table('envios_telegram')->where('IdCpe_cabecera', $cabId)->where('enviados', '>', 0)->exists())) {
            return 0;
        }
        $chats = self::destinos((string) $cab->ccandi);
        if (! $chats) {
            return 0;
        }
        [$nombre, $pdf] = ComprobantePdf::generar($cabId);
        $emisor = DB::table('empresa_negocios')->where('id_empresa_negocio', $cab->id_empresa_negocio)->value('nombre_comercial')
            ?: DB::table('empresa')->where('IdEmpresa', $cab->IdEmpresa)->value('NomEmpresa');
        $tipo = DB::table('tipo_documento')->where('tdocod', $cab->tdocod)->value('tdodes') ?: 'Comprobante';
        $numero = $cab->serdoc.'-'.str_pad((string) $cab->numdoc, 8, '0', STR_PAD_LEFT);
        $texto = '🧾 <b>'.e($emisor).'</b> te envió tu '.e($tipo).' <b>'.$numero.'</b> por <b>'.($cab->moncod === 'USD' ? 'US$' : 'S/').' '
            .number_format((float) $cab->ccaitv, 2).'</b>';

        $enviados = 0;
        $error = null;
        foreach ($chats as $chat) {
            try {
                $r = Http::timeout(20)->attach('document', $pdf, $nombre)
                    ->post('https://api.telegram.org/bot'.TelegramCitas::tokenPara((string) $chat).'/sendDocument', ['chat_id' => $chat, 'caption' => $texto, 'parse_mode' => 'HTML']);
                $r->json('ok') ? $enviados++ : $error = mb_substr((string) ($r->json('description') ?: 'error '.$r->status()), 0, 250);
            } catch (\Throwable $e) {
                $error = mb_substr('Sin conexión con Telegram: '.$e->getMessage(), 0, 250);
            }
        }
        DB::table('envios_telegram')->upsert([['IdCpe_cabecera' => $cabId, 'enviados' => $enviados, 'error' => $enviados ? null : $error, 'created_at' => now()]],
            ['IdCpe_cabecera'], ['enviados', 'error', 'created_at']);

        return $enviados;
    }

    /** @return array<int, int> id del comprobante => a cuántos chats llegó (para marcar ✈️ en las listas) */
    public static function enviados(array $ids): array
    {
        if (! $ids || ! Schema::hasTable('envios_telegram')) {
            return [];
        }

        return DB::table('envios_telegram')->whereIn('IdCpe_cabecera', $ids)->where('enviados', '>', 0)
            ->pluck('enviados', 'IdCpe_cabecera')->map(fn ($n) => (int) $n)->all();
    }

    /** La misma base no se vuelve a conectar (dentro de una petición de esa empresa) */
    private static function enBase(string $base, callable $fn): mixed
    {
        return $base === Tenancy::baseActual() ? $fn() : Tenancy::en($base, $fn);
    }
}

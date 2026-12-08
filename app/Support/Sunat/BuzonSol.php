<?php

namespace App\Support\Sunat;

use App\Models\Central\Cliente;
use App\Models\Empresa;
use App\Support\AvisosTelegram;
use App\Support\Estudio;
use Carbon\Carbon;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Buzón SOL de SUNAT: el sistema entra con la clave SOL de la empresa (o un usuario secundario solo para el buzón),
 * lee la lista de notificaciones con un Chrome real (deploy/buzon-sol/revisar.mjs; SUNAT corta los navegadores
 * ocultos), guarda las nuevas y avisa por Telegram. Solo LEE la lista: no abre ninguna notificación, así que en SUNAT
 * siguen "no leídas" y la fecha legal no cambia. Si no pudo entrar, lo dice; nunca da a entender "no tienes nada".
 */
class BuzonSol
{
    /** Los dos buzones de SUNAT (lo legal y los avisos) y la casilla electrónica de SUNAFIL */
    public const BUZONES = ['NOTIFICACIONES' => 'Notificaciones', 'MENSAJES' => 'Mensajes', 'SUNAFIL' => 'SUNAFIL'];

    public const URL_SUNAFIL = 'https://casillaelectronica.sunafil.gob.pe/si.inbox/Login/Empresa';

    /** Lo que vuelve el lector cuando SUNAT confirmó la lista (con mensajes o vacía) */
    public const LEIDO = ['OK', 'VACIO'];

    public const ESTADOS = [
        'OK' => 'Revisado', 'VACIO' => 'Revisado: buzón vacío', 'CAPTCHA' => 'SUNAT pidió captcha', 'LOGIN_FALLIDO' => 'Clave SOL rechazada',
        'SESION_ACTIVA' => 'Había otra sesión abierta', 'TIMEOUT' => 'SUNAT no respondió', 'SIN_CONFIRMAR' => 'No se pudo leer la lista',
        'SIN_CLAVE' => 'Falta la clave SOL', 'ERROR' => 'Error al revisar',
    ];

    /** Notificaciones que hay que atender pronto */
    private const URGENTES = '/COACTIV|EMBARGO|REQUERIMIENTO|ORDEN(ES)? DE PAGO|RESOLUCI[OÓ]N DE (MULTA|DETERMINACI|INTENDENCIA)|MULTA|ESQUELA|CITACI[OÓ]N|FISCALIZACI[OÓ]N|CIERRE|INSPECCI[OÓ]N|SANCI[OÓ]N|INFRACCI[OÓ]N/iu';

    /** @var (callable(array{ruc: string, usuario: string, clave: string}): array)|null En las pruebas, en vez de abrir Chrome */
    public static $lector = null;

    /** @var array<string, bool> por base (la campanita lo pregunta en cada pantalla) */
    private static array $hay = [];

    public static function disponible(): bool
    {
        $base = (string) DB::connection()->getDatabaseName();

        return self::$hay[$base] ??= Schema::hasTable('buzon_sunat') && Schema::hasColumn('empresa', 'buzon_activo');
    }

    /**
     * ¿Se revisa también la casilla de SUNAFIL? Apagada mientras no haya un puente en Perú: SUNAFIL no responde a
     * servidores de otro país. Se prende con SUNAFIL_ACTIVO=true (y SUNAFIL_PROXY) en el .env.
     */
    public static function conSunafil(): bool
    {
        return config('services.sunat_buzon.sunafil_activo') && self::conSistema() && Schema::hasColumn('empresa', 'buzon_sunafil');
    }

    /** ¿Las revisiones ya dicen de qué sistema son (SUNAT o SUNAFIL)? */
    private static function conSistema(): bool
    {
        $base = 'sistema:'.DB::connection()->getDatabaseName();

        return self::$hay[$base] ??= self::disponible() && Schema::hasColumn('buzon_sunat_revisiones', 'sistema');
    }

    /**
     * Las empresas de esta base cuyo buzón se revisa (en un estudio contable: el estudio y sus clientes activos).
     *
     * @return Collection<int, Empresa>
     */
    public static function empresasActivas(): Collection
    {
        if (! self::disponible()) {
            return collect();
        }
        $query = Empresa::where('buzon_activo', true);
        if (Estudio::activo()) {
            $query->whereIn('IdEmpresa', DB::table('estudio_empresas')->where(fn ($q) => $q->where('propia', true)->orWhere('activa', true))->select('IdEmpresa'));
        }

        return $query->orderBy('NomEmpresa')->get();
    }

    /**
     * Con qué entra: el usuario secundario del buzón si lo pusieron; si no, la clave SOL principal (la de la empresa en
     * un estudio contable; la del cliente TUSHPA en las demás).
     *
     * @return array{usuario: string, clave: string, secundario: bool}|null
     */
    public static function credenciales(Empresa $empresa, ?Cliente $cliente): ?array
    {
        if ($empresa->buzon_usuario && $empresa->buzon_clave) {
            return ['usuario' => (string) $empresa->buzon_usuario, 'clave' => (string) $empresa->buzon_clave, 'secundario' => true];
        }
        $propiaDelCliente = ! Estudio::activo() || $empresa->IdEmpresa === Estudio::ruc();
        if ($propiaDelCliente && $cliente?->sol_usuario && $cliente->sol_clave && (string) $cliente->ruc === (string) $empresa->IdEmpresa) {
            return ['usuario' => (string) $cliente->sol_usuario, 'clave' => (string) $cliente->sol_clave, 'secundario' => false];
        }
        if ($empresa->sol_usuario && $empresa->sol_clave) {
            return ['usuario' => (string) $empresa->sol_usuario, 'clave' => (string) $empresa->sol_clave, 'secundario' => false];
        }

        return null;
    }

    /**
     * Revisa el buzón de una empresa: guarda lo nuevo, anota cómo le fue y avisa por Telegram.
     *
     * @return array{estado: string, mensaje: ?string, nuevas: int, total: ?int}
     */
    public static function revisar(Empresa $empresa, ?Cliente $cliente, bool $conSunafil = true): array
    {
        $r = self::revisarSistema($empresa, $cliente, 'SUNAT');
        if ($conSunafil && self::revisaSunafil($empresa)) {
            $s = self::revisarSunafil($empresa, $cliente);
            $r['nuevas'] += $s['nuevas'];
            $r['sunafil'] = $s;
        }

        return $r;
    }

    /** ¿Esta empresa revisa también la casilla de SUNAFIL? */
    public static function revisaSunafil(Empresa $empresa): bool
    {
        return self::conSunafil() && (bool) $empresa->buzon_sunafil;
    }

    /** Solo la casilla de SUNAFIL (con "Revisar ahora" va en su propia tarea: las dos juntas pasan el tiempo de la cola) */
    public static function revisarSunafil(Empresa $empresa, ?Cliente $cliente): array
    {
        return self::revisarSistema($empresa, $cliente, 'SUNAFIL');
    }

    /** @return array{estado: string, mensaje: ?string, nuevas: int, total: ?int} */
    private static function revisarSistema(Empresa $empresa, ?Cliente $cliente, string $sistema): array
    {
        $cred = self::credenciales($empresa, $cliente);
        $r = $cred
            ? self::leer(['ruc' => (string) $empresa->IdEmpresa, 'usuario' => $cred['usuario'], 'clave' => $cred['clave'], 'timeout_ms' => 160000]
                + ($sistema === 'SUNAFIL' ? ['sistema' => 'SUNAFIL'] : []))
            : ['estado' => 'SIN_CLAVE', 'mensaje' => 'Escribe la clave SOL de la empresa (o un usuario secundario para el buzón).', 'mensajes' => []];
        $estado = isset(self::ESTADOS[$r['estado'] ?? '']) ? $r['estado'] : 'ERROR';
        // Los buzones que todavía no tenían nada guardado: lo que llega la primera vez no se avisa una por una
        $conAntes = DB::table('buzon_sunat')->where('IdEmpresa', $empresa->IdEmpresa)->distinct()->pluck('buzon')->all();
        $nuevas = in_array($estado, self::LEIDO, true) ? self::guardar((string) $empresa->IdEmpresa, $r['mensajes'] ?? []) : collect();

        $revisiones = fn () => DB::table('buzon_sunat_revisiones')->where('IdEmpresa', $empresa->IdEmpresa)
            ->when(self::conSistema(), fn ($q) => $q->where('sistema', $sistema));
        $antes = $revisiones()->orderByDesc('id')->value('estado');
        $primeraLectura = ! $revisiones()->whereIn('estado', self::LEIDO)->exists();
        DB::table('buzon_sunat_revisiones')->insert(['IdEmpresa' => $empresa->IdEmpresa, 'estado' => $estado,
            'mensaje' => isset($r['mensaje']) ? mb_substr((string) $r['mensaje'], 0, 255) : null,
            'total' => isset($r['total']) ? (int) $r['total'] : null, 'nuevas' => $nuevas->count(), 'created_at' => now()]
            + (self::conSistema() ? ['sistema' => $sistema] : []));
        self::avisar($empresa, $nuevas, $estado, $antes, $r['mensaje'] ?? null, $primeraLectura, $conAntes, $sistema);

        return ['estado' => $estado, 'mensaje' => $r['mensaje'] ?? null, 'nuevas' => $nuevas->count(), 'total' => isset($r['total']) ? (int) $r['total'] : null];
    }

    /**
     * Abre en SUNAT una notificación (a pedido: SUNAT la marca como leída) y guarda en el sistema su texto, sus archivos
     * y una captura de cómo se ve. Los archivos quedan en storage/app/buzon/{base}/{ruc}/{id}.
     *
     * @return array{estado: string, mensaje: ?string}
     */
    public static function leerNotificacion(Empresa $empresa, int $id, ?Cliente $cliente): array
    {
        $n = DB::table('buzon_sunat')->where('id', $id)->where('IdEmpresa', $empresa->IdEmpresa)->first();
        if (! $n) {
            return ['estado' => 'ERROR', 'mensaje' => 'No existe esa notificación.'];
        }
        if (($n->buzon ?? '') === 'SUNAFIL') {
            return self::anotarLectura($id, 'ERROR', 'Las de SUNAFIL se abren en su casilla electrónica.');
        }
        $cred = self::credenciales($empresa, $cliente);
        if (! $cred) {
            return self::anotarLectura($id, 'SIN_CLAVE', 'Falta la clave SOL de la empresa.');
        }
        $carpeta = self::carpeta($n);
        Storage::disk('local')->makeDirectory($carpeta);
        $r = self::leer(['ruc' => (string) $empresa->IdEmpresa, 'usuario' => $cred['usuario'], 'clave' => $cred['clave'],
            'leer' => ['fecha' => Carbon::parse($n->fecha)->format('d/m/Y H:i'), 'numero' => $n->numero, 'buzon' => $n->buzon ?? 'NOTIFICACIONES'], 'carpeta' => Storage::disk('local')->path($carpeta),
            'timeout_ms' => 180000]);
        if (($r['estado'] ?? '') !== 'LEIDO') {
            return self::anotarLectura($id, (string) ($r['estado'] ?? 'ERROR'), $r['mensaje'] ?? null);
        }
        $archivos = collect($r['archivos'] ?? [])->pluck('nombre')->map(fn ($a) => basename((string) $a))
            ->filter(fn ($a) => Storage::disk('local')->exists($carpeta.'/'.$a))->values();
        if (Storage::disk('local')->exists($carpeta.'/captura.png')) {
            $archivos->push('captura.png');
        }
        DB::table('buzon_sunat')->where('id', $id)->update(['detalle' => self::reparar(trim((string) ($r['detalle'] ?? ''))) ?: null,
            'archivos' => json_encode($archivos->unique()->values()->all()), 'leido_at' => now(), 'lectura' => null,
            'visto_at' => $n->visto_at ?? now(), 'updated_at' => now()]);

        return ['estado' => 'LEIDO', 'mensaje' => null];
    }

    /** Dónde se guardan los archivos de una notificación (separado por base: cada cliente TUSHPA tiene la suya) */
    public static function carpeta(object $n): string
    {
        return 'buzon/'.preg_replace('/[^A-Za-z0-9_]/', '', (string) DB::connection()->getDatabaseName()).'/'.$n->IdEmpresa.'/'.$n->id;
    }

    private static function anotarLectura(int $id, string $estado, ?string $mensaje): array
    {
        $texto = $estado === 'NO_ENCONTRADA' ? 'No apareció en el buzón de SUNAT.' : (self::ESTADOS[$estado] ?? 'No se pudo abrir').($mensaje ? ': '.$mensaje : '');
        DB::table('buzon_sunat')->where('id', $id)->update(['lectura' => mb_substr($texto, 0, 255), 'updated_at' => now()]);

        return ['estado' => $estado, 'mensaje' => $texto];
    }

    /** Abre Chrome (en el servidor, en la pantalla virtual) y lee el buzón */
    private static function leer(array $datos): array
    {
        if (self::$lector) {
            return (self::$lector)($datos);
        }
        $script = base_path('deploy/buzon-sol/revisar.mjs');
        // En el servidor, con pantalla virtual (Xvfb o Xvnc, según lo que tenga): ver deploy/buzon-sol/pantalla.sh
        $comando = PHP_OS_FAMILY === 'Windows' ? ['node', $script] : ['bash', base_path('deploy/buzon-sol/pantalla.sh'), 'node', $script];
        $datos['login_url'] = config('services.sunat_buzon.login_url');
        if (($datos['sistema'] ?? '') === 'SUNAFIL' && config('services.sunat_buzon.proxy_sunafil')) {
            $datos['proxy'] = config('services.sunat_buzon.proxy_sunafil');
        }
        try {
            $proceso = Process::timeout(isset($datos['leer']) ? 240 : 210)->env(['HOME' => sys_get_temp_dir()])->input(json_encode($datos))->run($comando);
        } catch (ProcessTimedOutException) {
            // SUNAT no respondió a tiempo: se anota como error y se vuelve a intentar en la próxima revisión
            return ['estado' => 'ERROR', 'mensaje' => 'SUNAT tardó demasiado en responder. Se vuelve a intentar en la próxima revisión.', 'mensajes' => []];
        }
        $salida = json_decode(trim($proceso->output()), true);
        if (! is_array($salida)) {
            return ['estado' => 'ERROR', 'mensaje' => 'El lector del buzón no respondió: '.mb_substr(trim($proceso->errorOutput()) ?: 'sin respuesta', 0, 200), 'mensajes' => []];
        }

        return $salida;
    }

    /**
     * Guarda las notificaciones que no estaban (se reconocen por empresa + fecha + asunto). Devuelve las nuevas.
     *
     * @param  array<int, array{asunto?: string, fecha?: string, etiqueta?: string}>  $mensajes
     * @return Collection<int, object>
     */
    public static function guardar(string $ruc, array $mensajes): Collection
    {
        $nuevas = collect();
        foreach ($mensajes as $m) {
            $asunto = self::reparar(trim(preg_replace('/\s+/', ' ', (string) ($m['asunto'] ?? ''))));
            try {
                $fecha = Carbon::createFromFormat('d/m/Y H:i:s', (string) ($m['fecha'] ?? ''));
            } catch (\Throwable) {
                continue;
            }
            if ($asunto === '' || ! $fecha) {
                continue;
            }
            $buzon = isset(self::BUZONES[$m['buzon'] ?? '']) ? $m['buzon'] : 'NOTIFICACIONES';
            $datos = self::datos($ruc, $asunto, $fecha, $buzon);
            if (DB::table('buzon_sunat')->where('IdEmpresa', $ruc)->where('huella', $datos['huella'])->exists()) {
                continue;
            }
            $fila = ['IdEmpresa' => $ruc, 'buzon' => $buzon, 'asunto' => mb_substr($asunto, 0, 500), 'fecha' => $fecha,
                'etiqueta' => mb_substr(self::reparar(trim((string) ($m['etiqueta'] ?? ''))), 0, 80) ?: null,
                'created_at' => now(), 'updated_at' => now()] + $datos;
            $fila['id'] = DB::table('buzon_sunat')->insertGetId($fila);
            $nuevas->push((object) $fila);
        }

        return $nuevas;
    }

    /**
     * Huella (para no guardar dos veces la misma), tipo, número y si es urgente, a partir del asunto.
     *
     * @return array{huella: string, tipo: ?string, numero: ?string, urgente: bool}
     */
    public static function datos(string $ruc, string $asunto, Carbon $fecha, string $buzon = 'NOTIFICACIONES'): array
    {
        preg_match('/Notificaci[oó]n\s+(?:de\s+)?(?<tipo>.+?)\s+N\s*\.?\s*[°º]\s*(?<num>\d[\dA-Z-]{5,})/iu', $asunto, $t);

        return ['huella' => sha1($ruc.'|'.$fecha->format('Y-m-d H:i:s').'|'.mb_strtoupper($asunto).($buzon === 'NOTIFICACIONES' ? '' : '|'.$buzon)),
            'tipo' => isset($t['tipo']) ? mb_substr(mb_strtoupper(trim($t['tipo'])), 0, 80) : null, 'numero' => $t['num'] ?? null,
            'urgente' => (bool) preg_match(self::URGENTES, $asunto)];
    }

    /**
     * Algunos asuntos llegan de SUNAT con las tildes dañadas ("NotificaciÃ³n", "NÂ°"): se devuelven a su forma correcta.
     */
    public static function reparar(string $texto): string
    {
        if (! preg_match('/[ÃÂ][\x{80}-\x{BF}]/u', $texto) || preg_match('/[^\x{0}-\x{FF}]/u', $texto)) {
            return $texto;
        }
        $bien = mb_convert_encoding($texto, 'ISO-8859-1', 'UTF-8');

        return mb_check_encoding($bien, 'UTF-8') ? $bien : $texto;
    }

    /**
     * Telegram: cada notificación nueva; y si deja de poder entrar (una sola vez, hasta que vuelva a funcionar). La primera
     * vez que se lee un buzón no se avisa una por una (todo lo de antes saldría "nuevo"): va un solo resumen.
     */
    private static function avisar(Empresa $empresa, Collection $nuevas, string $estado, ?string $antes, ?string $mensaje, bool $primeraLectura = false, array $conAntes = [], string $sistema = 'SUNAT'): void
    {
        $destinos = [(string) $empresa->IdEmpresa, (string) Estudio::ruc()];
        $nombre = $empresa->NomEmpresa.' ('.$empresa->IdEmpresa.')';
        foreach ($nuevas->groupBy('buzon') as $buzon => $grupo) {
            $esMensaje = $buzon === 'MENSAJES';
            $esSunafil = $buzon === 'SUNAFIL';
            // La primera vez que se lee un buzón, todo lo de antes saldría "nuevo": va un solo resumen
            if (($primeraLectura || ! in_array($buzon, $conAntes, true)) && $grupo->count() > 1) {
                $urgentes = $grupo->where('urgente', true)->count();
                AvisosTelegram::aEmpresas($destinos, 'telegram_sunat', ($esSunafil ? '⚖️ Casilla SUNAFIL conectada' : '📩 Buzón SUNAT conectado')."\n{$nombre}\n\nHay {$grupo->count()} "
                    .($esSunafil ? 'notificación(es) en tu casilla de SUNAFIL' : ($esMensaje ? 'mensaje(s) en tu Buzón Mensajes' : 'notificación(es) en tu buzón'))
                    .($urgentes ? ", {$urgentes} urgente(s)" : '').'. Desde ahora te aviso cada nueva.');

                continue;
            }
            foreach ($grupo->sortBy('fecha') as $n) {
                AvisosTelegram::aEmpresas($destinos, 'telegram_sunat', ($n->urgente ? '🔴 ' : ($esSunafil ? '⚖️ ' : ($esMensaje ? '📨 ' : '📩 ')))
                    .($esSunafil ? 'SUNAFIL te dejó una notificación' : ($esMensaje ? 'SUNAT te dejó un mensaje' : 'SUNAT te dejó una notificación'))."\n{$nombre}\n\n{$n->asunto}\n🗓 "
                    .Carbon::parse($n->fecha)->format('d/m/Y H:i')."\n\nLéela en el sistema (SUNAT › Buzón SUNAT) o en tu Buzón SOL.");
            }
        }
        $fallo = ! in_array($estado, self::LEIDO, true);
        $antesFallo = $antes !== null && ! in_array($antes, self::LEIDO, true);
        if ($fallo && ! $antesFallo) {
            AvisosTelegram::aEmpresas($destinos, 'telegram_sunat', '⚠️ No pude revisar '.($sistema === 'SUNAFIL' ? 'la casilla de SUNAFIL' : 'el Buzón SOL')."\n{$nombre}\n\n".self::ESTADOS[$estado]
                .($mensaje ? ': '.$mensaje : '').'. Hasta que se arregle, revísalo tú en SUNAT.');
        }
    }

    /** La última revisión de cada empresa (para la pantalla), del Buzón SUNAT o de la casilla de SUNAFIL */
    public static function ultimas(array $rucs, string $sistema = 'SUNAT'): Collection
    {
        if ($sistema !== 'SUNAT' && ! self::conSunafil()) {
            return collect();
        }
        $filtro = fn ($q) => self::conSistema() ? $q->where('sistema', $sistema) : $q;

        return DB::table('buzon_sunat_revisiones as r')->whereIn('r.IdEmpresa', $rucs)
            ->whereIn('r.id', $filtro(DB::table('buzon_sunat_revisiones')->whereIn('IdEmpresa', $rucs))->groupBy('IdEmpresa')->selectRaw('MAX(id)'))
            ->get()->keyBy('IdEmpresa');
    }
}

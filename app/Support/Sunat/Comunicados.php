<?php

namespace App\Support\Sunat;

use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Comunicados públicos de SUNAT (www.sunat.gob.pe/mensajes): avisos de mantenimiento, caídas, fraudes, plazos. Son
 * iguales para todos (no son del Buzón SOL de nadie): se guardan una vez, junto al padrón RUC, y se leen cada hora.
 * Si el comunicado anuncia un mantenimiento, se saca el rango (desde / hasta) para avisar en las pantallas de venta.
 */
class Comunicados
{
    public const URL = 'https://www.sunat.gob.pe/mensajes/mensajes-SUNAT.html';

    private const MESES = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
        'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    public static function db(): Connection
    {
        return DB::connection('padron');
    }

    private static function hayTabla(): bool
    {
        try {
            return Schema::connection('padron')->hasTable('sunat_comunicados');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Lee la página de SUNAT y guarda los comunicados nuevos. Devuelve cuántos nuevos hubo. */
    public static function actualizar(?string $html = null): int
    {
        if (! self::hayTabla()) {
            Schema::connection('padron')->create('sunat_comunicados', function (Blueprint $t) {
                $t->id();
                $t->string('url', 255)->unique();
                $t->date('fecha');
                $t->string('titulo', 255);
                $t->text('resumen')->nullable();
                $t->boolean('mantenimiento')->default(false);
                $t->dateTime('desde')->nullable();
                $t->dateTime('hasta')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        $html ??= Http::timeout(30)->withHeaders(['User-Agent' => 'Mozilla/5.0'])->get(self::URL)->throw()->body();
        $nuevos = 0;
        foreach (self::leer($html) as $c) {
            if (! self::db()->table('sunat_comunicados')->where('url', $c['url'])->exists()) {
                self::db()->table('sunat_comunicados')->insert($c + ['created_at' => now()]);
                $nuevos++;
            }
        }
        Cache::forget(self::CACHE);

        return $nuevos;
    }

    /**
     * Las filas de la tabla de SUNAT: fecha (con su enlace) y el resumen.
     *
     * @return list<array{url: string, fecha: string, titulo: string, resumen: string, mantenimiento: bool, desde: ?string, hasta: ?string}>
     */
    public static function leer(string $html): array
    {
        // La página está en Windows-1252
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        preg_match_all('#<a\s+href="([^"]+)"[^>]*>\s*(\d{2}/\d{2}/\d{4})\s*</a>\s*</td>\s*<td[^>]*>(.*?)</td>#is', $html, $filas, PREG_SET_ORDER);
        $lista = [];
        foreach ($filas as [, $enlace, $fecha, $cuerpo]) {
            $texto = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', $cuerpo)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $texto = rtrim(preg_replace('/\s*\.\.\.\s*\+?\s*$/u', '', $texto), ' +');
            if ($texto === '') {
                continue;
            }
            $url = str_starts_with($enlace, 'http') ? $enlace : 'https://www.sunat.gob.pe/mensajes/'.ltrim($enlace, '/');
            $publicado = Carbon::createFromFormat('d/m/Y', $fecha)->startOfDay();
            $esMantenimiento = (bool) preg_match('/mantenimiento|no estar[aá]n? disponibles?/iu', $texto);
            [$desde, $hasta] = $esMantenimiento ? self::rango($texto, $publicado) : [null, null];
            $lista[] = ['url' => mb_substr($url, 0, 255), 'fecha' => $publicado->toDateString(), 'titulo' => self::titulo($texto),
                'resumen' => mb_substr($texto, 0, 2000), 'mantenimiento' => $esMantenimiento, 'desde' => $desde?->toDateTimeString(), 'hasta' => $hasta?->toDateTimeString()];
        }

        return $lista;
    }

    /** La primera frase del resumen, corta */
    private static function titulo(string $texto): string
    {
        $frase = preg_split('/(?<=[.:])\s/u', $texto, 2)[0];

        return mb_strlen($frase) > 160 ? mb_substr($frase, 0, 157).'…' : $frase;
    }

    /**
     * Desde y hasta cuándo dura el mantenimiento: "desde las 20:00 horas del sábado 05 de diciembre hasta las 06:00 horas
     * del domingo 06 de diciembre", "el domingo 29 de noviembre, desde las 10:00 hrs. hasta las 21:00 hrs."
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function rango(string $texto, Carbon $publicado): array
    {
        preg_match_all('/\b([01]?\d|2[0-3]):([0-5]\d)\b/u', $texto, $horas, PREG_SET_ORDER);
        preg_match_all('/\b(\d{1,2})\s+de\s+('.implode('|', array_keys(self::MESES)).')\b/iu', $texto, $dias, PREG_SET_ORDER);
        // También "del sábado 05/09 hasta … del domingo 06/09"
        if (! $dias) {
            preg_match_all('#\b(\d{1,2})/(\d{1,2})\b#u', $texto, $dias, PREG_SET_ORDER);
        }
        if (count($horas) < 2 || ! $dias) {
            return [null, null];
        }
        $dia = function (array $d) use ($publicado): Carbon {
            $mes = ctype_digit($d[2]) ? (int) $d[2] : self::MESES[mb_strtolower($d[2])];
            $anio = $publicado->year + ($mes < $publicado->month - 6 ? 1 : 0);   // diciembre → enero del año siguiente

            return Carbon::create($anio, $mes, (int) $d[1]);
        };
        $desde = $dia($dias[0])->setTime((int) $horas[0][1], (int) $horas[0][2]);
        $hasta = $dia($dias[1] ?? $dias[0])->setTime((int) $horas[1][1], (int) $horas[1][2]);
        if ($hasta->lte($desde)) {
            $hasta->addDay();   // pasa la medianoche
        }

        return [$desde, $hasta];
    }

    /** Nombre en la caché (la v1 guardaba objetos: el servidor no deja volver a leerlos) */
    public const CACHE = 'sunat-comunicados-v2';

    /**
     * Los últimos comunicados (se guardan 10 minutos: la cabecera los pide en cada pantalla). En la caché van como
     * arreglos simples: Laravel no deja "revivir" objetos guardados en la caché (quedarían incompletos).
     */
    public static function recientes(int $cuantos = 30): Collection
    {
        $filas = Cache::remember(self::CACHE, 600, function () {
            if (! self::hayTabla()) {
                return [];
            }
            try {
                return self::db()->table('sunat_comunicados')->orderByDesc('fecha')->orderByDesc('id')->limit(60)->get()
                    ->map(fn ($c) => (array) $c)->all();
            } catch (\Throwable) {
                return [];
            }
        });

        return collect(is_array($filas) ? $filas : [])->filter(fn ($c) => is_array($c))->map(fn (array $c) => (object) $c)->take($cuantos)->values();
    }

    /** El mantenimiento que viene o que está pasando (avisa desde 2 días antes hasta que termina) */
    public static function mantenimientoVigente(?Carbon $ahora = null): ?object
    {
        $ahora ??= now();

        return self::recientes(60)->filter(fn ($c) => $c->mantenimiento && $c->desde && $c->hasta
            && Carbon::parse($c->hasta)->gt($ahora) && Carbon::parse($c->desde)->subDays(2)->lte($ahora))
            ->sortBy('desde')->first();
    }
}

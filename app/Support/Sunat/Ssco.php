<?php

namespace App\Support\Sunat;

use App\Support\ExcelLector;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Sujetos sin capacidad operativa (SSCO): las listas que SUNAT publica en su web (gratis, en Excel), guardadas junto al
 * padrón RUC (una sola vez para todos los clientes) y actualizadas cada día. Una factura de un SSCO no da crédito fiscal
 * ni sustenta gasto: el sistema la marca en Compras y en el SIRE.
 *  - SSCO: los que tienen resolución de atribución firme.
 *  - VINCULADO: EIRL y sociedades cuyos titulares o socios son SSCO (tampoco pueden emitir comprobantes).
 */
class Ssco
{
    public const LISTAS = [
        'SSCO' => 'https://www.sunat.gob.pe/padronesnotificaciones/ssco/sujesincapacidadOperativa.xlsx',
        'VINCULADO' => 'https://www.sunat.gob.pe/padronesnotificaciones/relacion-ssco/descarga-relacion-ssco.xlsx',
    ];

    public const NOMBRES = ['SSCO' => 'Sujeto sin capacidad operativa', 'VINCULADO' => 'Vinculado a un SSCO: no puede emitir comprobantes'];

    private const NAVEGADOR = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    public static function db(): Connection
    {
        return DB::connection('padron');
    }

    private static function hayTabla(): bool
    {
        try {
            return Schema::connection('padron')->hasTable('ssco');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Baja las dos listas de SUNAT y reemplaza lo guardado. Devuelve cuántos RUC quedaron por lista.
     *
     * @return array<string, int>
     */
    public static function actualizar(): array
    {
        if (! self::hayTabla()) {
            Schema::connection('padron')->create('ssco', function (Blueprint $t) {
                $t->char('ruc', 11);
                $t->string('tipo', 10);
                $t->string('razon_social', 200)->nullable();
                $t->string('detalle', 255)->nullable();
                $t->timestamp('actualizado_at')->nullable();
                $t->primary(['ruc', 'tipo']);
            });
        }
        $cuantos = [];
        foreach (self::LISTAS as $tipo => $url) {
            $r = Http::timeout(120)->withHeaders(['User-Agent' => self::NAVEGADOR])->get($url);
            if (! $r->successful() || strlen($r->body()) < 50) {
                throw new \RuntimeException("SUNAT no entregó la lista {$tipo} (HTTP {$r->status()}).");
            }
            $filas = self::leer($r->body(), $tipo);
            if (! $filas) {
                throw new \RuntimeException("La lista {$tipo} de SUNAT vino vacía o cambió de formato: no se tocó lo guardado.");
            }
            self::db()->transaction(function () use ($tipo, $filas) {
                self::db()->table('ssco')->where('tipo', $tipo)->delete();
                foreach (array_chunk($filas, 500) as $lote) {
                    self::db()->table('ssco')->insertOrIgnore($lote);
                }
            });
            $cuantos[$tipo] = count($filas);
        }
        Cache::forget('ssco-hay');

        return $cuantos;
    }

    /** Las filas de la hoja de SUNAT: se buscan las columnas por su título (RUC, razón social, motivo) */
    private static function leer(string $contenido, string $tipo): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'ssco');
        file_put_contents($ruta, $contenido);
        try {
            $hoja = ExcelLector::filas($ruta, 'xlsx');
        } finally {
            @unlink($ruta);
        }
        $titulos = null;
        $filas = [];
        foreach ($hoja as $fila) {
            $fila = array_map(fn ($v) => trim((string) $v), $fila);
            if ($titulos === null) {
                $norm = array_map(fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', $v)), $fila);
                $ruc = self::columna($norm, fn ($v) => str_contains($v, 'ruc') && ! str_contains($v, 'origina') && ! str_contains($v, 'represent'));
                if ($ruc !== null) {
                    $titulos = ['ruc' => $ruc, 'razon' => self::columna($norm, fn ($v) => str_contains($v, 'raz') && ! str_contains($v, 'represent') && ! str_contains($v, 'origina')),
                        'detalle' => $tipo === 'SSCO' ? self::columna($norm, fn ($v) => str_contains($v, 'resoluci') && ! str_contains($v, 'fecha'))
                            : self::columna($norm, fn ($v) => str_contains($v, 'supuesto') || str_contains($v, 'motiva'))];
                }

                continue;
            }
            $ruc = preg_replace('/\D/', '', $fila[$titulos['ruc']] ?? '');
            if (strlen($ruc) !== 11) {
                continue;
            }
            $filas[] = ['ruc' => $ruc, 'tipo' => $tipo, 'razon_social' => mb_substr($fila[$titulos['razon']] ?? '', 0, 200) ?: null,
                'detalle' => $titulos['detalle'] !== null ? (mb_substr($fila[$titulos['detalle']] ?? '', 0, 255) ?: null) : null, 'actualizado_at' => now()];
        }

        return $filas;
    }

    private static function columna(array $titulos, callable $es): ?int
    {
        foreach ($titulos as $i => $t) {
            if ($es($t)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * ¿Cuáles de estos RUC están en las listas? (los que no, no vienen)
     *
     * @param  iterable<string>  $rucs
     * @return array<string, object{tipo: string, razon_social: ?string, detalle: ?string}>
     */
    public static function buscar(iterable $rucs): array
    {
        $rucs = collect($rucs)->map(fn ($r) => (string) $r)->filter(fn ($r) => strlen($r) === 11)->unique()->values();
        if ($rucs->isEmpty() || ! Cache::remember('ssco-hay', 600, fn () => self::hayTabla())) {
            return [];
        }
        try {
            return self::db()->table('ssco')->whereIn('ruc', $rucs->all())->orderByRaw("tipo = 'SSCO' DESC")->get()
                ->unique('ruc')->keyBy('ruc')->all();
        } catch (\Throwable) {
            return [];
        }
    }
}

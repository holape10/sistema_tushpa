<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Catálogo de productos farmacéuticos de DIGEMID (los que tienen registro sanitario), guardado una sola vez para todos los
 * clientes junto al padrón RUC. Lo sube una botica con el Excel que descarga de DIGEMID; al crear un producto se busca ahí y
 * se llenan solos el nombre, la concentración, el laboratorio, el registro sanitario y el código DIGEMID.
 * Las columnas se buscan por su título: si DIGEMID cambia el orden, igual se lee.
 */
class Digemid
{
    /** Menos filas que esto no es el catálogo (otro archivo o uno cortado): no se toca lo guardado */
    public const MINIMO_FILAS = 100;

    /** campo => cómo reconocer su título (ya en minúsculas, sin tildes ni signos) */
    private const TITULOS = [
        'codigo' => ['cod prod', 'codprod', 'codigo producto', 'codigo'],
        'nombre' => ['nom prod', 'nombre producto', 'nombre del producto', 'producto', 'nombre'],
        'concentracion' => ['concent'],
        'forma' => ['nom form farm', 'forma farmaceutica', 'forma'],
        'presentacion' => ['presentac'],
        'fracciones' => ['fraccion'],
        'registro' => ['num regsan', 'regsan', 'registro sanitario', 'num reg', 'registro'],
        'titular' => ['nom titular', 'titular'],
        'laboratorio' => ['laboratorio', 'fabricante'],
        'principio' => ['principio', 'ifa', 'dci'],
        'situacion' => ['situacion', 'estado'],
    ];

    /** Títulos que parecen de un campo pero son de otro */
    private const NO_ES = ['nombre' => ['titular', 'form', 'fabric', 'laborat'], 'forma' => ['simplif'], 'registro' => ['fec', 'venc'], 'codigo' => ['barra']];

    public static function db(): Connection
    {
        return DB::connection('padron');
    }

    public static function hayCatalogo(): bool
    {
        try {
            return Schema::connection('padron')->hasTable('digemid_catalogo') && self::db()->table('digemid_catalogo')->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{total: int, fecha: ?string} */
    public static function estado(): array
    {
        if (! self::hayCatalogo()) {
            return ['total' => 0, 'fecha' => null];
        }

        return ['total' => self::db()->table('digemid_catalogo')->count(), 'fecha' => self::db()->table('digemid_catalogo')->max('actualizado_at')];
    }

    /** Reemplaza el catálogo con el del Excel. Devuelve cuántos productos quedaron. */
    public static function importar(string $ruta, string $extension): int
    {
        $filas = self::leer(ExcelLector::filas($ruta, $extension));
        if (count($filas) < self::MINIMO_FILAS) {
            throw new \RuntimeException('Ese archivo no parece el catálogo de DIGEMID (no tiene las columnas de código y nombre del producto).');
        }
        if (! Schema::connection('padron')->hasTable('digemid_catalogo')) {
            Schema::connection('padron')->create('digemid_catalogo', function (Blueprint $t) {
                $t->string('codigo', 20)->primary();
                $t->string('nombre', 200)->index();
                $t->string('concentracion', 120)->nullable();
                $t->string('forma', 120)->nullable();
                $t->string('presentacion', 200)->nullable();
                $t->string('fracciones', 20)->nullable();
                $t->string('registro', 40)->nullable();
                $t->string('titular', 200)->nullable();
                $t->string('laboratorio', 200)->nullable();
                $t->string('principio', 255)->nullable()->index();
                $t->string('situacion', 30)->nullable();
                $t->timestamp('actualizado_at')->nullable();
            });
        }
        self::db()->transaction(function () use ($filas) {
            self::db()->table('digemid_catalogo')->delete();
            foreach (array_chunk($filas, 500) as $lote) {
                self::db()->table('digemid_catalogo')->insertOrIgnore($lote);
            }
        });

        return self::db()->table('digemid_catalogo')->count();
    }

    /**
     * Las filas de la hoja: primero se busca la fila de títulos (puede haber un encabezado encima)
     *
     * @param  array<int, array<int, mixed>>  $hoja
     * @return list<array<string, mixed>>
     */
    public static function leer(array $hoja): array
    {
        $columnas = null;
        $filas = [];
        $ahora = now();
        foreach ($hoja as $fila) {
            $fila = array_map(fn ($v) => trim((string) $v), $fila);
            if ($columnas === null) {
                $columnas = self::columnas($fila);

                continue;
            }
            $valor = fn (string $campo, int $largo) => isset($columnas[$campo]) ? (mb_substr(trim(preg_replace('/\s+/', ' ', $fila[$columnas[$campo]] ?? '')), 0, $largo) ?: null) : null;
            $codigo = $valor('codigo', 20);
            $nombre = $valor('nombre', 200);
            if (! $codigo || ! $nombre) {
                continue;
            }
            $filas[$codigo] = ['codigo' => $codigo, 'nombre' => mb_strtoupper($nombre), 'concentracion' => $valor('concentracion', 120),
                'forma' => $valor('forma', 120), 'presentacion' => $valor('presentacion', 200), 'fracciones' => $valor('fracciones', 20),
                'registro' => $valor('registro', 40), 'titular' => $valor('titular', 200), 'laboratorio' => $valor('laboratorio', 200),
                'principio' => $valor('principio', 255), 'situacion' => $valor('situacion', 30), 'actualizado_at' => $ahora];
        }

        return array_values($filas);
    }

    /** @return array<string, int>|null campo => número de columna, si la fila es la de títulos */
    private static function columnas(array $fila): ?array
    {
        $titulos = array_map(fn ($v) => trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($v)))), $fila);
        $columnas = [];
        foreach (self::TITULOS as $campo => $claves) {
            foreach ($claves as $clave) {
                foreach ($titulos as $i => $t) {
                    if ($t === '' || in_array($i, $columnas, true) || ! str_contains($t, $clave)) {
                        continue;
                    }
                    foreach (self::NO_ES[$campo] ?? [] as $no) {
                        if (str_contains($t, $no)) {
                            continue 2;
                        }
                    }
                    $columnas[$campo] = $i;

                    continue 3;
                }
            }
        }

        return isset($columnas['codigo'], $columnas['nombre']) ? $columnas : null;
    }

    /**
     * Productos del catálogo cuyo nombre o principio activo tiene todas las palabras
     *
     * @return list<array<string, mixed>>
     */
    public static function buscar(string $q, int $cuantos = 15): array
    {
        $palabras = array_filter(preg_split('/\s+/', trim($q)));
        if (! $palabras || mb_strlen(trim($q)) < 3 || ! self::hayCatalogo()) {
            return [];
        }
        $consulta = self::db()->table('digemid_catalogo');
        // Lo que trae impreso la caja: nombre, concentración, forma, laboratorio o el registro sanitario (único de cada producto)
        foreach ($palabras as $palabra) {
            $registro = strtoupper(str_replace([' ', '-', '.'], '', $palabra));
            $consulta->where(fn ($w) => $w->where('nombre', 'like', '%'.$palabra.'%')->orWhere('principio', 'like', '%'.$palabra.'%')
                ->orWhere('concentracion', 'like', $palabra.'%')->orWhere('forma', 'like', '%'.$palabra.'%')
                ->orWhere('titular', 'like', '%'.$palabra.'%')->orWhere('laboratorio', 'like', '%'.$palabra.'%')
                ->orWhere('codigo', $palabra)->orWhere('registro', $registro));
        }

        // Primero los que empiezan con lo escrito (el genérico «AMOXICILINA» antes que las marcas que lo llevan)
        $inicio = reset($palabras).'%';

        return $consulta->orderByRaw("situacion LIKE 'INAC%' ASC")->orderByRaw('nombre LIKE ? DESC, principio LIKE ? DESC', [$inicio, $inicio])
            ->orderBy('nombre')->orderBy('concentracion')->limit($cuantos)->get()
            ->map(fn ($p) => (array) $p)->all();
    }
}

<?php

namespace App\Support\Antiguo;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Carga un respaldo .sql (o .sql.gz) del sistema antiguo en una base temporal, leyéndolo línea por línea.
 * Solo ejecuta las tablas que el importador usa (productos, clientes, ventas, compras, cuentas…): se saltan kardex,
 * logs y demás tablas que no se importan. Procedimientos, vistas y triggers se ignoran.
 * Soporta los formatos de mysqldump (con DELIMITER) y de HeidiSQL/SQLyog (procedimientos sin DELIMITER).
 */
class CargadorSql
{
    public const TABLAS = [
        'empresa', 'empresa_negocios', 'almacenes', 'unidad_medida',
        'categorias', 'subcategorias', 'productos', 'presentaciones', 'producto_codigo', 'precios_dia_semana',
        'producto_stock', 'combos', 'cliente', 'proveedor', 'medios_pagos', 'credito_dias', 'pisos', 'mesas', 'configuracion_impresoras',
        'users', 'empleado', 'role_user',
        // Historial
        'cpe_cabecera', 'cpe_detalle', 'venta_medio_pago', 'compras_cabecera', 'compras_detalle',
        'cuentas_cobrar', 'cuentas_cobrar_detalle', 'cuentas_pagar', 'cuentas_pagar_detalle',
        'producto_empresa', 'guias_remision', 'guias_remision_detalle', 'motivo_traslado',
        'turnos', 'turno_medio_pago', 'usuario_facturacion', 'gastos_cabecera', 'gastos_detalle', 'tipo_gastos', 'tipocambio',
        'movimientos_productos', 'movimientos_cabecera', 'usuario_gastos',
    ];

    private const RUTINA = '/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(?:PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/i';

    private const TABLA = '/^(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|ALTER\s+TABLE)\s+`?([A-Za-z0-9_]+)`?/i';

    /**
     * Conexión sin base elegida para crear y borrar las bases temporales: un CREATE/DROP DATABASE en la conexión de la
     * empresa cerraría la transacción que esté abierta.
     */
    public static function admin(): Connection
    {
        config(['database.connections.antiguo_admin' => array_merge(config('database.connections.mysql'), ['database' => null])]);

        return DB::connection('antiguo_admin');
    }

    /** @return array{ejecutadas: int, omitidas: int, errores: string[], tablas: string[]} */
    public static function cargar(string $archivo, string $bd): array
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $bd)) {
            throw new \RuntimeException('Nombre de base de datos no válido.');
        }
        self::admin()->statement("CREATE DATABASE IF NOT EXISTS `{$bd}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        Importador::conectar($bd);
        $pdo = DB::connection(Importador::CONEXION)->getPdo();
        $pdo->exec("SET NAMES utf8mb4, FOREIGN_KEY_CHECKS = 0, UNIQUE_CHECKS = 0, SQL_MODE = ''");

        // .zip (lo que se puede comprimir en Windows sin programas): se saca el .sql de adentro
        $temporal = str_ends_with(strtolower($archivo), '.zip') ? self::sacarDelZip($archivo) : null;
        $archivo = $temporal ?? $archivo;
        $gz = str_ends_with(strtolower($archivo), '.gz');
        $f = $gz ? gzopen($archivo, 'rb') : fopen($archivo, 'rb');
        if (! $f) {
            throw new \RuntimeException('No se pudo abrir el archivo.');
        }

        $res = ['ejecutadas' => 0, 'omitidas' => 0, 'errores' => [], 'tablas' => []];
        $buffer = '';
        $delim = ';';
        $enRutina = false;

        $primera = true;
        while (($linea = $gz ? gzgets($f) : fgets($f)) !== false) {
            // Respaldos guardados en Windows (MySQL-Front, Navicat) empiezan con la marca BOM de UTF-8
            if ($primera) {
                $linea = preg_replace('/^\xEF\xBB\xBF/', '', $linea);
                $primera = false;
            }
            $limpia = rtrim($linea, "\r\n");
            $t = trim($limpia);

            // Procedimiento sin DELIMITER (HeidiSQL): se salta hasta su END
            if ($enRutina) {
                if (preg_match('/^END\s*;?\s*$/i', $t)) {
                    $enRutina = false;
                }

                continue;
            }

            if ($buffer === '') {
                if ($t === '' || str_starts_with($t, '--') || str_starts_with($t, '#') || str_starts_with($t, '/*')) {
                    continue;
                }
                if (preg_match('/^DELIMITER\s+(\S+)/i', $t, $m)) {
                    $delim = $m[1];

                    continue;
                }
                if ($delim === ';' && preg_match(self::RUTINA, $t)) {
                    $res['omitidas']++;
                    $enRutina = true;

                    continue;
                }
            }

            $buffer .= $limpia."\n";
            if (! str_ends_with($t, $delim)) {
                continue;
            }

            $sentencia = substr(rtrim($buffer), 0, -strlen($delim));
            $buffer = '';
            self::ejecutar($pdo, trim($sentencia), $res);
        }
        $gz ? gzclose($f) : fclose($f);
        if ($temporal) {
            @unlink($temporal);
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1, UNIQUE_CHECKS = 1');
        $res['tablas'] = array_values(array_unique($res['tablas']));

        return $res;
    }

    /** El .sql (o .sql.gz) que viene dentro del .zip, copiado a un archivo temporal (el más grande, si trae varios) */
    public static function sacarDelZip(string $zip): string
    {
        $z = new \ZipArchive;
        if ($z->open($zip) !== true) {
            throw new \RuntimeException('No se pudo abrir el .zip.');
        }
        $elegido = null;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            $nombre = strtolower((string) $st['name']);
            if ((str_ends_with($nombre, '.sql') || str_ends_with($nombre, '.sql.gz')) && (! $elegido || $st['size'] > $elegido['size'])) {
                $elegido = $st;
            }
        }
        if (! $elegido) {
            $z->close();
            throw new \RuntimeException('El .zip no trae ningún archivo .sql.');
        }
        $destino = tempnam(sys_get_temp_dir(), 'antiguo').(str_ends_with(strtolower($elegido['name']), '.gz') ? '.sql.gz' : '.sql');
        $origen = $z->getStream($elegido['name']);
        $salida = fopen($destino, 'wb');
        if (! $origen || ! $salida) {
            $z->close();
            throw new \RuntimeException('No se pudo descomprimir el .zip.');
        }
        stream_copy_to_stream($origen, $salida);
        fclose($origen);
        fclose($salida);
        $z->close();

        return $destino;
    }

    /**
     * Seguridad: el respaldo lo sube el administrador de la empresa y se carga con el usuario de MySQL del servidor.
     * Solo pasa una sentencia sobre una tabla de la lista, sin tocar otras bases (`otra_base.tabla`), sin SELECT
     * escondido (INSERT ... SELECT, CREATE ... SELECT), sin renombrar, sin leer o escribir archivos y una sola sentencia
     * a la vez. Lo que va entre comillas (los datos) no cuenta.
     */
    public static function seguro(string $sql): bool
    {
        $sinDatos = preg_replace(["/'(?:[^'\\\\]++|\\\\.)*+'/s", '/"(?:[^"\\\\]++|\\\\.)*+"/s'], "''", $sql);
        if ($sinDatos === null) {
            return false;
        }
        $sinDatos = rtrim(trim($sinDatos), ';');
        if (str_contains($sinDatos, ';')
            || preg_match('/\b(SELECT|RENAME|LOAD_FILE|OUTFILE|DUMPFILE|GRANT|DATABASE|SCHEMA|USE|HANDLER|LOAD\s+DATA)\b/i', $sinDatos)
            || preg_match('/(`[^`]+`|\b[A-Za-z_][A-Za-z0-9_$]*)\s*\.\s*(`[^`]+`|[A-Za-z_][A-Za-z0-9_$]*|\*)/', $sinDatos)) {
            return false;
        }
        // DROP TABLE de una sola tabla
        if (preg_match('/^DROP\s+TABLE/i', $sinDatos) && ! preg_match('/^DROP\s+TABLE(?:\s+IF\s+EXISTS)?\s+`?[A-Za-z0-9_]+`?\s*$/i', $sinDatos)) {
            return false;
        }

        return true;
    }

    /**
     * La base temporal no necesita llaves foráneas, y MySQL 8.4 rechaza las que el sistema antiguo apuntaba a columnas
     * que no son únicas (compras_cabecera → almacenes): sin quitarlas, la tabla no se crea y se pierden las compras.
     */
    public static function sinLlavesForaneas(string $sql): string
    {
        $lineas = array_filter(explode("\n", $sql), fn ($l) => ! preg_match('/^\s*(CONSTRAINT\s+`?[^`\s]+`?\s+)?FOREIGN\s+KEY\b/i', $l));

        // La línea anterior a las borradas puede quedar con una coma colgando antes del ")"
        return preg_replace('/,(\s*\n\s*\))/', '$1', implode("\n", $lineas));
    }

    private static function ejecutar(\PDO $pdo, string $sql, array &$res): void
    {
        if ($sql === '' || preg_match(self::RUTINA, $sql) || ! preg_match(self::TABLA, $sql, $m)
            || ! in_array(strtolower($m[1]), self::TABLAS, true) || ! self::seguro($sql)) {
            $res['omitidas']++;

            return;
        }
        if (preg_match('/^CREATE\s+TABLE/i', $sql)) {
            $sql = self::sinLlavesForaneas($sql);
        }
        try {
            $pdo->exec($sql);
            $res['ejecutadas']++;
            $res['tablas'][] = strtolower($m[1]);
        } catch (\Throwable $e) {
            if (count($res['errores']) < 20) {
                $res['errores'][] = $m[1].': '.mb_substr($e->getMessage(), 0, 200);
            }
        }
    }
}

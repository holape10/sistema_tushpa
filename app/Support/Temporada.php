<?php

namespace App\Support;

/**
 * Adornos de temporada: se prenden y apagan solos por fecha, sin que nadie tenga que quitarlos.
 *  - Halloween (login móvil y Comandas): del 20 al 31 de octubre.
 *  - Navidad (todo el sistema y el ingreso): del 1 al 25 de diciembre.
 *  - Año Nuevo: del 26 de diciembre al 1 de enero. El 2 de enero vuelve el diseño de siempre.
 */
class Temporada
{
    public const NAVIDAD = 'navidad';

    public const ANIO_NUEVO = 'anio_nuevo';

    /** Del 20 al 31 de octubre */
    public static function halloween(): bool
    {
        $hoy = now()->format('m-d');

        return ($hoy >= '10-20' && $hoy <= '10-31') || self::forzado() === 'halloween';
    }

    /** La fiesta de fin de año que toca hoy (navidad o anio_nuevo), o null fuera de fecha */
    public static function fiesta(): ?string
    {
        $forzado = self::forzado();
        if (in_array($forzado, [self::NAVIDAD, self::ANIO_NUEVO], true)) {
            return $forzado;
        }
        $hoy = now()->format('m-d');

        return match (true) {
            $hoy >= '12-01' && $hoy <= '12-25' => self::NAVIDAD,
            $hoy >= '12-26' || $hoy === '01-01' => self::ANIO_NUEVO,
            default => null,
        };
    }

    /** El año que empieza (en Año Nuevo): el 1 de enero ya es el año actual */
    public static function anioQueViene(): int
    {
        return now()->month === 1 ? now()->year : now()->year + 1;
    }

    /** Para ver un adorno en la PC de desarrollo fuera de fecha: ?tema=navidad, ?tema=anio_nuevo o ?tema=halloween */
    private static function forzado(): ?string
    {
        $tema = app()->isLocal() ? request()->query('tema') : null;

        return is_string($tema) ? $tema : null;
    }
}

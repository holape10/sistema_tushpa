<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * QR de pago de la empresa (Yape, Plin o el de su banco), en dos imágenes aparte: la del A4 (puede ser el afiche completo
 * del banco, sale en el espacio libre) y la de la precuenta (solo el QR, para que en la ticketera se lea bien). Van como PNG
 * en public/imagenes: qr-pago-{RUC}.png (el A4 ya la buscaba ahí) y qr-precuenta-{RUC}.png.
 */
class QrPago
{
    public const A4 = 'a4';

    public const PRECUENTA = 'precuenta';

    /** Lado mayor con el que se guarda: alcanza para el A4 y la ticketera, y no pesa */
    private const LADO_MAXIMO = 900;

    public static function ruta(string $ruc, string $tipo = self::A4): string
    {
        return 'imagenes/'.($tipo === self::PRECUENTA ? 'qr-precuenta-' : 'qr-pago-').preg_replace('/\D/', '', $ruc).'.png';
    }

    /** Ruta pública si la empresa tiene ese QR, o null */
    public static function de(string $ruc, string $tipo = self::A4): ?string
    {
        return is_file(public_path(self::ruta($ruc, $tipo))) ? self::ruta($ruc, $tipo) : null;
    }

    /**
     * Guarda la imagen subida convertida a PNG (así no queda nada con el formato ni el nombre que manda el navegador).
     *
     * @throws \RuntimeException si no es una imagen que se pueda leer
     */
    public static function guardar(UploadedFile $imagen, string $ruc, string $tipo = self::A4): void
    {
        $img = @imagecreatefromstring((string) file_get_contents($imagen->getRealPath()));
        if (! $img) {
            throw new \RuntimeException('No se pudo leer la imagen del QR. Súbela en PNG o JPG.');
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $escala = min(1, self::LADO_MAXIMO / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $escala)), max(1, (int) round($h * $escala))];
        // Fondo blanco: un PNG transparente saldría negro en la ticketera
        $lienzo = imagecreatetruecolor($nw, $nh);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $dir = public_path('imagenes');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        imagepng($lienzo, public_path(self::ruta($ruc, $tipo)), 6);
    }

    /**
     * Ancho y alto (px) para que la imagen llene una caja sin deformarse: un afiche alto crece a lo alto, un QR cuadrado
     * o una imagen ancha a lo ancho. Se calcula aquí porque Dompdf (el PDF) no respeta bien max-width y max-height juntos.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function medidas(string $ruc, int $anchoCaja, int $altoCaja, string $tipo = self::A4): ?array
    {
        $ruta = self::de($ruc, $tipo);
        $info = $ruta ? @getimagesize(public_path($ruta)) : false;
        if (! $info || ! $info[0] || ! $info[1]) {
            return null;
        }
        $escala = min($anchoCaja / $info[0], $altoCaja / $info[1]);

        return [(int) round($info[0] * $escala), (int) round($info[1] * $escala)];
    }

    public static function borrar(string $ruc, string $tipo = self::A4): void
    {
        if ($ruta = self::de($ruc, $tipo)) {
            @unlink(public_path($ruta));
        }
    }
}

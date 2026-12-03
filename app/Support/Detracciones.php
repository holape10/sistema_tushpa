<?php

namespace App\Support;

use App\Models\Empresa;
use Illuminate\Support\Facades\Schema;

/**
 * Detracciones (SPOT): una factura de un bien o servicio sujeto, desde S/ 700 (transporte de carga desde S/ 400), lleva
 * el código del bien o servicio (catálogo 54), su porcentaje, el monto a depositar (sin decimales) y la cuenta del Banco
 * de la Nación del emisor; el tipo de operación es 1001 y la leyenda 2006. El cliente deposita la detracción en esa cuenta
 * y paga el resto: al crédito, las cuotas suman el total menos la detracción (el "neto pendiente" de SUNAT).
 */
class Detracciones
{
    /** Catálogo 54 de SUNAT: código => [bien o servicio, porcentaje] */
    public const CATALOGO = [
        '001' => ['Azúcar y melaza de caña', 10], '003' => ['Alcohol etílico', 10], '004' => ['Recursos hidrobiológicos', 4],
        '005' => ['Maíz amarillo duro', 4], '007' => ['Caña de azúcar', 10], '008' => ['Madera', 4], '009' => ['Arena y piedra', 10],
        '010' => ['Residuos, subproductos, desechos, recortes y desperdicios', 15], '011' => ['Bienes gravados con el IGV por renuncia a la exoneración', 10],
        '012' => ['Intermediación laboral y tercerización', 12], '013' => ['Animales vivos', 4], '014' => ['Carnes y despojos comestibles', 4],
        '015' => ['Abonos, cueros y pieles de origen animal', 4], '016' => ['Aceite de pescado', 10], '017' => ['Harina, polvo y pellets de pescado y otros', 4],
        '019' => ['Arrendamiento de bienes muebles', 10], '020' => ['Mantenimiento y reparación de bienes muebles', 12], '021' => ['Movimiento de carga', 10],
        '022' => ['Otros servicios empresariales', 12], '023' => ['Leche', 4], '024' => ['Comisión mercantil', 10],
        '025' => ['Fabricación de bienes por encargo', 10], '026' => ['Servicio de transporte de personas', 10], '027' => ['Servicio de transporte de carga', 4],
        '030' => ['Contratos de construcción', 4], '031' => ['Oro gravado con el IGV', 10], '032' => ['Páprika y otros frutos de los géneros capsicum o pimienta', 10],
        '034' => ['Minerales metálicos no auríferos', 10], '035' => ['Bienes exonerados del IGV', 1.5], '036' => ['Oro y demás minerales metálicos exonerados del IGV', 1.5],
        '037' => ['Demás servicios gravados con el IGV', 12], '039' => ['Minerales no metálicos', 10], '040' => ['Bien inmueble gravado con IGV', 4],
        '041' => ['Plomo', 15], '099' => ['Ley 30737', 4],
    ];

    /** Desde cuánto (total de la factura en soles) la operación está sujeta */
    public static function umbral(string $codigo): float
    {
        return $codigo === '027' ? 400.0 : 700.0;
    }

    public static function disponible(): bool
    {
        return Schema::hasColumn('cpe_cabecera', 'detraccion_codigo') && Schema::hasColumn('empresa', 'detraccion_cuenta');
    }

    /**
     * La detracción de una factura, o null si no lleva. La pantalla puede mandar 'detraccion_codigo' (vacío = sin
     * detracción); si no lo manda y la empresa la tiene automática, va sola en las facturas que pasan el monto.
     *
     * @return array{detraccion_codigo: string, detraccion_porcentaje: float, detraccion_monto: float}|null
     */
    public static function calcular(array $datos, string $tdocod, float $total, ?Empresa $empresa): ?array
    {
        if ($tdocod !== '01' || ! $empresa || ! self::disponible() || ($datos['moneda'] ?? 'PEN') !== 'PEN') {
            return null;
        }
        if (array_key_exists('detraccion_codigo', $datos)) {
            $codigo = trim((string) $datos['detraccion_codigo']);
            if ($codigo === '') {
                return null;
            }
        } elseif ($empresa->detraccion_auto && $empresa->detraccion_codigo && $total > self::umbral((string) $empresa->detraccion_codigo)) {
            $codigo = (string) $empresa->detraccion_codigo;
        } else {
            return null;
        }
        if (! isset(self::CATALOGO[$codigo])) {
            throw new \RuntimeException('El código de detracción '.$codigo.' no existe.');
        }
        if (! $empresa->detraccion_cuenta) {
            throw new \RuntimeException('Para la detracción falta la cuenta del Banco de la Nación: ponla en Mantenimiento › Empresas.');
        }
        $porcentaje = (float) self::CATALOGO[$codigo][1];

        // El monto de la detracción se redondea sin decimales
        return ['detraccion_codigo' => $codigo, 'detraccion_porcentaje' => $porcentaje, 'detraccion_monto' => (float) round($total * $porcentaje / 100)];
    }

    /**
     * Cuotas de una factura con detracción: deben sumar el total menos la detracción. Si las escribieron por el total,
     * a la última se le descuenta la detracción.
     *
     * @param  array<int, array{fecha?: mixed, monto?: mixed}>|null  $cuotas
     * @return array<int, array{fecha?: mixed, monto?: mixed}>|null
     */
    public static function ajustarCuotas(?array $cuotas, float $total, float $detraccion): ?array
    {
        if (! $cuotas || $detraccion <= 0) {
            return $cuotas;
        }
        $suma = round(array_sum(array_map(fn ($c) => (float) ($c['monto'] ?? 0), $cuotas)), 2);
        if (abs($suma - round($total, 2)) < 0.01) {
            $ultima = array_key_last($cuotas);
            $cuotas[$ultima]['monto'] = round((float) ($cuotas[$ultima]['monto'] ?? 0) - $detraccion, 2);
        }

        return $cuotas;
    }

    /** "022 Otros servicios empresariales" */
    public static function nombre(?string $codigo): string
    {
        return $codigo && isset(self::CATALOGO[$codigo]) ? $codigo.' '.self::CATALOGO[$codigo][0] : (string) $codigo;
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Consultas a fuentes públicas:
 *  - RUC: el padrón de SUNAT cargado en el sistema (PadronRuc) y, de respaldo, apiperu.dev.
 *  - DNI: el padrón (RUC 10); si no lo encuentra, json.pe (JSONPE_TOKEN) y, de respaldo, apiperu.dev (APIPERU_TOKEN).
 *  - Tipo de cambio SUNAT: apiperu.dev, guardado en la tabla tipo_cambio para no gastar consultas del plan.
 *  - Estado de un comprobante en SUNAT: json.pe (si hay token JSONPE_TOKEN; tiene más créditos) y, de respaldo, apiperu.dev.
 */
class ConsultaPeru
{
    private static function apiperu(string $ruta, array $datos): ?array
    {
        $token = config('services.apiperu.token');
        if (! $token) {
            return null;
        }
        try {
            $r = Http::timeout(10)->withOptions(['verify' => false])->acceptJson()->withToken($token)
                ->post(rtrim(config('services.apiperu.url'), '/').'/'.$ruta, $datos)->json();

            return ! empty($r['success']) ? ($r['data'] ?? null) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Pregunta a SUNAT por un comprobante: primero json.pe (si hay token) y, si no responde o no tiene créditos,
     * apiperu.dev. Gasta 1 consulta del que respondió. Devuelve la respuesta del servicio (o la última que falló).
     *
     * @param  array{ruc_emisor: string, codigo_tipo_documento: string, serie_documento: string, numero_documento: string, fecha_de_emision: string, total: float}  $datos
     * @return array{json: array, status: int, servicio: string}|null null = sin ningún token
     */
    private static function consultarCpe(array $datos, int $espera = 15): ?array
    {
        $servicios = array_filter([
            'json.pe' => config('services.jsonpe.token') ? [config('services.jsonpe.token'), rtrim((string) config('services.jsonpe.url'), '/').'/cpe'] : null,
            'apiperu.dev' => config('services.apiperu.token') ? [config('services.apiperu.token'), rtrim((string) config('services.apiperu.url'), '/').'/cpe'] : null,
        ]);
        $ultima = null;
        foreach ($servicios as $servicio => [$token, $url]) {
            // json.pe pide la fecha como dd/mm/yyyy y los datos como texto
            $cuerpo = $servicio === 'json.pe' ? array_map('strval', ['fecha_de_emision' => self::fechaDmy($datos['fecha_de_emision'])] + $datos) : $datos;
            try {
                $r = Http::timeout($espera)->withOptions(['verify' => false])->acceptJson()->withToken($token)->post($url, $cuerpo);
                $ultima = ['json' => $r->json() ?? [], 'status' => $r->status(), 'servicio' => $servicio];
            } catch (\Throwable) {
                $ultima = ['json' => [], 'status' => 0, 'servicio' => $servicio];
            }
            if (! empty($ultima['json']['success']) && isset($ultima['json']['data']['comprobante_estado_descripcion'])) {
                return $ultima;
            }
        }

        return $ultima;
    }

    /** 2026-11-30 → 30/11/2026 (si ya viene así, igual) */
    private static function fechaDmy(string $fecha): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $fecha, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : $fecha;
    }

    /**
     * Estado de un comprobante en SUNAT (json.pe o apiperu.dev). Gasta 1 consulta.
     *
     * @return array{estado: string, codigo: string, empresa_estado: ?string, empresa_condicion: ?string}|null null = sin token o sin respuesta
     */
    public static function estadoCpe(string $ruc, string $tipo, string $serie, string $numero, string $fecha, float $total): ?array
    {
        $r = self::consultarCpe(['ruc_emisor' => $ruc, 'codigo_tipo_documento' => $tipo, 'serie_documento' => $serie,
            'numero_documento' => $numero, 'fecha_de_emision' => $fecha, 'total' => round($total, 2)], 10);
        $d = $r && ! empty($r['json']['success']) ? ($r['json']['data'] ?? null) : null;

        return $d && isset($d['comprobante_estado_descripcion']) ? [
            'estado' => mb_strtoupper((string) $d['comprobante_estado_descripcion']), 'codigo' => (string) ($d['comprobante_estado_codigo'] ?? ''),
            'empresa_estado' => $d['empresa_estado_descripcion'] ?? $d['empresa_estado_description'] ?? null, 'empresa_condicion' => $d['empresa_condicion_descripcion'] ?? null,
        ] : null;
    }

    /**
     * Valida un comprobante en SUNAT (json.pe o apiperu.dev) y explica el resultado, también cuando no se pudo consultar.
     * Se guarda 10 minutos para no gastar consultas del plan si se pulsa otra vez.
     *
     * @return array{ok: bool, estado: ?string, color: string, mensaje: string, empresa_estado: ?string, empresa_condicion: ?string, observaciones: array<int, string>}
     */
    public static function validarCpe(string $ruc, string $tipo, string $serie, string $numero, string $fecha, float $total): array
    {
        $falla = fn (string $mensaje) => ['ok' => false, 'estado' => null, 'color' => 'slate', 'mensaje' => $mensaje,
            'empresa_estado' => null, 'empresa_condicion' => null, 'observaciones' => []];
        if (! config('services.jsonpe.token') && ! config('services.apiperu.token')) {
            return $falla('Falta el token de json.pe o de apiperu.dev (JSONPE_TOKEN o APIPERU_TOKEN en el archivo .env).');
        }
        $datos = ['ruc_emisor' => $ruc, 'codigo_tipo_documento' => $tipo, 'serie_documento' => mb_strtoupper(trim($serie)),
            'numero_documento' => (string) (int) $numero, 'fecha_de_emision' => $fecha, 'total' => round($total, 2)];

        $llave = 'cpe-validar:'.md5(json_encode($datos));
        if ($guardado = Cache::get($llave)) {
            return $guardado;
        }
        $resultado = (function () use ($datos, $falla) {
            $r = self::consultarCpe($datos);
            if (! $r || $r['status'] === 0) {
                return $falla('No hubo conexión con el servicio de consulta. Intenta en unos segundos.');
            }
            $j = $r['json'];
            $status = $r['status'];
            if (empty($j['success']) || ! isset($j['data']['comprobante_estado_descripcion'])) {
                return $falla(match (true) {
                    $status === 401 || $status === 402 || $status === 403 => "El token de {$r['servicio']} no es válido o se acabaron sus créditos.",
                    ! empty($j['retryable']) || $status >= 500 => 'SUNAT no responde en este momento. Intenta en unos segundos.',
                    ($j['code'] ?? '') === 'invalid_input' || $status === 400 => 'SUNAT no acepta esos datos: revisa el RUC, la serie, el número, la fecha y el total.',
                    default => $j['message'] ?? 'No se pudo consultar.',
                });
            }
            $d = $j['data'];
            $estado = mb_strtoupper(trim((string) $d['comprobante_estado_descripcion']));
            [$color, $mensaje] = match (true) {
                str_contains($estado, 'ACEPTADO') => ['emerald', 'El comprobante es válido: está informado y aceptado en SUNAT.'],
                str_contains($estado, 'ANULADO') || str_contains($estado, 'BAJA') => ['rose', 'El comprobante fue anulado: ya no tiene validez.'],
                str_contains($estado, 'NO EXISTE') => ['amber', 'SUNAT no lo tiene registrado: aún no fue enviado o los datos (fecha, total) no coinciden.'],
                str_contains($estado, 'AUTORIZADO') => ['amber', 'Comprobante físico: SUNAT informa su autorización de impresión.'],
                default => ['slate', 'Estado informado por SUNAT.'],
            };

            return ['ok' => true, 'estado' => $estado, 'color' => $color, 'mensaje' => $mensaje,
                'empresa_estado' => $d['empresa_estado_descripcion'] ?? $d['empresa_estado_description'] ?? null, 'empresa_condicion' => $d['empresa_condicion_descripcion'] ?? null,
                'observaciones' => array_values(array_filter((array) ($d['observaciones'] ?? []), 'is_string'))];
        })();
        // Solo se guarda una respuesta de SUNAT (un error de conexión se vuelve a intentar)
        if ($resultado['ok']) {
            Cache::put($llave, $resultado, 600);
        }

        return $resultado;
    }

    /**
     * ¿Es un RUC que puede existir? Empieza con 10, 15, 16, 17 o 20 y su último dígito cuadra (módulo 11 de SUNAT).
     * Así no se gasta una consulta en números inventados.
     */
    public static function rucValido(string $ruc): bool
    {
        if (! preg_match('/^(10|15|16|17|20)\d{9}$/', $ruc)) {
            return false;
        }
        $suma = 0;
        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $factor) {
            $suma += (int) $ruc[$i] * $factor;
        }

        return (11 - $suma % 11) % 10 === (int) $ruc[10];
    }

    /** @return array{nombre:string, direccion:?string, estado:?string, condicion:?string, ubigeo:?string}|null */
    public static function ruc(string $ruc): ?array
    {
        if (! self::rucValido($ruc)) {
            return null;
        }
        // Primero el padrón de SUNAT cargado en el propio sistema; si no está (RUC nuevo de hoy), apiperu.dev
        if ($propio = PadronRuc::ruc($ruc)) {
            return $propio;
        }
        if (! ($d = self::apiperu('ruc', ['ruc' => $ruc])) || empty($d['nombre_o_razon_social'])) {
            return null;
        }
        $direccion = trim(implode(' - ', array_filter([trim((string) ($d['direccion'] ?? '')), trim((string) ($d['departamento'] ?? ''))])));

        return ['nombre' => trim($d['nombre_o_razon_social']), 'direccion' => $direccion !== '' && $direccion !== '-' ? $direccion : null,
            'estado' => $d['estado'] ?? null, 'condicion' => $d['condicion'] ?? null, 'ubigeo' => null];
    }

    /**
     * El nombre de un DNI en json.pe (1 crédito). Se arma como el padrón de SUNAT: apellidos y nombres sin coma
     * (json.pe lo da como "APELLIDOS, NOMBRES").
     */
    private static function dniJsonPe(string $dni): ?string
    {
        $token = config('services.jsonpe.token');
        if (! $token) {
            return null;
        }
        try {
            $r = Http::timeout(10)->withOptions(['verify' => false])->acceptJson()->withToken($token)
                ->post(rtrim((string) config('services.jsonpe.url'), '/').'/dni', ['dni' => $dni])->json();
        } catch (\Throwable) {
            return null;
        }
        if (empty($r['success']) || ! is_array($d = $r['data'] ?? null)) {
            return null;
        }
        $nombre = trim(preg_replace('/\s+/', ' ', implode(' ', [$d['apellido_paterno'] ?? '', $d['apellido_materno'] ?? '', $d['nombres'] ?? ''])));

        return $nombre !== '' ? $nombre : (trim(str_replace(',', '', (string) ($d['nombre_completo'] ?? ''))) ?: null);
    }

    /** @return array{nombre:string, fuente:string}|null */
    public static function dni(string $dni): ?array
    {
        if (! preg_match('/^\d{8}$/', $dni) || $dni === '00000000') {
            return null;
        }
        // Personas con RUC 10 en el padrón propio; si no, json.pe (RENIEC) y, de respaldo, apiperu.dev
        if ($propio = PadronRuc::dni($dni)) {
            return ['nombre' => $propio['nombre'], 'fuente' => 'padron'];
        }
        if ($nombre = self::dniJsonPe($dni)) {
            return ['nombre' => $nombre, 'fuente' => 'jsonpe'];
        }
        if (($d = self::apiperu('dni', ['dni' => $dni])) && ! empty($d['nombre_completo'])) {
            return ['nombre' => trim($d['nombre_completo']), 'fuente' => 'apiperu'];
        }

        return null;
    }

    /**
     * Tipo de cambio SUNAT (compra y venta) que rige en esa fecha. Se guarda: la segunda consulta del mismo día no gasta plan.
     *
     * @return array{fecha:string, moneda:string, compra:float, venta:float, fecha_sunat:?string}|null
     */
    public static function tipoCambio(string $fecha, string $moneda = 'USD'): ?array
    {
        $moneda = strtoupper($moneda) === 'EUR' ? 'EUR' : 'USD';
        $guardado = Schema::hasTable('tipo_cambio')
            ? DB::table('tipo_cambio')->where('fecha', $fecha)->where('moneda', $moneda)->first() : null;
        if ($guardado) {
            return ['fecha' => $fecha, 'moneda' => $moneda, 'compra' => (float) $guardado->compra, 'venta' => (float) $guardado->venta, 'fecha_sunat' => $guardado->fecha_sunat];
        }

        $d = self::apiperu('tipo-de-cambio', ['fecha' => $fecha, 'moneda' => $moneda]);
        if (! $d || ! isset($d['compra'], $d['venta'])) {
            return null;
        }
        $fila = ['fecha' => $fecha, 'moneda' => $moneda, 'compra' => (float) $d['compra'], 'venta' => (float) $d['venta'], 'fecha_sunat' => $d['fecha_sunat'] ?? null];
        if (Schema::hasTable('tipo_cambio')) {
            DB::table('tipo_cambio')->insertOrIgnore($fila + ['creado' => now()]);
        }

        return $fila;
    }
}

<?php

namespace App\Support\Sunat;

use App\Models\Empresa;
use App\Support\Tenancy\Tenancy;
use Carbon\Carbon;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Convierte el certificado digital (.pfx / .p12) a .pem para firmar los XML.
 *
 * OpenSSL 3 (el de PHP 8.3) no lee los .pfx antiguos cifrados con RC2, que es como vienen muchos certificados
 * en Perú. Si la lectura normal falla por eso:
 *  - Linux (VPS): se usa el comando openssl del sistema con -legacy (el proveedor legacy viene con openssl-libs).
 *  - Windows (Laragon): un proceso PHP aparte con el proveedor "legacy" activado (PHP trae legacy.dll en extras/ssl).
 */
class Certificado
{
    /** @return array{pem: string, desde: ?string, hasta: ?string, titular: ?string} */
    public static function aPem(string $pfx, string $password): array
    {
        $certs = [];
        if (! @openssl_pkcs12_read($pfx, $certs, $password)) {
            $error = self::erroresOpenssl();

            if (str_contains($error, 'unsupported')) {
                $certs = self::leerConProveedorLegacy($pfx, $password);
            } elseif (str_contains($error, 'mac verify failure') || str_contains($error, 'invalid password')) {
                throw new RuntimeException('La contraseña del certificado es incorrecta.');
            } else {
                throw new RuntimeException('No se pudo leer el certificado: '.($error ?: 'formato no válido.'));
            }
        }

        if (empty($certs['cert']) || empty($certs['pkey'])) {
            throw new RuntimeException('El certificado no contiene la clave privada.');
        }

        $info = openssl_x509_parse($certs['cert']) ?: [];

        return [
            'pem' => $certs['cert'].$certs['pkey'],
            'desde' => isset($info['validFrom_time_t']) ? date('Y-m-d', $info['validFrom_time_t']) : null,
            'hasta' => isset($info['validTo_time_t']) ? date('Y-m-d', $info['validTo_time_t']) : null,
            'titular' => $info['subject']['CN'] ?? null,
        ];
    }

    /**
     * Linux: openssl pkcs12 -legacy. Bajo Apache, PHP_BINARY es php-fpm (no ejecuta scripts), por eso no se usa PHP.
     * La contraseña va por variable de entorno, nunca en la línea de comandos.
     */
    private static function leerConOpensslCli(string $pfx, string $password): array
    {
        $openssl = is_file('/usr/bin/openssl') ? '/usr/bin/openssl' : 'openssl';
        $pfxPath = storage_path('app/tmp_cert_'.bin2hex(random_bytes(6)).'.pfx');
        file_put_contents($pfxPath, $pfx);
        try {
            $proceso = new Process([$openssl, 'pkcs12', '-in', $pfxPath, '-nodes', '-legacy', '-passin', 'env:TUSHPA_PASS'],
                null, ['TUSHPA_PASS' => $password]);
            $proceso->setTimeout(30)->run();
            $salida = $proceso->getOutput();
            if (! $proceso->isSuccessful()) {
                $err = $proceso->getErrorOutput();
                if (stripos($err, 'mac verify') !== false || stripos($err, 'invalid password') !== false) {
                    throw new RuntimeException('La contraseña del certificado es incorrecta.');
                }
                throw new RuntimeException('No se pudo convertir el certificado antiguo: '.trim($err));
            }
        } finally {
            @unlink($pfxPath);
        }

        // La clave privada y el certificado que le corresponde (el .pfx puede traer también la cadena de la entidad)
        preg_match('/-----BEGIN (?:RSA |EC )?PRIVATE KEY-----.+?-----END (?:RSA |EC )?PRIVATE KEY-----/s', $salida, $clave);
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $salida, $certs);
        $pkey = $clave[0] ?? '';
        $cert = '';
        foreach ($certs[0] as $c) {
            if ($pkey && openssl_x509_check_private_key($c, $pkey)) {
                $cert = $c;
                break;
            }
        }

        return ['cert' => $cert ? $cert."\n" : '', 'pkey' => $pkey ? $pkey."\n" : ''];
    }

    private static function erroresOpenssl(): string
    {
        $errores = [];
        while ($e = openssl_error_string()) {
            $errores[] = $e;
        }

        return implode(' | ', $errores);
    }

    private static function leerConProveedorLegacy(string $pfx, string $password): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return self::leerConOpensslCli($pfx, $password);
        }
        $phpDir = dirname((string) php_ini_loaded_file());
        $phpExe = PHP_OS_FAMILY === 'Windows' ? $phpDir.DIRECTORY_SEPARATOR.'php.exe' : (PHP_BINARY ?: 'php');
        $modulos = $phpDir.DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl';

        if (! is_file($phpExe)) {
            throw new RuntimeException('El certificado usa un formato antiguo y no se encontró php.exe para convertirlo.');
        }

        $tmp = storage_path('app/tmp_cert_'.bin2hex(random_bytes(6)));
        $cnf = $tmp.'.cnf';
        $pfxPath = $tmp.'.pfx';
        file_put_contents($cnf, "openssl_conf = openssl_init\n[openssl_init]\nproviders = provider_sect\n"
            ."[provider_sect]\ndefault = default_sect\nlegacy = legacy_sect\n"
            ."[default_sect]\nactivate = 1\n[legacy_sect]\nactivate = 1\n");
        file_put_contents($pfxPath, $pfx);

        try {
            // La contraseña viaja por variable de entorno, no por la línea de comandos
            $script = '$c = []; if (!openssl_pkcs12_read(file_get_contents(getenv("TUSHPA_PFX")), $c, getenv("TUSHPA_PASS"))) {'
                .' fwrite(STDERR, (string) openssl_error_string()); exit(1); }'
                .' echo json_encode(["cert" => $c["cert"] ?? "", "pkey" => $c["pkey"] ?? ""]);';

            $proceso = new Process([$phpExe, '-n', '-d', 'extension_dir='.$phpDir.DIRECTORY_SEPARATOR.'ext',
                '-d', 'extension=openssl', '-r', $script], null, [
                    'OPENSSL_CONF' => $cnf, 'OPENSSL_MODULES' => $modulos,
                    'TUSHPA_PFX' => $pfxPath, 'TUSHPA_PASS' => $password,
                ]);
            $proceso->setTimeout(30)->run();

            if (! $proceso->isSuccessful()) {
                $err = $proceso->getErrorOutput();
                if (str_contains($err, 'mac verify failure') || str_contains($err, 'invalid password')) {
                    throw new RuntimeException('La contraseña del certificado es incorrecta.');
                }
                throw new RuntimeException('No se pudo convertir el certificado antiguo: '.trim($err ?: $proceso->getOutput()));
            }

            return json_decode($proceso->getOutput(), true) ?: [];
        } finally {
            @unlink($cnf);
            @unlink($pfxPath);
        }
    }

    /**
     * Vencimiento que ve el cliente: el puesto a mano en el panel (por ejemplo, hasta cuándo pagó el certificado) o, si no
     * hay, el real. Solo para mostrar y avisar: para firmar se usa siempre el real. En un estudio contable el manual es
     * solo de su propia empresa (el RUC del sistema), no de las empresas que lleva.
     */
    public static function venceParaCliente(?string $real, ?string $ruc = null): ?string
    {
        $cliente = Tenancy::cliente();
        $manual = $cliente && ($ruc === null || (string) $cliente->ruc === $ruc) ? $cliente->cert_vence_manual : null;

        return $manual ? $manual->toDateString() : $real;
    }

    /** Días que le quedan al certificado (0 = vence hoy, negativo = ya venció); null si no hay fecha */
    public static function diasRestantes(?string $hasta): ?int
    {
        if (! $hasta) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays(Carbon::parse($hasta)->startOfDay(), false);
    }

    /** En producción SUNAT rechaza lo firmado con un certificado vencido: se corta antes de firmar (el comprobante sigue pendiente) */
    public static function exigirVigente(Empresa $empresa): void
    {
        $dias = self::diasRestantes($empresa->fec_fin_cer);
        if ((string) $empresa->produccion === '1' && $dias !== null && $dias < 0) {
            throw new RuntimeException('Tu certificado digital venció el '.Carbon::parse($empresa->fec_fin_cer)->format('d/m/Y')
                .': SUNAT ya no acepta comprobantes firmados con él. Renuévalo y súbelo en Editar empresa; tus comprobantes quedan pendientes para enviarlos después.');
        }
    }
}

<?php

namespace App\Support;

use App\Models\Producto;
use App\Models\Turno;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Agencia de viajes: vende pasajes de otras empresas (aerolíneas, buses, lanchas). Cada venta lleva el viaje, varios
 * pasajeros (con DNI que se busca solo, o a mano: menores sin documento, extranjeros) y, por cada uno, la tarifa y tasas
 * de la empresa, el cargo por servicio de la agencia y la comisión que le paga la empresa. La ganancia es cargo + comisión.
 *
 * Cómo factura (Configurar agencia):
 *  - TOTAL: un comprobante por todo, una línea por pasajero.
 *  - DETALLADO: el pasaje de cada pasajero y el cargo por servicio en líneas aparte.
 *  - SERVICIO: solo el cargo por servicio (el pasaje lo factura la aerolínea o la empresa de transporte). Lo que el cliente
 *    entrega por el pasaje se anota aparte (agv_movimientos) para que la caja cuadre.
 */
class AgenciaViajes
{
    public const MODOS = ['TOTAL' => 'Todo en un comprobante', 'DETALLADO' => 'Pasaje y cargo por separado', 'SERVICIO' => 'Solo el cargo por servicio'];

    public const TIPOS = ['AEREO' => ['Aéreo', 'fa-plane'], 'TERRESTRE' => ['Bus', 'fa-bus'], 'FLUVIAL' => ['Lancha', 'fa-ship'], 'OTRO' => ['Otro', 'fa-ticket']];

    public const EMISION = ['CONSOLIDADOR' => 'Lo compro a un consolidador', 'WEB' => 'Lo compro en su web o agencia', 'GDS' => 'Lo emito yo (KIU, Amadeus, Sabre)'];

    public const COMISIONES = ['NINGUNA' => 'Sin comisión', 'PORCENTAJE' => '% de la tarifa', 'MONTO' => 'S/ por pasajero'];

    public const PASAJEROS = ['ADULTO' => 'Adulto', 'NINO' => 'Niño', 'INFANTE' => 'Infante'];

    /** Documentos del pasajero: 0 = sin documento (un menor que aún no tiene DNI) */
    public const DOCUMENTOS = ['1' => 'DNI', '4' => 'C. extranjería', '7' => 'Pasaporte', '0' => 'Sin documento'];

    /** La configuración de la sucursal (con sus valores de siempre si aún no se guardó) */
    public static function config(int $sucursal): object
    {
        return DB::table('agv_config')->where('id_empresa_negocio', $sucursal)->first()
            ?? (object) ['modo_factura' => 'TOTAL', 'cargo_defecto' => 0];
    }

    public static function guardarConfig(int $sucursal, string $modo, float $cargo): void
    {
        DB::table('agv_config')->updateOrInsert(['id_empresa_negocio' => $sucursal],
            ['modo_factura' => isset(self::MODOS[$modo]) ? $modo : 'TOTAL', 'cargo_defecto' => round(max(0, $cargo), 2), 'updated_at' => now(), 'created_at' => now()]);
    }

    public static function proveedores(int $sucursal, bool $soloActivos = false): Collection
    {
        return DB::table('agv_proveedores')->where('id_empresa_negocio', $sucursal)->when($soloActivos, fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')->get();
    }

    /** La comisión que la empresa le paga a la agencia por un pasajero */
    public static function comision(object $proveedor, float $tarifa): float
    {
        return match ($proveedor->comision_tipo) {
            'PORCENTAJE' => round($tarifa * (float) $proveedor->comision_valor / 100, 2),
            'MONTO' => round((float) $proveedor->comision_valor, 2),
            default => 0.0,
        };
    }

    /** Tipo de pasajero por su edad el día del viaje: menos de 2 años infante, menos de 12 niño */
    public static function tipoPorEdad(?string $nacimiento, string $viaje): ?string
    {
        if (! $nacimiento) {
            return null;
        }
        $edad = Carbon::parse($nacimiento)->diffInYears(Carbon::parse($viaje));

        return $edad < 2 ? 'INFANTE' : ($edad < 12 ? 'NINO' : 'ADULTO');
    }

    /** Producto de servicio (sin stock) que lleva cada línea del comprobante: el pasaje y el cargo por servicio */
    private static function producto(User $user, string $clave, string $nombre): int
    {
        $suc = (int) $user->id_empresa_negocio;
        $procod = 'AGV-'.$clave.'-'.$suc;
        if ($id = DB::table('productos')->where('id_empresa_negocio', $suc)->where('procod', $procod)->value('IdProducto')) {
            return (int) $id;
        }
        $cat = DB::table('categorias')->where('id_empresa_negocio', $suc)->where('cat_nom', 'AGENCIA DE VIAJES')->value('cat_id')
            ?? DB::table('categorias')->insertGetId(['cat_nom' => 'AGENCIA DE VIAJES', 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $suc,
                'tip_pro_id' => DB::table('tipo_producto')->where('id_empresa_negocio', $suc)->value('tip_pro_id') ?? 1,
                'cat_acom' => 0, 'visible' => 0, 'predeterminado' => 0]);

        return (int) Producto::create(['procod' => $procod, 'pronom' => $nombre, 'umecod' => 'ZZ', 'costo' => 0, 'propun' => 0,
            'promocion' => 9, 'cat_id' => $cat, 'stock_min' => 0, 'proest' => 'Activo', 'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $suc])->IdProducto;
    }

    /**
     * Revisa los pasajeros y les pone su precio y comisión.
     *
     * @param  list<array<string, mixed>>  $pasajeros
     * @return list<array<string, mixed>>
     */
    private static function prepararPasajeros(array $pasajeros, object $proveedor, string $salida): array
    {
        $filas = [];
        foreach (array_values($pasajeros) as $i => $p) {
            $n = $i + 1;
            $nombre = mb_strtoupper(trim((string) ($p['nombre'] ?? '')));
            $tdicod = (string) ($p['tdicod'] ?? '1');
            $doc = preg_replace('/\s+/', '', (string) ($p['doc'] ?? ''));
            if ($nombre === '') {
                throw new \RuntimeException("Falta el nombre del pasajero {$n}.");
            }
            if (! isset(self::DOCUMENTOS[$tdicod])) {
                throw new \RuntimeException("Tipo de documento no válido en el pasajero {$n}.");
            }
            if ($tdicod !== '0' && $doc === '') {
                throw new \RuntimeException("Falta el documento del pasajero {$n} (si es un menor sin DNI, elige «Sin documento»).");
            }
            if ($tdicod === '1' && ! preg_match('/^\d{8}$/', $doc)) {
                throw new \RuntimeException("El DNI del pasajero {$n} tiene 8 dígitos.");
            }
            $nacimiento = ! empty($p['fecha_nac']) ? Carbon::parse($p['fecha_nac'])->toDateString() : null;
            $tipo = self::tipoPorEdad($nacimiento, $salida) ?? (isset(self::PASAJEROS[$p['tipo'] ?? '']) ? $p['tipo'] : 'ADULTO');
            if ($tdicod === '0' && $tipo === 'ADULTO') {
                throw new \RuntimeException("El pasajero {$n} no tiene documento: solo un menor viaja sin documento (pon su fecha de nacimiento).");
            }
            $tarifa = round(max(0, (float) ($p['tarifa'] ?? 0)), 2);
            $tasas = round(max(0, (float) ($p['tasas'] ?? 0)), 2);
            $cargo = round(max(0, (float) ($p['cargo'] ?? 0)), 2);
            if ($tarifa + $tasas + $cargo <= 0) {
                throw new \RuntimeException("Falta el precio del pasajero {$n}.");
            }
            $filas[] = ['tdicod' => $tdicod, 'doc' => $doc ?: null, 'nombre' => mb_substr($nombre, 0, 150), 'fecha_nac' => $nacimiento, 'tipo' => $tipo,
                'boleto' => mb_substr(trim((string) ($p['boleto'] ?? '')), 0, 30) ?: null,
                'tarifa' => $tarifa, 'tasas' => $tasas, 'cargo' => $cargo, 'comision' => self::comision($proveedor, $tarifa)];
        }
        if (! $filas) {
            throw new \RuntimeException('Agrega al menos un pasajero.');
        }

        return $filas;
    }

    /**
     * Las líneas del comprobante según cómo factura la agencia. En SERVICIO, sin cargo no hay comprobante (lista vacía).
     *
     * @param  list<array<string, mixed>>  $pasajeros
     * @return list<array<string, mixed>>
     */
    public static function lineas(User $user, string $modo, string $viaje, array $pasajeros): array
    {
        $texto = fn ($p) => mb_substr('PASAJE '.$viaje.' · '.$p['nombre'].($p['doc'] ? ' '.$p['doc'] : ''), 0, 150);
        $cargos = round(array_sum(array_column($pasajeros, 'cargo')), 2);
        $lineaCargo = fn () => ['IdProducto' => self::producto($user, 'CARGO', 'CARGO POR SERVICIO'), 'cantidad' => 1, 'precio' => $cargos,
            'descripcion' => mb_substr('CARGO POR SERVICIO · '.$viaje.' ('.count($pasajeros).' PASAJERO'.(count($pasajeros) > 1 ? 'S' : '').')', 0, 150)];

        return match ($modo) {
            'SERVICIO' => $cargos > 0 ? [$lineaCargo()] : [],
            'DETALLADO' => [...array_map(fn ($p) => ['IdProducto' => self::producto($user, 'PASAJE', 'PASAJE'), 'cantidad' => 1,
                'precio' => round($p['tarifa'] + $p['tasas'], 2), 'descripcion' => $texto($p)], array_values(array_filter($pasajeros, fn ($p) => $p['tarifa'] + $p['tasas'] > 0))),
                ...($cargos > 0 ? [$lineaCargo()] : [])],
            default => array_map(fn ($p) => ['IdProducto' => self::producto($user, 'PASAJE', 'PASAJE'), 'cantidad' => 1,
                'precio' => round($p['tarifa'] + $p['tasas'] + $p['cargo'], 2), 'descripcion' => $texto($p)], $pasajeros),
        };
    }

    /** "LIMA → CUSCO 20/12/2026 08:30 LA2021" (y el regreso si lo hay) */
    public static function textoViaje(object|array $v): string
    {
        $v = (object) $v;
        $ida = mb_strtoupper($v->origen.' → '.$v->destino).' '.Carbon::parse($v->salida)->format('d/m/Y H:i').($v->numero ? ' '.mb_strtoupper($v->numero) : '');

        return $ida.(! empty($v->regreso) ? ' · REGRESO '.Carbon::parse($v->regreso)->format('d/m/Y H:i').(! empty($v->numero_regreso) ? ' '.mb_strtoupper($v->numero_regreso) : '') : '');
    }

    /**
     * Vende los pasajes: guarda la venta con sus pasajeros y emite el comprobante con el turno de quien cobra.
     * Al contado o por partes (adelanto: el resto queda en cuentas por cobrar).
     *
     * @param  array<string, mixed>  $d  proveedor_id, origen, destino, salida, numero, regreso, numero_regreso, reserva, pasajeros[],
     *                                   tdocod, clinum, clinom, clidir, telefono, id_med_pag, operacion, a_cuenta, observacion
     * @return int la venta
     */
    public static function vender(User $user, array $d): int
    {
        $suc = (int) $user->id_empresa_negocio;

        return DB::transaction(function () use ($user, $d, $suc) {
            $proveedor = DB::table('agv_proveedores')->where('id', $d['proveedor_id'] ?? 0)->where('id_empresa_negocio', $suc)->where('activo', true)->first();
            if (! $proveedor) {
                throw new \RuntimeException('Elige la empresa del pasaje.');
            }
            $salida = Carbon::parse($d['salida']);
            $regreso = ! empty($d['regreso']) ? Carbon::parse($d['regreso']) : null;
            if ($regreso && $regreso->lt($salida)) {
                throw new \RuntimeException('El regreso es antes de la ida.');
            }
            $pasajeros = self::prepararPasajeros($d['pasajeros'] ?? [], $proveedor, $salida->toDateTimeString());
            $viaje = ['origen' => trim((string) $d['origen']), 'destino' => trim((string) $d['destino']), 'salida' => $salida->toDateTimeString(),
                'numero' => trim((string) ($d['numero'] ?? '')) ?: null, 'regreso' => $regreso?->toDateTimeString(),
                'numero_regreso' => trim((string) ($d['numero_regreso'] ?? '')) ?: null];
            $modo = self::config($suc)->modo_factura;
            $totalPasajes = round(array_sum(array_map(fn ($p) => $p['tarifa'] + $p['tasas'], $pasajeros)), 2);
            $totalCargos = round(array_sum(array_column($pasajeros, 'cargo')), 2);

            // Quién paga: el que se escribió o el primer pasajero con documento
            $pagador = collect($pasajeros)->first(fn ($p) => $p['doc']);
            if (! empty($d['clinum'])) {
                $clinum = preg_replace('/\D/', '', (string) $d['clinum']);
                $clitdi = strlen($clinum) === 11 ? '6' : '1';
            } else {
                $clinum = (string) ($pagador['doc'] ?? '');
                $clitdi = (string) ($pagador['tdicod'] ?? '1');
            }
            $clinom = mb_strtoupper(trim((string) (($d['clinom'] ?? null) ?: ($pagador['nombre'] ?? $pasajeros[0]['nombre']))));

            // En SERVICIO el pasaje no va en el comprobante: lo que paga hoy cubre primero el cargo y el resto es del pasaje
            $cobroPasaje = $saldoPasaje = 0.0;
            if ($modo === 'SERVICIO') {
                $aCuenta = round((float) ($d['a_cuenta'] ?? 0), 2);
                $total = round($totalPasajes + $totalCargos, 2);
                $pagaHoy = $aCuenta > 0 && $aCuenta < $total ? $aCuenta : $total;
                $alCargo = min($pagaHoy, $totalCargos);
                $cobroPasaje = round($pagaHoy - $alCargo, 2);
                $saldoPasaje = round($totalPasajes - $cobroPasaje, 2);
                $d['a_cuenta'] = $alCargo < $totalCargos ? $alCargo : 0;
            }

            $cabId = null;
            $lineas = self::lineas($user, $modo, self::textoViaje($viaje), $pasajeros);
            if ($lineas) {
                $cabId = self::emitir($user, $lineas, $d, $clinum, $clitdi, $clinom, $viaje);
            }

            $codigo = strtoupper(Str::random(8));
            $ventaId = DB::table('agv_ventas')->insertGetId($viaje + [
                'id_empresa_negocio' => $suc, 'codigo' => $codigo, 'saldo_pasaje' => $saldoPasaje, 'proveedor_id' => $proveedor->id,
                'reserva' => mb_strtoupper(trim((string) ($d['reserva'] ?? ''))) ?: null, 'modo_factura' => $modo, 'IdCpe_cabecera' => $cabId,
                'clinum' => $clinum ?: null, 'clinom' => mb_substr($clinom, 0, 200), 'telefono' => ($d['telefono'] ?? null) ?: null,
                'total_pasajes' => $totalPasajes, 'total_cargos' => $totalCargos,
                'total_comision' => round(array_sum(array_column($pasajeros, 'comision')), 2), 'total' => round($totalPasajes + $totalCargos, 2),
                'observacion' => mb_substr(trim((string) ($d['observacion'] ?? '')), 0, 300) ?: null,
                'IdUsuario' => $user->IdUsuario, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($pasajeros as $p) {
                DB::table('agv_pasajeros')->insert($p + ['venta_id' => $ventaId, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($cobroPasaje > 0) {
                self::cobrarPasaje($user, $ventaId, $codigo, $clinom, $cobroPasaje, (int) ($d['id_med_pag'] ?? 0) ?: null, $d['operacion'] ?? null);
            }

            return $ventaId;
        });
    }

    /** Emite la boleta, factura o nota de venta (al contado o con adelanto) */
    private static function emitir(User $user, array $lineas, array $d, string $clinum, string $clitdi, string $clinom, array $viaje): int
    {
        $suc = (int) $user->id_empresa_negocio;
        $turno = Turno::where('IdUsuario', $user->IdUsuario)->where('id_empresa_negocio', $suc)->where('estado', 'ABIERTO')->first();
        if (! $turno) {
            throw new \RuntimeException('Debes aperturar tu turno de caja antes de cobrar.');
        }
        $tdocod = in_array($d['tdocod'] ?? null, ['01', '03', '13'], true) ? $d['tdocod'] : '03';
        if ($tdocod === '01' && strlen($clinum) !== 11) {
            throw new \RuntimeException('Para factura escribe el RUC (11 dígitos) de quien paga.');
        }
        $total = round(array_sum(array_map(fn ($l) => $l['cantidad'] * $l['precio'], $lineas)), 2);
        $aCuenta = round((float) ($d['a_cuenta'] ?? 0), 2);
        $porPartes = $aCuenta > 0 && $aCuenta < $total;
        $medio = ($d['id_med_pag'] ?? null) ?: null;
        $contado = DB::table('credito_dias')->where('id_empresa_negocio', $suc)->where('cre_dia_tip', 'CONTADO')->value('cre_dia_id');

        return Comprobante::emitir($user, $turno, [
            'tdocod' => $tdocod, 'estadopago' => $porPartes ? Comprobante::creditoDe($user) : $contado, 'fecEmi' => now()->toDateString(),
            // Lo que falta pagar vence el día del viaje (o mañana, si viaja hoy)
            'fecVen' => max(now()->addDay()->toDateString(), Carbon::parse($viaje['salida'])->toDateString()),
            'tdicod' => $clinum !== '' ? $clitdi : '1', 'clinum' => $clinum ?: '00000000',
            'clinom' => $clinom ?: 'CLIENTES VARIOS', 'clidir' => ($d['clidir'] ?? null) ?: '--', 'telefono' => ($d['telefono'] ?? null) ?: null,
            'observaciones' => mb_substr('VIAJE '.Carbon::parse($viaje['salida'])->format('d/m/Y H:i').' '.mb_strtoupper($viaje['origen'].' - '.$viaje['destino']), 0, 100),
            'id_med_pag' => ! $porPartes && $medio ? [$medio] : [], 'mon_med_pag' => ! $porPartes && $medio ? [$total] : [],
            'op_med_pag' => ! $porPartes && $medio && ! empty($d['operacion']) ? [$d['operacion']] : [],
            'paga' => 0, 'a_cuenta' => $porPartes ? $aCuenta : 0, 'a_cuenta_medio' => $porPartes ? $medio : null,
        ], $lineas, ['ped_tip' => 'AGENCIA', 'IdUsuario_ven' => $user->IdUsuario]);
    }

    // ------------------------------------------------------------------ dinero fuera del comprobante

    /**
     * Registra dinero que no va en el comprobante: el pasaje que entrega el cliente (COBRO) o lo que se le paga a la
     * empresa (PAGO). En efectivo entra o sale de la caja del turno abierto; con otro medio va al libro de su banco.
     *
     * @param  array{venta_id?: ?int, proveedor_id?: ?int, id_med_pag: ?int, operacion?: ?string, detalle: string, documento?: ?string}  $d
     */
    private static function mover(User $user, string $tipo, float $monto, array $d): int
    {
        $suc = (int) $user->id_empresa_negocio;
        $movCaja = null;
        if ($d['id_med_pag']) {
            $medio = DB::table('medios_pagos')->where('id_med_pag', $d['id_med_pag'])->where('id_empresa_negocio', $suc)->value('nom_med_pag');
            if ($medio === null) {
                throw new \RuntimeException('Elige el medio de pago.');
            }
            if (mb_strtoupper(trim($medio)) === 'EFECTIVO') {
                $turno = Turno::abiertoDe($user);
                if (! $turno) {
                    throw new \RuntimeException('Para mover efectivo abre tu turno de caja.');
                }
                $movCaja = DB::table('movimientoscaja')->insertGetId([
                    'tip_caj_id' => $tipo === 'COBRO' ? '008' : '009', 'importe' => $monto, 'estado' => 'ACTIVO',
                    'mov_com' => mb_substr($d['detalle'], 0, 255), 'mov_num_doc' => $d['documento'] ?? null,
                    'mov_fecha' => now()->toDateString(), 'registro' => now()->format('Y-m-d H:i:s'), 'IdEmpresa' => $user->IdEmpresa,
                    'id_empresa_negocio' => $suc, 'id_turno' => $turno->id_turno, 'IdUsuario' => $user->IdUsuario,
                ]);
            }
        }

        return DB::table('agv_movimientos')->insertGetId([
            'id_empresa_negocio' => $suc, 'tipo' => $tipo, 'venta_id' => $d['venta_id'] ?? null, 'proveedor_id' => $d['proveedor_id'] ?? null,
            'fecha' => now()->toDateString(), 'monto' => $monto, 'id_med_pag' => $d['id_med_pag'] ?: null,
            'operacion' => mb_substr(trim((string) ($d['operacion'] ?? '')), 0, 30) ?: null, 'mov_caj_id' => $movCaja,
            'IdUsuario' => $user->IdUsuario, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function cobrarPasaje(User $user, int $ventaId, string $codigo, string $cliente, float $monto, ?int $medio, ?string $operacion): void
    {
        $medio = $medio ?: (int) DB::table('medios_pagos')->where('id_empresa_negocio', $user->id_empresa_negocio)->orderByDesc('predeterminado')->value('id_med_pag');
        if (! $medio) {
            throw new \RuntimeException('Elige el medio de pago.');
        }
        self::mover($user, 'COBRO', $monto, ['venta_id' => $ventaId, 'id_med_pag' => $medio, 'operacion' => $operacion,
            'detalle' => 'Pasaje '.$codigo.' - '.$cliente, 'documento' => $codigo]);
    }

    /** El cliente paga lo que quedó debiendo del pasaje (lo del comprobante se cobra en Cuentas por cobrar) */
    public static function cobrarSaldo(User $user, int $ventaId, float $monto, ?int $medio, ?string $operacion = null): void
    {
        DB::transaction(function () use ($user, $ventaId, $monto, $medio, $operacion) {
            $suc = (int) $user->id_empresa_negocio;
            DB::table('agv_ventas')->where('id', $ventaId)->where('id_empresa_negocio', $suc)->lockForUpdate()->first();
            $v = self::venta($suc, $ventaId);
            if (! $v || $v->anulada) {
                throw new \RuntimeException('Esa venta está anulada.');
            }
            $monto = round($monto, 2);
            if ($monto <= 0 || $monto > (float) $v->saldo_pasaje) {
                throw new \RuntimeException('El cliente debe S/ '.number_format((float) $v->saldo_pasaje, 2).' del pasaje.');
            }
            self::cobrarPasaje($user, $ventaId, $v->codigo, (string) $v->clinom, $monto, $medio, $operacion);
            DB::table('agv_ventas')->where('id', $ventaId)->update(['saldo_pasaje' => round((float) $v->saldo_pasaje - $monto, 2), 'updated_at' => now()]);
        });
    }

    /** ¿El movimiento de caja es de un turno que sigue abierto? El de uno cerrado ya se contó y no se toca */
    private static function cajaAbierta(int $movCajaId): bool
    {
        return DB::table('movimientoscaja as m')->join('turnos as t', 't.id_turno', '=', 'm.id_turno')
            ->where('m.mov_caj_id', $movCajaId)->where('t.estado', 'ABIERTO')->exists();
    }

    /** Anula la venta y lo cobrado por el pasaje. Lo de una caja ya cerrada queda como dinero por devolver */
    private static function anularVenta(int $ventaId): void
    {
        DB::table('agv_ventas')->where('id', $ventaId)->update(['estado' => 'ANULADO', 'saldo_pasaje' => 0, 'updated_at' => now()]);
        foreach (DB::table('agv_movimientos')->where('venta_id', $ventaId)->where('tipo', 'COBRO')->where('estado', 'REGISTRADO')->get() as $m) {
            if ($m->mov_caj_id) {
                if (! self::cajaAbierta((int) $m->mov_caj_id)) {
                    continue;
                }
                DB::table('movimientoscaja')->where('mov_caj_id', $m->mov_caj_id)->update(['estado' => 'ANULADO']);
            }
            DB::table('agv_movimientos')->where('id', $m->id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
        }
    }

    /** Se anuló el comprobante: la venta de pasajes se anula con él */
    public static function revertirComprobante(int $cabId): void
    {
        if (! Schema::hasTable('agv_movimientos')) {
            return;
        }
        foreach (DB::table('agv_ventas')->where('IdCpe_cabecera', $cabId)->where('estado', 'VENDIDO')->pluck('id') as $id) {
            self::anularVenta((int) $id);
        }
    }

    /** Anula una venta que no tiene comprobante (en SERVICIO sin cargo); con comprobante se anula desde Ventas */
    public static function anular(int $sucursal, int $ventaId): void
    {
        DB::transaction(function () use ($sucursal, $ventaId) {
            $v = DB::table('agv_ventas')->where('id', $ventaId)->where('id_empresa_negocio', $sucursal)->lockForUpdate()->first();
            if (! $v || $v->estado === 'ANULADO') {
                throw new \RuntimeException('Esa venta no existe o ya está anulada.');
            }
            if ($v->IdCpe_cabecera) {
                throw new \RuntimeException('Tiene comprobante: anúlalo desde Ventas y la venta queda anulada sola.');
            }
            self::anularVenta($ventaId);
        });
    }

    // ------------------------------------------------------------------ consultas

    /** Ventas con su empresa y comprobante */
    private static function consulta(int $sucursal): Builder
    {
        return DB::table('agv_ventas as v')->join('agv_proveedores as p', 'p.id', '=', 'v.proveedor_id')
            ->leftJoin('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'v.IdCpe_cabecera')
            ->where('v.id_empresa_negocio', $sucursal);
    }

    /** Solo las que valen: ni anuladas, ni con su comprobante de baja o anulado con nota de crédito */
    private static function vigentes(int $sucursal): Builder
    {
        return self::consulta($sucursal)->where('v.estado', 'VENDIDO')->whereNull('c.ccabaj')->whereNull('c.anulado_nc');
    }

    private static function estaAnulada(object $v): bool
    {
        return $v->estado === 'ANULADO' || ! empty($v->ccabaj) || ! empty($v->anulado_nc);
    }

    /** La venta con su empresa, pasajeros, comprobante y lo cobrado del pasaje fuera de él */
    public static function venta(int $sucursal, int $ventaId): ?object
    {
        $v = self::consulta($sucursal)->where('v.id', $ventaId)
            ->first(['v.*', 'p.nombre as proveedor', 'p.tipo as proveedor_tipo', 'c.serdoc', 'c.numdoc', 'c.tdocod', 'c.ccabaj', 'c.anulado_nc']);
        if (! $v) {
            return null;
        }
        $v->anulada = self::estaAnulada($v);
        $v->pasajeros = DB::table('agv_pasajeros')->where('venta_id', $v->id)->orderBy('id')->get();
        $v->cobrado_pasaje = round((float) DB::table('agv_movimientos')->where('venta_id', $v->id)->where('tipo', 'COBRO')->where('estado', 'REGISTRADO')->sum('monto'), 2);

        return $v;
    }

    /**
     * Los lugares que más vende, para elegirlos sin escribirlos enteros.
     *
     * @return list<string>
     */
    public static function lugares(int $sucursal): array
    {
        return DB::table('agv_ventas')->where('id_empresa_negocio', $sucursal)->orderByDesc('id')->limit(self::LISTA)->get(['origen', 'destino'])
            ->flatMap(fn ($v) => [mb_strtoupper($v->origen), mb_strtoupper($v->destino)])->countBy()->sortDesc()->keys()->take(30)->all();
    }

    /** Cuántas ventas muestra la lista como máximo */
    public const LISTA = 500;

    /** Ventas de un rango, con su ganancia (las últimas; los totales salen de resumen) */
    public static function ventas(int $sucursal, string $desde, string $hasta, ?string $buscar = null): Collection
    {
        return self::consulta($sucursal)->whereBetween('v.created_at', [$desde.' 00:00:00', $hasta.' 23:59:59'])
            ->when($buscar, fn ($q) => $q->where(fn ($w) => $w->where('v.clinom', 'like', "%{$buscar}%")->orWhere('v.reserva', 'like', "%{$buscar}%")
                ->orWhere('v.codigo', $buscar)->orWhereIn('v.id', DB::table('agv_pasajeros')->where('nombre', 'like', "%{$buscar}%")
                ->orWhere('doc', $buscar)->orWhere('boleto', $buscar)->select('venta_id'))))
            ->orderByDesc('v.id')->limit(self::LISTA)
            ->get(['v.*', 'p.nombre as proveedor', 'p.tipo as proveedor_tipo', 'c.serdoc', 'c.numdoc', 'c.ccabaj', 'c.anulado_nc',
                DB::raw('(SELECT COUNT(*) FROM agv_pasajeros a WHERE a.venta_id = v.id) as pasajeros')])
            ->map(function ($v) {
                $v->anulada = self::estaAnulada($v);
                $v->ganancia = round((float) $v->total_cargos + (float) $v->total_comision, 2);

                return $v;
            });
    }

    /**
     * Totales por empresa de todas las ventas vigentes del rango (los suma la base: no importa cuántas sean).
     *
     * @return Collection<int, object{proveedor: string, ventas: int, pasajeros: int, pasajes: float, cargos: float, comision: float, total: float, ganancia: float}>
     */
    public static function resumen(int $sucursal, string $desde, string $hasta): Collection
    {
        $rango = [$desde.' 00:00:00', $hasta.' 23:59:59'];
        $pasajeros = self::vigentes($sucursal)->whereBetween('v.created_at', $rango)->join('agv_pasajeros as a', 'a.venta_id', '=', 'v.id')
            ->groupBy('v.proveedor_id')->selectRaw('v.proveedor_id, COUNT(*) as n')->pluck('n', 'proveedor_id');

        return self::vigentes($sucursal)->whereBetween('v.created_at', $rango)->groupBy('v.proveedor_id', 'p.nombre')->orderBy('p.nombre')
            ->selectRaw('v.proveedor_id, p.nombre as proveedor, COUNT(*) as ventas, SUM(v.total_pasajes) as pasajes, SUM(v.total_cargos) as cargos,
                SUM(v.total_comision) as comision, SUM(v.total) as total, SUM(v.total_cargos + v.total_comision) as ganancia')->get()
            ->each(function ($e) use ($pasajeros) {
                $e->pasajeros = (int) ($pasajeros[$e->proveedor_id] ?? 0);
            });
    }

    /** Ventas vigentes cuyo pasaje aún no terminan de pagar los clientes */
    public static function saldosClientes(int $sucursal): Collection
    {
        return self::vigentes($sucursal)->where('v.saldo_pasaje', '>', 0)->orderBy('v.id')
            ->get(['v.id', 'v.codigo', 'v.clinom', 'v.telefono', 'v.created_at', 'v.saldo_pasaje']);
    }

    // ------------------------------------------------------------------ pagos a las empresas

    /**
     * Lo que se le debe a cada empresa: el pasaje (tarifa + tasas) menos la comisión, de las ventas vigentes aún no pagadas.
     *
     * @return Collection<int, object{proveedor_id: int, proveedor: string, ventas: int, deuda: float, ultima: int}>
     */
    public static function deudas(int $sucursal): Collection
    {
        return self::vigentes($sucursal)->whereNull('v.pagado_proveedor')
            ->groupBy('v.proveedor_id', 'p.nombre')->orderBy('p.nombre')->havingRaw('SUM(v.total_pasajes - v.total_comision) > 0')
            ->get(['v.proveedor_id', 'p.nombre as proveedor', DB::raw('COUNT(*) as ventas'), DB::raw('ROUND(SUM(v.total_pasajes - v.total_comision), 2) as deuda'),
                DB::raw('MAX(v.id) as ultima')]);
    }

    /**
     * Paga a la empresa sus ventas pendientes hasta una fecha y saca el dinero de la caja o del banco.
     *
     * @param  int  $ultima  la última venta que se vio en pantalla: una hecha mientras tanto no se paga sin saberlo
     * @param  int|null  $medio  vacío = ya se pagó por fuera (solo queda anotado)
     * @return float lo pagado
     */
    public static function pagarProveedor(User $user, int $proveedorId, string $hasta, int $ultima, ?int $medio, ?string $operacion = null): float
    {
        return DB::transaction(function () use ($user, $proveedorId, $hasta, $ultima, $medio, $operacion) {
            $suc = (int) $user->id_empresa_negocio;
            // Se bloquea la empresa: dos personas no pagan lo mismo a la vez
            $proveedor = DB::table('agv_proveedores')->where('id', $proveedorId)->where('id_empresa_negocio', $suc)->lockForUpdate()->first();
            $ventas = $proveedor ? self::vigentes($suc)->where('v.proveedor_id', $proveedorId)->whereNull('v.pagado_proveedor')
                ->where('v.created_at', '<=', $hasta.' 23:59:59')->where('v.id', '<=', $ultima)->lockForUpdate()
                ->get(['v.id', 'v.total_pasajes', 'v.total_comision']) : collect();
            $monto = round($ventas->sum(fn ($v) => (float) $v->total_pasajes - (float) $v->total_comision), 2);
            if ($monto <= 0) {
                throw new \RuntimeException('No hay nada que pagar hasta esa fecha.');
            }
            $pago = self::mover($user, 'PAGO', $monto, ['proveedor_id' => $proveedorId, 'id_med_pag' => $medio, 'operacion' => $operacion,
                'detalle' => 'Pago de pasajes - '.$proveedor->nombre.' ('.$ventas->count().')']);
            DB::table('agv_ventas')->whereIn('id', $ventas->pluck('id'))
                ->update(['pagado_proveedor' => now()->toDateString(), 'pago_id' => $pago, 'updated_at' => now()]);

            return $monto;
        });
    }

    /** Anula un pago a la empresa: sus ventas vuelven a deberse y el efectivo vuelve a la caja (si sigue abierta) */
    public static function anularPago(int $sucursal, int $pagoId): void
    {
        DB::transaction(function () use ($sucursal, $pagoId) {
            $m = DB::table('agv_movimientos')->where('id', $pagoId)->where('id_empresa_negocio', $sucursal)->where('tipo', 'PAGO')->lockForUpdate()->first();
            if (! $m || $m->estado !== 'REGISTRADO') {
                throw new \RuntimeException('Ese pago ya está anulado.');
            }
            if ($m->mov_caj_id) {
                if (! self::cajaAbierta((int) $m->mov_caj_id)) {
                    throw new \RuntimeException('Ese pago salió de una caja ya cerrada.');
                }
                DB::table('movimientoscaja')->where('mov_caj_id', $m->mov_caj_id)->update(['estado' => 'ANULADO']);
            }
            DB::table('agv_movimientos')->where('id', $pagoId)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
            DB::table('agv_ventas')->where('pago_id', $pagoId)->update(['pagado_proveedor' => null, 'pago_id' => null, 'updated_at' => now()]);
        });
    }

    /** Pagos a las empresas en un rango */
    public static function pagos(int $sucursal, string $desde, string $hasta): Collection
    {
        return DB::table('agv_movimientos as m')->join('agv_proveedores as p', 'p.id', '=', 'm.proveedor_id')
            ->leftJoin('medios_pagos as mp', 'mp.id_med_pag', '=', 'm.id_med_pag')
            ->where('m.id_empresa_negocio', $sucursal)->where('m.tipo', 'PAGO')->whereBetween('m.fecha', [$desde, $hasta])->orderByDesc('m.id')
            ->get(['m.*', 'p.nombre as proveedor', 'mp.nom_med_pag']);
    }
}

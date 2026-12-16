<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Límite de crédito por cliente (Contactos › Clientes): hasta cuánto se le puede deber. Con límite, la venta al crédito
 * no pasa si la deuda con esa venta lo supera o si tiene deudas vencidas. El administrador puede venderle igual
 * (la caja le pregunta). Vacío = sin límite (todo sigue como antes); 0 = sin crédito: solo compra al contado.
 */
class Creditos
{
    public static function disponible(): bool
    {
        return Schema::hasColumn('cliente', 'limite_credito');
    }

    /**
     * Lo que debe un cliente a la empresa (todas sus sucursales) y cuánto de eso ya venció.
     *
     * A un trabajador de la empresa no se le vence: se le descuenta de su pago (ver ConsumoTrabajadores).
     *
     * @return array{limite: float, deuda: float, vencido: float, disponible: ?float, trabajador: bool, sin_credito: bool}
     */
    public static function estado(string $ruc, string $clinum): array
    {
        $guardado = self::disponible() ? DB::table('cliente')->where('rucemp', $ruc)->where('clinum', $clinum)->value('limite_credito') : null;
        $limite = (float) $guardado;
        $sinCredito = $guardado !== null && $limite <= 0;
        $r = DB::table('cuentas_cobrar as cc')->join('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'cc.IdCpe_cabecera')
            ->where('c.IdEmpresa', $ruc)->where('c.ccandi', $clinum)->whereIn('cc.estado_cob', ['PENDIENTE', 'PARCIAL'])->where('cc.saldo', '>', 0)
            ->selectRaw('COALESCE(SUM(cc.saldo), 0) as deuda, COALESCE(SUM(CASE WHEN cc.fec_ven < ? THEN cc.saldo ELSE 0 END), 0) as vencido', [now()->toDateString()])
            ->first();
        $deuda = round((float) $r->deuda, 2);

        $trabajador = ConsumoTrabajadores::esTrabajador($ruc, $clinum);

        return ['limite' => $limite, 'deuda' => $deuda, 'vencido' => $trabajador ? 0.0 : round((float) $r->vencido, 2), 'trabajador' => $trabajador, 'sin_credito' => $sinCredito,
            'disponible' => $limite > 0 ? round(max(0, $limite - $deuda), 2) : null];
    }

    /**
     * Antes de una venta al crédito: si el cliente tiene límite y se pasa, o tiene deudas vencidas, no se vende
     * (salvo que el administrador lo confirme).
     *
     * @throws CreditoExcedido
     */
    public static function revisar(User $user, string $clinum, float $total, bool $forzar = false): void
    {
        if (! self::disponible() || $clinum === '' || $clinum === '00000000') {
            return;
        }
        $e = self::estado((string) $user->IdEmpresa, $clinum);
        if ($e['limite'] <= 0 && ! $e['sin_credito']) {
            return;
        }
        $problema = match (true) {
            $e['sin_credito'] => 'está marcado SIN CRÉDITO',
            $e['vencido'] > 0 => 'tiene S/ '.number_format($e['vencido'], 2).' vencido',
            $e['deuda'] + $total > $e['limite'] + 0.009 => 'con esta venta debería S/ '.number_format($e['deuda'] + $total, 2).' y su límite es S/ '.number_format($e['limite'], 2),
            default => null,
        };
        if ($problema && ! ($forzar && $user->esAdmin())) {
            throw new CreditoExcedido('No se le puede vender al crédito: '.$problema.'.'
                .($user->esAdmin() ? '' : ($e['sin_credito'] ? ' Cóbrale al contado o que lo autorice el administrador.' : ' Que lo autorice el administrador o que pague primero.')));
        }
    }
}

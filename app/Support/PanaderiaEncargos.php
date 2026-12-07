<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Encargos de pastelería (tortas, bocaditos): el cliente deja un adelanto y recoge en una fecha. Se emite la venta
 * al crédito con el adelanto como primer abono (igual que un separado); el saldo se cobra con Cuentas por cobrar,
 * así entra a la caja y a SUNAT como cualquier venta.
 */
class PanaderiaEncargos
{
    public const ESTADOS = ['PENDIENTE' => 'Pendiente', 'LISTO' => 'Listo', 'ENTREGADO' => 'Entregado', 'ANULADO' => 'Anulado'];

    /**
     * @param  array{tdocod: string, clinum: string, clinom: string, telefono: ?string, IdProducto: int, cantidad: float, precio: float, detalle: ?string, fecha_entrega: string, hora: ?string, adelanto: float, id_med_pag: int}  $d
     */
    public static function crear(User $user, array $d): int
    {
        $doc = preg_replace('/\D/', '', $d['clinum']);
        if (! in_array(strlen($doc), [8, 11], true) || $doc === '00000000') {
            throw new \RuntimeException('Pon el DNI o RUC del cliente (así queda a su nombre).');
        }
        if ($d['fecha_entrega'] < now()->toDateString()) {
            throw new \RuntimeException('La fecha de entrega ya pasó.');
        }
        $total = round((float) $d['cantidad'] * (float) $d['precio'], 2);
        $adelanto = round((float) $d['adelanto'], 2);
        if ($adelanto > $total) {
            throw new \RuntimeException('El adelanto pasa el total.');
        }

        return DB::transaction(function () use ($user, $d, $doc, $total, $adelanto) {
            $venta = [
                'tdocod' => $d['tdocod'], 'fecEmi' => now()->toDateString(), 'tdicod' => strlen($doc) === 11 ? '6' : '1', 'clinum' => $doc,
                'clinom' => mb_strtoupper(trim($d['clinom'])), 'clidir' => '-',
                'items' => [['id' => (int) $d['IdProducto'], 'cantidad' => (float) $d['cantidad'], 'precio' => (float) $d['precio']]],
                'observaciones' => mb_substr('ENCARGO · ENTREGA '.date('d/m/Y', strtotime($d['fecha_entrega'])).(! empty($d['hora']) ? ' '.$d['hora'] : ''), 0, 100),
            ];
            // Si paga todo de una vez es una venta al contado; si no, al crédito con el adelanto como primer abono
            $venta += $adelanto >= $total
                ? ['estadopago' => PanaderiaReparto::contado($user), 'id_med_pag' => [(int) $d['id_med_pag']], 'mon_med_pag' => [$total], 'paga' => $total]
                : ['partes' => true, 'a_cuenta' => $adelanto, 'a_cuenta_medio' => (int) $d['id_med_pag'], 'fecVen' => $d['fecha_entrega']];
            $cpe = VentaDirecta::registrar($user, $venta, 'PV');
            $numero = (int) DB::table('pan_encargos')->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->max('numero') + 1;

            return DB::table('pan_encargos')->insertGetId([
                'numero' => $numero, 'IdCpe_cabecera' => $cpe, 'clinum' => $doc, 'clinom' => mb_strtoupper(trim($d['clinom'])),
                'telefono' => preg_replace('/\D/', '', (string) ($d['telefono'] ?? '')) ?: null, 'IdProducto' => $d['IdProducto'],
                'cantidad' => $d['cantidad'], 'precio' => $d['precio'], 'total' => $total, 'detalle' => $d['detalle'] ?? null,
                'fecha_entrega' => $d['fecha_entrega'], 'hora' => $d['hora'] ?? null, 'estado' => 'PENDIENTE', 'IdUsuario' => $user->IdUsuario,
                'id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * Encargos con lo pagado y el saldo (de su cuenta por cobrar). Si se anuló la venta, el encargo queda anulado.
     *
     * @return Collection<int, object>
     */
    public static function lista(int $sucursal, string $filtro = 'pendientes', ?string $desde = null, ?string $hasta = null): Collection
    {
        return DB::table('pan_encargos as e')->join('productos as p', 'p.IdProducto', '=', 'e.IdProducto')
            ->leftJoin('cpe_cabecera as c', 'c.IdCpe_cabecera', '=', 'e.IdCpe_cabecera')
            ->leftJoin('cuentas_cobrar as cc', 'cc.IdCpe_cabecera', '=', 'e.IdCpe_cabecera')
            ->where('e.id_empresa_negocio', $sucursal)
            ->when($filtro === 'pendientes', fn ($q) => $q->whereIn('e.estado', ['PENDIENTE', 'LISTO']))
            ->when($filtro === 'entregados', fn ($q) => $q->where('e.estado', 'ENTREGADO'))
            ->when($desde, fn ($q) => $q->where('e.fecha_entrega', '>=', $desde))
            ->when($hasta, fn ($q) => $q->where('e.fecha_entrega', '<=', $hasta))
            ->orderBy('e.fecha_entrega')->orderBy('e.hora')->limit(300)
            ->get(['e.*', 'p.pronom', 'c.tdocod', 'c.serdoc', 'c.numdoc', 'c.ccabaj', 'cc.cue_cob_id', 'cc.saldo'])
            ->map(function ($e) {
                $e->situacion = $e->ccabaj ? 'ANULADO' : $e->estado;
                $e->saldo = $e->cue_cob_id ? max((float) $e->saldo, 0) : 0.0;
                $e->pagado = round((float) $e->total - $e->saldo, 2);
                $e->comprobante = $e->serdoc ? $e->serdoc.'-'.$e->numdoc : null;

                return $e;
            })
            ->when($filtro === 'pendientes', fn ($c) => $c->where('situacion', '!=', 'ANULADO')->values());
    }

    /** Cobra el saldo (o parte) con el cobro de Cuentas por cobrar: en efectivo entra a la caja */
    public static function cobrar(User $user, int $id, float $monto, int $medio): void
    {
        $e = self::lista((int) $user->id_empresa_negocio, 'todos')->firstWhere('id', $id);
        if (! $e || ! $e->cue_cob_id || $e->saldo <= 0) {
            throw new \RuntimeException('Ese encargo no tiene saldo.');
        }
        Cuentas::registrarPago($user, 'cobrar', (int) $e->cue_cob_id, ['fecha' => now()->toDateString(), 'medios' => [['id' => $medio, 'monto' => $monto]],
            'comentario' => 'ENCARGO N° '.$e->numero]);
    }

    public static function cambiarEstado(User $user, int $id, string $estado, bool $aunqueDebe = false): void
    {
        $e = self::lista((int) $user->id_empresa_negocio, 'todos')->firstWhere('id', $id);
        if (! $e || $e->situacion === 'ANULADO') {
            throw new \RuntimeException('Ese encargo no existe o se anuló.');
        }
        if ($estado === 'ENTREGADO' && $e->saldo > 0.009 && ! $aunqueDebe) {
            throw new \RuntimeException('Falta cobrar S/ '.number_format($e->saldo, 2).'. Cóbralo antes de entregar.');
        }
        DB::table('pan_encargos')->where('id', $id)->update(['estado' => $estado, 'entregado_at' => $estado === 'ENTREGADO' ? now() : null, 'updated_at' => now()]);
    }

    /** Mensaje de WhatsApp: su encargo está listo y cuánto falta pagar */
    public static function mensaje(object $e, string $negocio): string
    {
        $nombre = mb_convert_case(strtok(trim($e->clinom), ' ') ?: '', MB_CASE_TITLE);

        return 'Hola'.($nombre ? " {$nombre}" : '').' 👋, te escribimos de '.$negocio.".\n\nTu encargo N° {$e->numero} ({$e->pronom}) ya está listo 🎂."
            .($e->saldo > 0.009 ? "\nFalta pagar S/ ".number_format($e->saldo, 2).'.' : "\nYa está pagado.")."\n\n¡Te esperamos!";
    }
}

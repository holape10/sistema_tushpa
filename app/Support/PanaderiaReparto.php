<?php

namespace App\Support;

use App\Models\Producto;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reparto a bodegas: el pan sale del almacén al cargarlo; al volver se liquida (lo devuelto bueno regresa al stock, lo
 * malogrado queda como merma) y se cobra lo vendido. Lo que la bodega no pagó queda en su saldo, hasta que pague.
 * El precio que se le dio a cada bodega se recuerda para la próxima vez.
 */
class PanaderiaReparto
{
    public const ESTADOS = ['RUTA' => 'En ruta', 'LIQUIDADO' => 'Liquidado', 'ANULADO' => 'Anulado'];

    /**
     * Precio para la bodega: el último que se le dio, si no el de venta.
     *
     * @param  iterable<int>  $ids
     * @return array<int, float>
     */
    public static function precios(int $clicod, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($i) => (int) $i)->all();
        $propios = DB::table('pan_precios_cliente')->where('clicod', $clicod)->whereIn('IdProducto', $ids)->pluck('precio', 'IdProducto');
        $venta = DB::table('productos')->whereIn('IdProducto', $ids)->pluck('propun', 'IdProducto');

        return collect($ids)->mapWithKeys(fn ($i) => [$i => (float) ($propios[$i] ?? $venta[$i] ?? 0)])->all();
    }

    /**
     * Carga el pan para una bodega: sale del almacén.
     *
     * @param  array{fecha: string, turno: string, clicod: int, repartidor: ?string, observacion: ?string, lineas: array<int, array{IdProducto: int, llevado: float, precio: float}>}  $d
     */
    public static function salida(User $user, array $d): int
    {
        $sucursal = (int) $user->id_empresa_negocio;

        return DB::transaction(function () use ($user, $d, $sucursal) {
            $almacen = Kardex::almacenPredeterminado($sucursal);
            if (! $almacen) {
                throw new \RuntimeException('La sucursal no tiene almacén.');
            }
            $cliente = DB::table('cliente')->where('clicod', $d['clicod'])->value('clinom');
            $lineas = collect($d['lineas'])->filter(fn ($l) => (float) $l['llevado'] > 0)->values();
            if ($lineas->isEmpty()) {
                throw new \RuntimeException('Escribe cuántos panes lleva.');
            }
            $id = DB::table('pan_repartos')->insertGetId([
                'fecha' => $d['fecha'], 'turno' => $d['turno'], 'clicod' => $d['clicod'], 'repartidor' => $d['repartidor'] ?? null,
                'observacion' => $d['observacion'] ?? null, 'estado' => 'RUTA', 'llevado' => $lineas->sum('llevado'),
                'importe' => round($lineas->sum(fn ($l) => $l['llevado'] * $l['precio']), 2), 'id_almacen' => $almacen->id_almacen,
                'IdUsuario' => $user->IdUsuario, 'id_empresa_negocio' => $sucursal, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $descripcion = mb_substr('REPARTO #'.$id.' '.$cliente, 0, 100);
            foreach ($lineas as $l) {
                $producto = Producto::where('id_empresa_negocio', $sucursal)->findOrFail($l['IdProducto']);
                DB::table('pan_reparto_detalle')->insert(['reparto_id' => $id, 'IdProducto' => $producto->IdProducto, 'llevado' => $l['llevado'],
                    'precio' => $l['precio'], 'importe' => round($l['llevado'] * $l['precio'], 2)]);
                Kardex::registrar($producto->IdProducto, $almacen->id_almacen, (float) $l['llevado'], 'E', [
                    'cod_tip_ope' => '99', 'descripcion' => $descripcion, 'costo' => $producto->costo, 'precio' => $l['precio'], 'fecha_mov' => $d['fecha'],
                ]);
                DB::table('pan_precios_cliente')->updateOrInsert(['clicod' => $d['clicod'], 'IdProducto' => $producto->IdProducto],
                    ['precio' => $l['precio'], 'id_empresa_negocio' => $sucursal]);
            }

            return $id;
        });
    }

    /**
     * Al volver: lo devuelto bueno regresa al stock, lo malogrado sale como merma y se cobra lo que se pueda.
     *
     * @param  array<int, array{devuelto: float, malogrado: float}>  $lineas  por id de detalle
     */
    public static function liquidar(User $user, int $id, array $lineas, float $cobrado, ?int $medio): void
    {
        DB::transaction(function () use ($user, $id, $lineas, $cobrado, $medio) {
            $r = self::bloquear($user, $id);
            if ($r->estado !== 'RUTA') {
                throw new \RuntimeException('Ese reparto ya fue liquidado.');
            }
            $importe = 0.0;
            foreach (DB::table('pan_reparto_detalle')->where('reparto_id', $id)->get() as $det) {
                $devuelto = round((float) ($lineas[$det->id]['devuelto'] ?? 0), 2);
                $malogrado = round((float) ($lineas[$det->id]['malogrado'] ?? 0), 2);
                if ($devuelto < 0 || $malogrado < 0 || $devuelto + $malogrado > (float) $det->llevado + 0.001) {
                    throw new \RuntimeException('Lo devuelto no puede pasar lo que se llevó.');
                }
                $vuelve = $devuelto + $malogrado;
                if ($vuelve > 0) {
                    Kardex::registrar((int) $det->IdProducto, (int) $r->id_almacen, $vuelve, 'I', [
                        'cod_tip_ope' => '99', 'descripcion' => 'DEVOLUCIÓN REPARTO #'.$id, 'precio' => (float) $det->precio,
                    ]);
                }
                $merma = $malogrado > 0 ? Mermas::registrar($user, Producto::findOrFail($det->IdProducto), [
                    'cantidad' => $malogrado, 'umecod' => DB::table('productos')->where('IdProducto', $det->IdProducto)->value('umecod') ?: 'NIU',
                    'motivo' => 'DEVOLUCION', 'observacion' => 'REPARTO #'.$id,
                ]) : null;
                $linea = round(((float) $det->llevado - $vuelve) * (float) $det->precio, 2);
                $importe += $linea;
                DB::table('pan_reparto_detalle')->where('id', $det->id)->update(['devuelto' => $devuelto, 'malogrado' => $malogrado, 'importe' => $linea, 'merma_id' => $merma]);
            }
            DB::table('pan_repartos')->where('id', $id)->update(['estado' => 'LIQUIDADO', 'importe' => round($importe, 2), 'liquidado_at' => now(), 'updated_at' => now()]);
            if ($cobrado > 0) {
                self::cobrar($user, (int) $r->clicod, $cobrado, (int) $medio, $id);
            }
        });
    }

    /** Anula el reparto: todo el pan vuelve al almacén como si no hubiera salido (las mermas de lo malogrado se anulan) */
    public static function anular(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $r = self::bloquear($user, $id);
            if ($r->estado === 'ANULADO') {
                throw new \RuntimeException('Ese reparto ya fue anulado.');
            }
            foreach (DB::table('pan_reparto_detalle')->where('reparto_id', $id)->get() as $det) {
                if ($det->merma_id) {
                    Mermas::anular((int) $det->merma_id, (int) $user->id_empresa_negocio);
                }
                $falta = $r->estado === 'RUTA' ? (float) $det->llevado : (float) $det->llevado - (float) $det->devuelto - (float) $det->malogrado;
                if ($falta > 0) {
                    Kardex::registrar((int) $det->IdProducto, (int) $r->id_almacen, $falta, 'I', [
                        'cod_tip_ope' => '99', 'descripcion' => 'ANULA REPARTO #'.$id, 'precio' => (float) $det->precio,
                    ]);
                }
            }
            DB::table('pan_repartos')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
        });
    }

    /** Cobro a la bodega. En efectivo entra a la caja del turno abierto */
    public static function cobrar(User $user, int $clicod, float $monto, int $medio, ?int $repartoId = null, ?string $nota = null): int
    {
        return DB::transaction(function () use ($user, $clicod, $monto, $medio, $repartoId, $nota) {
            $nombreMedio = DB::table('medios_pagos')->where('id_med_pag', $medio)->where('id_empresa_negocio', $user->id_empresa_negocio)->value('nom_med_pag');
            if ($nombreMedio === null) {
                throw new \RuntimeException('Elige cómo pagó.');
            }
            $movCaja = null;
            if (mb_strtoupper(trim($nombreMedio)) === 'EFECTIVO') {
                $turno = Turno::abiertoDe($user);
                if (! $turno) {
                    throw new \RuntimeException('Para cobrar en efectivo abre tu turno de caja.');
                }
                $cliente = DB::table('cliente')->where('clicod', $clicod)->value('clinom');
                $movCaja = DB::table('movimientoscaja')->insertGetId([
                    'tip_caj_id' => '007', 'importe' => round($monto, 2), 'estado' => 'ACTIVO', 'mov_com' => mb_substr('Cobro reparto - '.$cliente, 0, 255),
                    'mov_num_doc' => $repartoId ? 'REPARTO '.$repartoId : null, 'mov_fecha' => now()->toDateString(), 'registro' => now()->format('Y-m-d H:i:s'),
                    'IdEmpresa' => $user->IdEmpresa, 'id_empresa_negocio' => $user->id_empresa_negocio, 'id_turno' => $turno->id_turno, 'IdUsuario' => $user->IdUsuario,
                ]);
            }

            return DB::table('pan_cobros')->insertGetId([
                'clicod' => $clicod, 'fecha' => now()->toDateString(), 'monto' => round($monto, 2), 'id_med_pag' => $medio, 'mov_caj_id' => $movCaja,
                'reparto_id' => $repartoId, 'nota' => $nota, 'estado' => 'ACTIVO', 'IdUsuario' => $user->IdUsuario,
                'id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** Anula un cobro; si entró a la caja de un turno que sigue abierto, esa entrada también se anula */
    public static function anularCobro(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $c = DB::table('pan_cobros')->where('id', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
            if (! $c || $c->estado !== 'ACTIVO') {
                throw new \RuntimeException('Ese cobro ya fue anulado.');
            }
            if ($c->mov_caj_id) {
                $mov = DB::table('movimientoscaja')->where('mov_caj_id', $c->mov_caj_id)->first();
                if ($mov && DB::table('turnos')->where('id_turno', $mov->id_turno)->value('estado') !== 'ABIERTO') {
                    throw new \RuntimeException('Ese cobro es de una caja ya cerrada.');
                }
                DB::table('movimientoscaja')->where('mov_caj_id', $c->mov_caj_id)->update(['estado' => 'ANULADO']);
            }
            DB::table('pan_cobros')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => now()]);
        });
    }

    /**
     * Saldo de cada bodega: lo vendido en repartos liquidados menos lo cobrado (lo que está en ruta aún no se debe).
     *
     * @return Collection<int, object>
     */
    public static function saldos(int $sucursal): Collection
    {
        $vendido = DB::table('pan_repartos')->where('id_empresa_negocio', $sucursal)->where('estado', 'LIQUIDADO')
            ->when(Schema::hasColumn('pan_repartos', 'cpe_id'), fn ($q) => $q->whereNull('cpe_id'))
            ->groupBy('clicod')->selectRaw('clicod, SUM(importe) as total, MAX(fecha) as ultimo')->get()->keyBy('clicod');
        $cobrado = DB::table('pan_cobros')->where('id_empresa_negocio', $sucursal)->where('estado', 'ACTIVO')
            ->groupBy('clicod')->selectRaw('clicod, SUM(monto) as total')->pluck('total', 'clicod');
        $ruta = DB::table('pan_repartos')->where('id_empresa_negocio', $sucursal)->where('estado', 'RUTA')
            ->groupBy('clicod')->selectRaw('clicod, COUNT(*) as n')->pluck('n', 'clicod');
        $ids = $vendido->keys()->merge($cobrado->keys())->merge($ruta->keys())->unique();

        return DB::table('cliente')->whereIn('clicod', $ids)->orderBy('clinom')->get(['clicod', 'clinom', 'clinum', 'telefono'])
            ->map(function ($c) use ($vendido, $cobrado, $ruta) {
                $c->vendido = (float) ($vendido[$c->clicod]->total ?? 0);
                $c->cobrado = (float) ($cobrado[$c->clicod] ?? 0);
                $c->saldo = round($c->vendido - $c->cobrado, 2);
                $c->ultimo = $vendido[$c->clicod]->ultimo ?? null;
                $c->en_ruta = (int) ($ruta[$c->clicod] ?? 0);

                return $c;
            })->sortByDesc('saldo')->values();
    }

    /**
     * Pan que salió a reparto en esas fechas y no volvió (en ruta cuenta todo lo llevado), con su importe.
     * El que se pasó a boleta o factura no entra: ya cuenta como venta de caja.
     *
     * @return array<int, array{cantidad: float, importe: float}>
     */
    public static function repartido(int $sucursal, string $desde, string $hasta): array
    {
        return DB::table('pan_reparto_detalle as d')->join('pan_repartos as r', 'r.id', '=', 'd.reparto_id')
            ->where('r.id_empresa_negocio', $sucursal)->whereBetween('r.fecha', [$desde, $hasta])->where('r.estado', '!=', 'ANULADO')
            ->when(Schema::hasColumn('pan_repartos', 'cpe_id'), fn ($q) => $q->whereNull('r.cpe_id'))
            ->groupBy('d.IdProducto')->selectRaw('d.IdProducto, SUM(d.llevado - d.devuelto - d.malogrado) as n, SUM(d.importe) as importe')->get()
            ->mapWithKeys(fn ($f) => [(int) $f->IdProducto => ['cantidad' => (float) $f->n, 'importe' => (float) $f->importe]])->all();
    }

    /**
     * Boleta o factura de un reparto ya liquidado: pasa a ser una venta normal (al contado entra a la caja; al crédito
     * se cobra en Cuentas por cobrar) y sale del saldo de la bodega. El pan vuelve un momento al almacén para que la
     * venta lo saque (si no, saldría dos veces).
     *
     * @param  array{tdocod: string, clinum: string, clinom: string, clidir: ?string, forma: string, id_med_pag: ?int, fecVen: ?string}  $d
     */
    public static function comprobante(User $user, int $id, array $d): int
    {
        return DB::transaction(function () use ($user, $id, $d) {
            $r = self::bloquear($user, $id);
            if ($r->estado !== 'LIQUIDADO') {
                throw new \RuntimeException('Primero liquida el reparto.');
            }
            if ($r->cpe_id) {
                throw new \RuntimeException('Ese reparto ya tiene su comprobante.');
            }
            if (DB::table('pan_cobros')->where('reparto_id', $id)->where('estado', 'ACTIVO')->exists()) {
                throw new \RuntimeException('Este reparto ya tiene cobros: anúlalos o cobra todo con la nota.');
            }
            $lineas = DB::table('pan_reparto_detalle')->where('reparto_id', $id)->get()
                ->map(fn ($l) => ['id' => (int) $l->IdProducto, 'cantidad' => round((float) $l->llevado - (float) $l->devuelto - (float) $l->malogrado, 2), 'precio' => (float) $l->precio])
                ->filter(fn ($l) => $l['cantidad'] > 0)->values();
            if ($lineas->isEmpty()) {
                throw new \RuntimeException('La bodega no se quedó con nada.');
            }
            foreach ($lineas as $l) {
                Kardex::registrar($l['id'], (int) $r->id_almacen, $l['cantidad'], 'I', ['cod_tip_ope' => '99', 'descripcion' => 'REPARTO #'.$id.' PASA A VENTA', 'precio' => $l['precio']]);
            }
            $doc = preg_replace('/\D/', '', $d['clinum']);
            $total = round($lineas->sum(fn ($l) => $l['cantidad'] * $l['precio']), 2);
            $datos = [
                'tdocod' => $d['tdocod'], 'fecEmi' => now()->toDateString(), 'tdicod' => strlen($doc) === 11 ? '6' : '1', 'clinum' => $doc ?: '00000000',
                'clinom' => mb_strtoupper(trim($d['clinom'])), 'clidir' => trim((string) ($d['clidir'] ?? '')) ?: '-', 'items' => $lineas->all(),
                'observaciones' => 'REPARTO N° '.$id,
            ];
            $datos += $d['forma'] === 'CREDITO'
                ? ['partes' => true, 'fecVen' => ($d['fecVen'] ?? null) ?: now()->addDays(7)->toDateString(), 'a_cuenta' => 0]
                : ['estadopago' => self::contado($user), 'id_med_pag' => [(int) $d['id_med_pag']], 'mon_med_pag' => [$total], 'paga' => $total];
            $cpe = VentaDirecta::registrar($user, $datos, 'PV');
            DB::table('pan_repartos')->where('id', $id)->update(['cpe_id' => $cpe, 'updated_at' => now()]);
            // La bodega queda con su documento para la próxima vez
            if ($doc && ! DB::table('cliente')->where('clicod', $r->clicod)->value('clinum')) {
                DB::table('cliente')->where('clicod', $r->clicod)->update(['clinum' => $doc, 'tdicod' => strlen($doc) === 11 ? '6' : '1']);
            }

            return $cpe;
        });
    }

    /**
     * Pedido fijo de una bodega: qué lleva, en qué turno y qué días de la semana.
     *
     * @param  array{clicod: int, turno: string, dias: array<int, int>, repartidor: ?string, lineas: array<int, array{IdProducto: int, cantidad: float}>}  $d
     */
    public static function guardarFijo(User $user, array $d, ?int $id = null): int
    {
        return DB::transaction(function () use ($user, $d, $id) {
            $dias = implode('', array_map(fn ($n) => in_array($n, $d['dias'], false) ? '1' : '0', range(1, 7)));
            $datos = ['clicod' => $d['clicod'], 'turno' => $d['turno'], 'dias' => $dias, 'repartidor' => $d['repartidor'] ?? null, 'activo' => true, 'updated_at' => now()];
            if ($id) {
                DB::table('pan_fijos')->where('id', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->update($datos);
                DB::table('pan_fijos_detalle')->where('fijo_id', $id)->delete();
            } else {
                $id = DB::table('pan_fijos')->insertGetId($datos + ['id_empresa_negocio' => $user->id_empresa_negocio, 'created_at' => now()]);
            }
            foreach ($d['lineas'] as $l) {
                if ((float) $l['cantidad'] > 0) {
                    DB::table('pan_fijos_detalle')->insert(['fijo_id' => $id, 'IdProducto' => $l['IdProducto'], 'cantidad' => $l['cantidad']]);
                }
            }

            return $id;
        });
    }

    /**
     * Carga los repartos de los pedidos fijos de ese día (los que aún no se cargaron), con el precio de cada bodega.
     *
     * @return int cuántos repartos se cargaron
     */
    public static function cargarFijos(User $user, string $fecha, ?string $turno = null): int
    {
        $dia = Carbon::parse($fecha)->dayOfWeekIso;
        $fijos = DB::table('pan_fijos')->where('id_empresa_negocio', $user->id_empresa_negocio)->where('activo', true)
            ->when($turno, fn ($q) => $q->where('turno', $turno))->get()->filter(fn ($f) => ($f->dias[$dia - 1] ?? '0') === '1');
        $cargados = 0;
        foreach ($fijos as $f) {
            if (DB::table('pan_repartos')->where('fijo_id', $f->id)->where('fecha', $fecha)->where('estado', '!=', 'ANULADO')->exists()) {
                continue;
            }
            $detalle = DB::table('pan_fijos_detalle')->where('fijo_id', $f->id)->get();
            if ($detalle->isEmpty()) {
                continue;
            }
            $precios = self::precios((int) $f->clicod, $detalle->pluck('IdProducto'));
            $id = self::salida($user, ['fecha' => $fecha, 'turno' => $f->turno, 'clicod' => (int) $f->clicod, 'repartidor' => $f->repartidor, 'observacion' => 'PEDIDO FIJO',
                'lineas' => $detalle->map(fn ($l) => ['IdProducto' => (int) $l->IdProducto, 'llevado' => (float) $l->cantidad, 'precio' => $precios[(int) $l->IdProducto] ?? 0])->all()]);
            DB::table('pan_repartos')->where('id', $id)->update(['fijo_id' => $f->id]);
            $cargados++;
        }

        return $cargados;
    }

    /** Forma de pago al contado de la sucursal */
    public static function contado(User $user): int
    {
        return (int) DB::table('credito_dias')->where('id_empresa_negocio', $user->id_empresa_negocio)->where('cre_dia_tip', 'CONTADO')->value('cre_dia_id');
    }

    private static function bloquear(User $user, int $id): object
    {
        $r = DB::table('pan_repartos')->where('id', $id)->where('id_empresa_negocio', $user->id_empresa_negocio)->lockForUpdate()->first();
        if (! $r) {
            throw new \RuntimeException('No existe ese reparto.');
        }

        return $r;
    }
}

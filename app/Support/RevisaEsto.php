<?php

namespace App\Support;

use App\Http\Controllers\TurnoController;
use App\Models\Turno;
use App\Support\Sedes\Envio;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Revisa esto": lo raro de un día, junto y por persona. Las alertas al momento avisan cada hecho suelto; aquí se ve lo
 * que se repite y lo que una persona hace mucho más que las demás. Nunca acusa: señala qué mirar, con sus números.
 * Solo lee (salvo anotarPrecuenta). Los administradores no se comparan: son los que reciben el aviso.
 */
class RevisaEsto
{
    /** Cuánto tiene que bajar una cuenta después de la precuenta para avisar */
    private const PRECUENTA_DESDE = 5.0;

    /** Faltante de caja que cuenta, y cuántos en la semana del mismo cajero */
    private const CAJA_DESDE = 5.0;

    private const CAJA_VECES = 2;

    /** Descuentos y cortesías de una persona en la semana */
    private const REGALOS_DESDE = 50.0;

    /** Faltante de un conteo: valor y % de lo que se debió gastar */
    private const CONTEO_DESDE = 20.0;

    /** Cuántas veces más que los demás es "mucho más" */
    private const VECES_MAS = 3;

    /** acciones de la bitácora => [mínimo en la semana, ícono, cómo se dice] */
    private const REPETIDO = [
        'anular' => [['venta.anular', 'venta.baja'], 3, '🚫', 'anuló :n ventas'],
        'quitar' => [['comanda.quitar'], 4, '❌', 'quitó platos ya pedidos a cocina :n veces'],
        'precio' => [['venta.precio'], 4, '🏷️', 'cobró más barato que la lista :n veces'],
        'caja' => [['caja.movimiento_anular'], 3, '💵', 'anuló :n movimientos de caja'],
    ];

    /**
     * Guarda cuánto decía la precuenta que se imprimió o se mostró. Nunca hace fallar la impresión.
     */
    public static function anotarPrecuenta(int $pedId, int $sucursal, float $total): void
    {
        try {
            if ($total > 0 && Schema::hasTable('precuentas')) {
                DB::table('precuentas')->insert(['ped_id' => $pedId, 'id_empresa_negocio' => $sucursal, 'IdUsuario' => Auth::id(),
                    'total' => round($total, 2), 'creado' => now()]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Lo que conviene revisar de ese día (o de esa noche, en los negocios que atienden de madrugada).
     *
     * @return list<array{icono: string, titulo: string, detalle: string}>
     */
    public static function de(int $sucursal, Carbon $fecha): array
    {
        $corte = PanelDueno::corte($sucursal);
        $inicio = $fecha->copy()->startOfDay()->addHours($corte);
        $fin = $inicio->copy()->addDay()->subSecond();
        $semana = $inicio->copy()->subDays(6);

        return [
            ...self::precuentas($sucursal, $inicio, $fin),
            ...self::caja($sucursal, $semana, $inicio, $fin),
            ...self::repetido($sucursal, $semana, $inicio, $fin),
            ...self::regalos($sucursal, $semana, $inicio, $fin),
            ...self::conteos($sucursal, $fecha),
            ...self::envios($sucursal, $inicio, $fin),
        ];
    }

    /** El mensaje de Telegram; null si no hubo nada raro (entonces no se manda) */
    public static function mensaje(int $sucursal, Carbon $fecha): ?string
    {
        $cosas = self::de($sucursal, $fecha);
        if (! $cosas) {
            return null;
        }
        $nombre = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('nombre_comercial');
        $lineas = ["🔎 Revisa esto · {$nombre} · ".$fecha->format('d/m')];
        foreach (array_slice($cosas, 0, 8) as $i => $c) {
            array_push($lineas, '', ($i + 1).'. '.$c['icono'].' '.$c['titulo'], $c['detalle']);
        }
        if (count($cosas) > 8) {
            array_push($lineas, '', 'Y '.(count($cosas) - 8).' más en el Panel del dueño › Revisa esto.');
        }
        array_push($lineas, '', 'Puede tener explicación: pregunta antes de sacar conclusiones.');

        return implode("\n", $lineas);
    }

    /**
     * Encola el aviso de cada sucursal (de día o de noche) para los administradores que lo prendieron. Devuelve cuántas
     * sucursales tuvieron algo.
     */
    public static function avisar(Carbon $fecha, bool $noche): int
    {
        if (! AvisosTelegram::disponible() || ! Schema::hasColumn('users', 'telegram_revisa')) {
            return 0;
        }
        $avisos = 0;
        $empresas = DB::table('users')->where('telegram_revisa', true)->whereNotNull('telegram_chat_id')->distinct()->pluck('IdEmpresa');
        $sucursales = DB::table('empresa_negocios')->whereIn('IdEmpresa', $empresas)->where('atiende_de_noche', $noche)
            ->where(fn ($q) => $q->whereNull('estado')->orWhere('estado', 'Activo'))->get(['id_empresa_negocio', 'IdEmpresa']);
        foreach ($sucursales as $s) {
            if ($texto = self::mensaje((int) $s->id_empresa_negocio, $fecha)) {
                AvisosTelegram::aEmpresas([(string) $s->IdEmpresa], 'telegram_revisa', $texto);
                $avisos++;
            }
        }
        AvisosTelegram::enviar();

        return $avisos;
    }

    /** Cuentas que bajaron después de imprimir la precuenta, o que nunca se cobraron */
    private static function precuentas(int $sucursal, Carbon $inicio, Carbon $fin): array
    {
        if (! Schema::hasTable('precuentas')) {
            return [];
        }
        $grupos = DB::table('precuentas as pc')->leftJoin('users as u', 'u.IdUsuario', '=', 'pc.IdUsuario')
            ->where('pc.id_empresa_negocio', $sucursal)->whereBetween('pc.creado', [$inicio, $fin])->orderBy('pc.id')
            ->get(['pc.ped_id', 'pc.total', 'pc.creado', 'u.apeusu'])->groupBy('ped_id');
        if ($grupos->isEmpty()) {
            return [];
        }
        // "Unido": su cuenta pasó a otra mesa, no bajó
        $pedidos = DB::table('pedidos as p')->leftJoin('mesas as m', 'm.mes_id', '=', 'p.mes_id')->whereIn('p.ped_id', $grupos->keys())
            ->where('p.ped_est', '!=', 'Unido')->get(['p.ped_id', 'p.ped_est', 'p.ped_tip', 'm.mes_nom'])->keyBy('ped_id');
        $totales = DB::table('pedidos_detalle')->whereIn('ped_id', $pedidos->keys())->where('estadoitem', '!=', 'Eliminado')
            ->groupBy('ped_id')->selectRaw('ped_id, SUM(ped_det_can * ped_det_pre) as total')->pluck('total', 'ped_id');
        $cambios = DB::table('bitacora')->whereIn('accion', ['comanda.quitar', 'venta.precio'])->where('referencia_tipo', 'pedido')
            ->whereIn('referencia_id', $pedidos->keys()->map(fn ($id) => (string) $id))->orderBy('id')->get(['referencia_id', 'usuario', 'fecha'])->groupBy('referencia_id');

        $cosas = [];
        foreach ($pedidos as $id => $p) {
            $precuenta = $grupos[$id]->sortByDesc('total')->first();
            $queda = $p->ped_est === 'Anulado' ? 0.0 : round((float) ($totales[$id] ?? 0), 2);
            $baja = round((float) $precuenta->total - $queda, 2);
            $donde = $p->mes_nom ?: ($p->ped_tip.' N° '.$id);
            $impresa = 'Precuenta de S/ '.number_format((float) $precuenta->total, 2).' a las '.date('H:i', strtotime($precuenta->creado)).($precuenta->apeusu ? " ({$precuenta->apeusu})" : '');
            if ($baja >= self::PRECUENTA_DESDE) {
                $quien = ($cambios[(string) $id] ?? collect())->where('fecha', '>=', $precuenta->creado)->last();
                $cosas[] = ['icono' => '🧾', 'titulo' => $queda > 0 ? "{$donde}: la cuenta bajó S/ ".number_format($baja, 2).' después de la precuenta' : "{$donde}: se imprimió la precuenta y se anuló",
                    'detalle' => $impresa.($queda > 0 ? '; quedó en S/ '.number_format($queda, 2) : '').'.'
                        .($quien ? ' La cambió '.$quien->usuario.' a las '.date('H:i', strtotime($quien->fecha)).'.' : ''), 'peso' => $baja];
            } elseif ($p->ped_est === 'Aperturado' && now()->gt($fin)) {
                $cosas[] = ['icono' => '⏳', 'titulo' => "{$donde}: se imprimió la precuenta y sigue sin cobrar", 'detalle' => $impresa.'.', 'peso' => (float) $precuenta->total];
            }
        }

        return collect($cosas)->sortByDesc('peso')->map(fn ($c) => collect($c)->except('peso')->all())->values()->all();
    }

    /** Al mismo cajero le falta plata varias veces en la semana */
    private static function caja(int $sucursal, Carbon $semana, Carbon $inicio, Carbon $fin): array
    {
        $faltantes = Turno::where('id_empresa_negocio', $sucursal)->where('estado', 'CERRADO')->whereNotNull('montocierre')
            ->whereBetween('cierre', [$semana, $fin])->get()
            ->map(fn (Turno $t) => (object) ['usuario' => (int) $t->IdUsuario, 'cierre' => Carbon::parse($t->cierre),
                'falta' => round(TurnoController::resumen($t)['efectivoEsperado'] - (float) $t->montocierre, 2)])
            ->filter(fn ($t) => $t->falta >= self::CAJA_DESDE);
        $nombres = self::nombres($faltantes->pluck('usuario'));

        return $faltantes->groupBy('usuario')
            ->filter(fn ($g) => $g->count() >= self::CAJA_VECES && $g->contains(fn ($t) => $t->cierre->gte($inicio)))
            ->map(fn ($g, $id) => ['icono' => '💸', 'titulo' => 'A '.($nombres[$id] ?? 'un cajero').' le faltó plata en caja '.$g->count().' veces en 7 días',
                'detalle' => 'En total S/ '.number_format($g->sum('falta'), 2).': '.$g->sortBy('cierre')->map(fn ($t) => $t->cierre->format('d/m').' S/ '.number_format($t->falta, 2))->implode(', ').'.'])
            ->values()->all();
    }

    /** Anulaciones, platos quitados, precios rebajados y movimientos de caja: quien lo hace mucho más que los demás */
    private static function repetido(int $sucursal, Carbon $semana, Carbon $inicio, Carbon $fin): array
    {
        if (! Schema::hasTable('bitacora')) {
            return [];
        }
        $filas = DB::table('bitacora')->where('id_empresa_negocio', $sucursal)->whereNotNull('IdUsuario')
            ->whereIn('accion', array_merge(...array_column(self::REPETIDO, 0)))->whereBetween('fecha', [$semana->copy()->subDays(28), $fin])
            // El precio más alto que el de lista no es raro: solo el más barato se marca como alerta
            ->where(fn ($q) => $q->where('accion', '!=', 'venta.precio')->orWhere('alerta', true))
            ->get(['accion', 'IdUsuario', 'fecha', 'referencia_tipo', 'referencia_id']);
        $equipo = self::equipo($sucursal, $semana, $fin);
        $nombres = self::nombres($filas->pluck('IdUsuario'));
        $cosas = [];
        foreach (self::REPETIDO as $clave => [$acciones, $minimo, $icono, $frase]) {
            $deEste = $filas->whereIn('accion', $acciones);
            $cuenta = $deEste->where('fecha', '>=', $semana->toDateTimeString())->groupBy('IdUsuario')->map->count();
            foreach (self::sinAdministradores($cuenta->keys()) as $id) {
                $suyas = $deEste->where('IdUsuario', $id)->where('fecha', '>=', $semana->toDateTimeString());
                if ($cuenta[$id] < $minimo || ! $suyas->contains(fn ($f) => $f->fecha >= $inicio->toDateTimeString())) {
                    continue;
                }
                // Contra los demás del equipo; si trabaja solo, contra su propio promedio de las 4 semanas de antes
                $otros = $equipo->reject(fn ($u) => $u === $id);
                $normal = $otros->isNotEmpty() ? $otros->sum(fn ($u) => $cuenta[$u] ?? 0) / $otros->count()
                    : $deEste->where('IdUsuario', $id)->where('fecha', '<', $semana->toDateTimeString())->count() / 4;
                if ($cuenta[$id] < self::VECES_MAS * $normal) {
                    continue;
                }
                $monto = $clave === 'anular' ? (float) DB::table('cpe_cabecera')->whereIn('IdCpe_cabecera', $suyas->where('referencia_tipo', 'venta')->pluck('referencia_id'))->sum('ccaitv') : 0;
                $cosas[] = ['icono' => $icono, 'titulo' => ($nombres[$id] ?? 'Un usuario').' '.str_replace(':n', (string) $cuenta[$id], $frase).' en 7 días'.($monto > 0 ? ' (S/ '.number_format($monto, 2).')' : ''),
                    'detalle' => $otros->isNotEmpty() ? 'Los demás, '.self::numero($normal).' en promedio.' : 'Antes, '.self::numero($normal).' por semana en promedio.'];
            }
        }

        return $cosas;
    }

    /** Descuentos y cortesías de una persona, mucho más que los demás */
    private static function regalos(int $sucursal, Carbon $semana, Carbon $inicio, Carbon $fin): array
    {
        $ventas = fn () => DB::table('cpe_cabecera as c')->where('c.id_empresa_negocio', $sucursal)->whereNull('c.ccabaj')
            ->whereIn('c.tdocod', ['01', '03', '13'])->whereBetween('c.fecha_hora', [$semana, $fin]);
        $filas = $ventas()->where('c.descuento', '>', 0)->get(['c.IdUsuario', 'c.fecha_hora', DB::raw('c.descuento as valor')])
            ->concat($ventas()->join('cpe_detalle as d', 'd.IdCpe_cabecera', '=', 'c.IdCpe_cabecera')->where('d.cortesia', 1)
                ->get(['c.IdUsuario', 'c.fecha_hora', DB::raw('d.cdecan * d.precio_lista as valor')]));
        $porPersona = $filas->groupBy('IdUsuario')->map(fn ($g) => round((float) $g->sum('valor'), 2));
        $equipo = self::equipo($sucursal, $semana, $fin);
        $nombres = self::nombres($porPersona->keys());
        $cosas = [];
        foreach (self::sinAdministradores($porPersona->keys()) as $id) {
            $otros = $equipo->reject(fn ($u) => $u === $id);
            $normal = $otros->isNotEmpty() ? $otros->sum(fn ($u) => $porPersona[$u] ?? 0) / $otros->count() : 0;
            $suyas = $filas->where('IdUsuario', $id);
            if ($otros->isEmpty() || $porPersona[$id] < max(self::REGALOS_DESDE, self::VECES_MAS * $normal) || ! $suyas->contains(fn ($f) => $f->fecha_hora >= $inicio->toDateTimeString())) {
                continue;
            }
            $cosas[] = ['icono' => '🎁', 'titulo' => ($nombres[$id] ?? 'Un usuario').' dio S/ '.number_format($porPersona[$id], 2).' en descuentos y cortesías en 7 días',
                'detalle' => $suyas->count().' veces. Los demás, S/ '.number_format($normal, 2).' en promedio.'];
        }

        return $cosas;
    }

    /** Lo que faltó en los conteos de ese día, si es más de lo normal para lo que se gasta */
    private static function conteos(int $sucursal, Carbon $fecha): array
    {
        $dia = $fecha->toDateString();
        $faltas = DB::table('movimientos_productos as m')->join('productos as p', 'p.IdProducto', '=', 'm.IdProducto')
            ->where('m.id_empresa_negocio', $sucursal)->whereNotNull('m.inv_cab_id')->where('m.fecha_mov', $dia)
            ->groupBy('m.id_almacen', 'p.IdProducto', 'p.pronom', 'p.umecod', 'p.costo')
            ->selectRaw("m.id_almacen, p.IdProducto, p.pronom, p.umecod, p.costo, SUM(IF(m.mov_tip = 'E', m.cantidad, -m.cantidad)) as falta")
            ->get()->filter(fn ($f) => (float) $f->falta * (float) $f->costo >= self::CONTEO_DESDE);

        return $faltas->groupBy('id_almacen')->flatMap(function (Collection $g, $almacen) use ($sucursal, $fecha, $dia) {
            $gasto = ControlInsumos::reporte($sucursal, (int) $almacen, $fecha->copy()->subDays(29)->toDateString(), $dia)->pluck('teorico', 'id');

            return $g->filter(fn ($f) => (float) $f->falta >= (float) ($gasto[$f->IdProducto] ?? 0) * ControlInsumos::ALERTA / 100);
        })->sortByDesc(fn ($f) => $f->falta * $f->costo)->take(3)->map(fn ($f) => [
            'icono' => '📦', 'titulo' => $f->pronom.': faltan '.self::numero((float) $f->falta, 3).' '.Recetas::nombreUnidad($f->umecod ?: 'NIU').' en el conteo',
            'detalle' => 'Vale S/ '.number_format($f->falta * $f->costo, 2).'. No salió en ventas ni en mermas.'])->values()->all();
    }

    /** Lo que esta sede envió a otra y no llegó completo, si nadie dijo qué pasó */
    private static function envios(int $sucursal, Carbon $inicio, Carbon $fin): array
    {
        if (! Schema::hasTable('requerimientos') || ! Envio::disponible()) {
            return [];
        }

        return DB::table('requerimientos as r')->join('empresa_negocios as s', 's.id_empresa_negocio', '=', 'r.id_empresa_negocio')
            ->where('r.sucursal_origen', $sucursal)->where('r.estado', 'RECIBIDO')->whereBetween('r.recibido_at', [$inicio, $fin])
            ->get(['r.id', 'r.numero', 's.nombre_comercial'])->map(function ($r) {
                $faltan = Requerimientos::detalle((int) $r->id)->filter(fn ($l) => Envio::porResolver($l));

                return $faltan->isEmpty() ? null : ['icono' => '🚚', 'titulo' => 'El envío '.Requerimientos::codigo($r).' a '.$r->nombre_comercial.' llegó incompleto',
                    'detalle' => 'Faltó: '.$faltan->map(fn ($l) => self::numero(Envio::faltante($l), 3).' '.Recetas::nombreUnidad($l->umecod ?: 'NIU').' de '.$l->pronom)->implode(', ').'. Nadie dijo qué pasó.'];
            })->filter()->values()->all();
    }

    /** @return Collection<int, int> los que vendieron o tomaron pedidos en esos días, sin los administradores */
    private static function equipo(int $sucursal, Carbon $desde, Carbon $hasta): Collection
    {
        return self::sinAdministradores(DB::table('cpe_cabecera')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha_hora', [$desde, $hasta])
            ->whereNotNull('IdUsuario')->distinct()->pluck('IdUsuario')
            ->concat(DB::table('pedidos')->where('id_empresa_negocio', $sucursal)->whereBetween('fecha_hora', [$desde, $hasta])->whereNotNull('mozo')->distinct()->pluck('mozo')));
    }

    /** @return Collection<int, int> */
    private static function sinAdministradores(Collection $usuarios): Collection
    {
        $ids = $usuarios->map(fn ($id) => (int) $id)->filter()->unique();

        return $ids->diff(DB::table('role_user')->whereIn('user_IdUsuario', $ids)->where('role_id', 2)->pluck('user_IdUsuario')->map(fn ($id) => (int) $id))->values();
    }

    /** @return Collection<int, string> */
    private static function nombres(Collection $usuarios): Collection
    {
        return DB::table('users')->whereIn('IdUsuario', $usuarios->unique())->pluck(DB::raw("COALESCE(NULLIF(apeusu, ''), name)"), 'IdUsuario');
    }

    private static function numero(float $n, int $decimales = 1): string
    {
        return rtrim(rtrim(number_format($n, $decimales, '.', ''), '0'), '.') ?: '0';
    }
}

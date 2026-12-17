<?php

namespace App\Support\Sedes;

use App\Models\User;
use App\Support\AvisosTelegram;
use App\Support\Compras;
use App\Support\Kardex;
use App\Support\Recetas;
use App\Support\Requerimientos;
use App\Support\Series;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que viaja de una sede a otra (Requerimientos): con qué producto de la otra sede se empareja, cuánto vale la unidad
 * de una en la de la otra, qué lotes salieron y qué pasa con lo que no llegó. Así el stock nunca desaparece: lo que sale
 * de una sede entra a la otra, vuelve o queda como merma con el nombre de quien lo decidió.
 *
 * En el detalle, "cantidad", "enviado" y "recibido" van en la unidad de la sede que recibe; "lotes", en la de la que envía.
 */
class Envio
{
    /** Días en camino sin que lo reciban para avisar */
    public const DIAS_DEMORA = 2;

    /** Un envío más viejo que esto ya no se avisa (los que quedaron olvidados antes de tener este aviso) */
    private const DIAS_OLVIDADO = 15;

    /** @var array<string, bool> base => ¿ya tiene las columnas nuevas? (las bases se migran en momentos distintos) */
    private static array $disponible = [];

    public static function disponible(): bool
    {
        return self::$disponible[(string) DB::connection()->getDatabaseName()] ??= Schema::hasColumn('requerimientos_detalle', 'falta_at')
            && Schema::hasColumn('requerimientos', 'aviso_demora_at');
    }

    /** Referencia del envío en las series que viajan */
    public static function ref(int $requerimiento): string
    {
        return 'R'.$requerimiento;
    }

    /**
     * El producto equivalente en el catálogo de otra sede: por código; si no, por código de barras; si no, por nombre.
     *
     * @param  iterable<object>  $productos  con IdProducto, procod, codigo_barra y pronom
     * @return array<int, ?object> por IdProducto de los que se buscan
     */
    public static function emparejar(int $sede, iterable $productos, bool $soloActivos = true): array
    {
        // Los activos van al final: si hay dos con el mismo código, gana el activo
        $catalogo = DB::table('productos')->where('id_empresa_negocio', $sede)->whereIn('promocion', Compras::TIPOS_CON_STOCK)
            ->when($soloActivos, fn ($q) => $q->where('proest', 'Activo'))
            ->orderByRaw("proest = 'Activo'")->orderBy('IdProducto')
            ->get(['IdProducto', 'procod', 'codigo_barra', 'pronom', 'umecod', 'ume_equivalente', 'factor_equivalente', 'costo', 'control_serie']);
        $clave = fn ($v) => mb_strtoupper(trim((string) $v));
        $indice = fn (string $campo) => $catalogo->filter(fn ($p) => $clave($p->{$campo}) !== '')->keyBy(fn ($p) => $clave($p->{$campo}));
        [$codigos, $barras, $nombres] = [$indice('procod'), $indice('codigo_barra'), $indice('pronom')];

        $pares = [];
        foreach ($productos as $p) {
            $pares[(int) $p->IdProducto] = $codigos->get($clave($p->procod ?? '')) ?? $barras->get($clave($p->codigo_barra ?? '')) ?? $nombres->get($clave($p->pronom));
        }

        return $pares;
    }

    /**
     * Cuántas unidades de $destino hay en una de $origen (1 = la misma unidad). Null si son unidades distintas y no se
     * sabe: ahí lo escribe quien envía.
     */
    public static function factor(object $origen, object $destino): ?float
    {
        [$de, $a] = [$origen->umecod ?: 'NIU', $destino->umecod ?: 'NIU'];
        if ($de === $a) {
            return 1.0;
        }
        $vale = Recetas::unidadesPara($a, $destino->ume_equivalente ?? null, (float) ($destino->factor_equivalente ?? 0))[$de] ?? null;
        if ($vale) {
            return (float) $vale;
        }
        $vale = Recetas::unidadesPara($de, $origen->ume_equivalente ?? null, (float) ($origen->factor_equivalente ?? 0))[$a] ?? null;
        if ($vale) {
            return round(1 / $vale, 6);
        }
        // El que ya se escribió en un envío anterior de este mismo producto
        $antes = self::disponible() ? DB::table('requerimientos_detalle')->where('IdProducto_origen', $origen->IdProducto)
            ->where('IdProducto', $destino->IdProducto)->whereNotNull('factor')->orderByDesc('id')->value('factor') : null;

        return $antes !== null && (float) $antes > 0 ? (float) $antes : null;
    }

    /** El factor del envío: el que escribió quien envía o el que se sabe por las unidades */
    private static function factorOFalla(object $origen, object $destino, mixed $escrito): float
    {
        [$de, $a] = [$origen->umecod ?: 'NIU', $destino->umecod ?: 'NIU'];
        if ($de === $a) {
            return 1.0;
        }
        $factor = is_numeric($escrito) && (float) $escrito > 0 ? round((float) $escrito, 6) : self::factor($origen, $destino);
        if (! $factor) {
            throw new \RuntimeException("{$destino->pronom}: tu sede lo lleva en ".Recetas::nombreUnidad($de).' y la otra en '.Recetas::nombreUnidad($a)
                .'. Escribe cuánto es 1 '.Recetas::nombreUnidad($de).' en '.Recetas::nombreUnidad($a).'.');
        }

        return $factor;
    }

    /**
     * Saca del almacén de origen lo que se envía y devuelve lo que hay que guardar en la línea.
     *
     * @param  object  $destino  el producto de la sede que recibe
     * @param  float|null  $salida  en la unidad de la sede que envía; null = se calcula de $llega (en la que recibe)
     * @param  list<string>  $series
     * @param  array<string, mixed>  $doc  del kardex
     * @return array<string, mixed>
     */
    public static function sacar(object $origen, object $destino, int $almacen, ?float $salida, float $llega, mixed $factorEscrito, array $series, int $requerimiento, array $doc): array
    {
        $factor = self::factorOFalla($origen, $destino, $factorEscrito);
        $llega = $salida !== null ? round($salida * $factor, 3) : $llega;
        $salida ??= round($llega / $factor, 5);
        if ($llega <= 0 || $salida <= 0) {
            throw new \RuntimeException("{$destino->pronom}: la cantidad es muy pequeña para la unidad de la otra sede.");
        }
        if (! empty($origen->control_serie) && abs($factor - 1) > 0.000001 && $series) {
            throw new \RuntimeException("{$destino->pronom} va con número de serie: las dos sedes deben llevarlo en la misma unidad.");
        }
        $costo = (float) $origen->costo;
        $partes = Kardex::registrar((int) $origen->IdProducto, $almacen, $salida, 'E', $doc + ['exigir_stock' => true, 'cod_tip_ope' => '11', 'costo' => $costo]);
        $viajan = Series::enviar($origen, $series, $salida, self::ref($requerimiento));

        return ['enviado' => $llega] + (self::disponible() ? ['lotes' => json_encode($partes), 'factor' => $factor, 'costo_envio' => $costo,
            'series' => $viajan ? json_encode($viajan) : null] : []);
    }

    public static function factorDe(object $linea): float
    {
        return (float) ($linea->factor ?? 0) ?: 1.0;
    }

    /** @return list<string> */
    public static function seriesDe(object $linea): array
    {
        return json_decode((string) ($linea->series ?? ''), true) ?: [];
    }

    /**
     * Lo que salió, por lote y en la unidad del origen. Un envío de antes no guardó sus lotes: va en una sola parte sin lote.
     *
     * @return list<array{lote: ?string, vencimiento: ?string, cantidad: float}>
     */
    private static function partes(object $linea): array
    {
        return json_decode((string) ($linea->lotes ?? ''), true)
            ?: [['lote' => null, 'vencimiento' => null, 'cantidad' => (float) $linea->enviado / self::factorDe($linea)]];
    }

    /**
     * Las partes de un tramo: $cantidad después de saltar $desde (en la unidad del origen). Lo que llegó se toma desde el
     * primer lote que salió, y lo que faltó es lo que queda al final.
     *
     * @return list<array{lote: ?string, vencimiento: ?string, cantidad: float}>
     */
    private static function tramo(object $linea, float $desde, float $cantidad): array
    {
        $tramo = [];
        foreach (self::partes($linea) as $p) {
            $salta = min($desde, (float) $p['cantidad']);
            $desde -= $salta;
            $toma = min((float) $p['cantidad'] - $salta, $cantidad);
            $cantidad -= $toma;
            if ($toma > 0.000005) {
                $tramo[] = ['cantidad' => $toma] + $p;
            }
        }

        return $tramo;
    }

    /**
     * Entra a la sede que recibe lo que llegó, con los mismos lotes y vencimientos que salieron.
     *
     * @param  list<string>|null  $series  las que llegaron; null = todas
     */
    public static function meter(object $r, object $linea, float $recibido, ?array $series, array $doc): void
    {
        $factor = self::factorDe($linea);
        $costo = $linea->costo_envio ?? DB::table('productos')->where('IdProducto', $linea->IdProducto_origen)->value('costo') ?? $linea->costo_actual;
        $partes = self::tramo($linea, 0, $recibido / $factor);
        $resto = $recibido;
        foreach ($partes as $i => $p) {
            // La última parte completa lo recibido: los decimales de la conversión (1/12 de caja) no dejan diferencias
            $cantidad = $i === count($partes) - 1 ? round($resto, 5) : min(round($p['cantidad'] * $factor, 5), $resto);
            $resto -= $cantidad;
            Kardex::registrar((int) $linea->IdProducto, (int) $r->id_almacen, $cantidad, 'I', $doc + [
                'costo' => (float) $costo / $factor, 'lote' => $p['lote'] ?? null, 'vencimiento' => $p['vencimiento'] ?? null]);
        }
        if (self::seriesDe($linea)) {
            Series::recibir(self::ref((int) $r->id), (int) $linea->IdProducto_origen, $series, (int) $linea->IdProducto, (int) $r->id_almacen, (int) $r->id_empresa_negocio);
        }
    }

    /** Cuánto no llegó de una línea, en la unidad de la sede que recibe */
    public static function faltante(object $linea): float
    {
        return $linea->recibido === null ? 0.0 : max(round((float) $linea->enviado - (float) $linea->recibido, 3), 0);
    }

    /** ¿Falta decidir qué pasó con lo que no llegó? (solo envíos que guardaron sus lotes: los de antes ya se arreglaron a mano) */
    public static function porResolver(object $linea): bool
    {
        return self::faltante($linea) > 0.0001 && ($linea->lotes ?? null) !== null && ($linea->falta_estado ?? null) === null;
    }

    /** El envío en camino se anula: todo vuelve al almacén del que salió, con sus lotes y sus series */
    public static function anular(User $user, int $id, string $motivo): object
    {
        return DB::transaction(function () use ($user, $id, $motivo) {
            $r = Requerimientos::deSucursal($user, $id, true);
            if ((int) $r->sucursal_origen !== (int) $user->id_empresa_negocio) {
                throw new \RuntimeException('Solo la sede que lo envió puede anularlo.');
            }
            if ($r->estado !== 'EN CAMINO') {
                throw new \RuntimeException('Este envío ya no está en camino: la otra sede ya lo recibió o ya se anuló.');
            }
            foreach (Requerimientos::detalle($id)->where('enviado', '>', 0) as $l) {
                self::regresar($r, $l, self::partes($l), 'ENVÍO ANULADO '.Requerimientos::codigo($r));
                Series::devolver(self::ref($id), (int) $l->IdProducto_origen);
            }
            DB::table('requerimientos')->where('id', $id)->update(['estado' => 'ANULADO', 'motivo_anulacion' => mb_substr($motivo, 0, 255),
                'atendido_por' => $user->IdUsuario, 'atendido_at' => now(), 'updated_at' => now()]);

            return $r;
        });
    }

    /**
     * Qué pasó con lo que no llegó, lo decide la sede que envió: volvió a su almacén (entra a su stock) o se perdió (queda
     * como merma suya, con quien lo decidió).
     */
    public static function resolverFaltante(User $user, int $id, int $lineaId, bool $volvio): object
    {
        return DB::transaction(function () use ($user, $id, $lineaId, $volvio) {
            $r = Requerimientos::deSucursal($user, $id, true);
            if ((int) $r->sucursal_origen !== (int) $user->id_empresa_negocio) {
                throw new \RuntimeException('Lo decide la sede que lo envió.');
            }
            $l = Requerimientos::detalle($id)->firstWhere('id', $lineaId);
            if (! $l || $r->estado !== 'RECIBIDO' || ! self::porResolver($l)) {
                throw new \RuntimeException('Ese faltante ya se resolvió.');
            }
            $factor = self::factorDe($l);
            $partes = self::tramo($l, (float) $l->recibido / $factor, self::faltante($l) / $factor);
            // Primero vuelve al almacén; si se perdió, sale enseguida como merma (así la merma se puede anular si aparece)
            self::regresar($r, $l, $partes, 'NO LLEGÓ A LA OTRA SEDE '.Requerimientos::codigo($r));
            if ($volvio) {
                Series::devolver(self::ref($id), (int) $l->IdProducto_origen);
            } else {
                self::merma($user, $r, $l, $partes);
                Series::perder(self::ref($id), (int) $l->IdProducto_origen);
            }
            DB::table('requerimientos_detalle')->where('id', $l->id)->update(['falta_estado' => $volvio ? 'VOLVIO' : 'PERDIDO',
                'falta_por' => $user->IdUsuario, 'falta_at' => now()]);

            return (object) ['codigo' => Requerimientos::codigo($r), 'producto' => $l->pronom, 'cantidad' => self::faltante($l), 'unidad' => $l->umecod ?: 'NIU'];
        });
    }

    private static function regresar(object $r, object $linea, array $partes, string $glosa): void
    {
        foreach ($partes as $p) {
            Kardex::registrar((int) $linea->IdProducto_origen, (int) $r->id_almacen_origen, (float) $p['cantidad'], 'I', [
                'cod_tip_ope' => '21', 'costo' => (float) ($linea->costo_envio ?? $linea->costo_actual), 'numero' => Requerimientos::codigo($r),
                'descripcion' => $glosa, 'fecha_mov' => now()->toDateString(), 'id_empresa_negocio' => $r->sucursal_origen,
                'id_almacen_origen' => $r->id_almacen_origen, 'id_almacen_destino' => $r->id_almacen_origen,
                'lote' => $p['lote'] ?? null, 'vencimiento' => $p['vencimiento'] ?? null,
            ]);
        }
    }

    private static function merma(User $user, object $r, object $linea, array $partes): void
    {
        $cantidad = round(array_sum(array_column($partes, 'cantidad')), 4);
        $unidad = DB::table('productos')->where('IdProducto', $linea->IdProducto_origen)->value('umecod') ?: 'NIU';
        $destino = DB::table('empresa_negocios')->where('id_empresa_negocio', $r->id_empresa_negocio)->value('nombre_comercial');
        $costo = (float) ($linea->costo_envio ?? $linea->costo_actual);
        $id = DB::table('mermas')->insertGetId([
            'IdProducto' => $linea->IdProducto_origen, 'cantidad' => $cantidad, 'umecod' => $unidad, 'cantidad_base' => $cantidad,
            'motivo' => 'OTRO', 'observacion' => mb_substr('Envío '.Requerimientos::codigo($r).": no llegó a {$destino}", 0, 200), 'costo' => round($cantidad * $costo, 2),
            'id_almacen' => $r->id_almacen_origen, 'IdUsuario' => $user->IdUsuario, 'fecha' => now()->toDateString(), 'estado' => 'ACTIVA',
            'id_empresa_negocio' => $r->sucursal_origen, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($partes as $p) {
            Kardex::registrar((int) $linea->IdProducto_origen, (int) $r->id_almacen_origen, (float) $p['cantidad'], 'E', [
                'cod_tip_ope' => '13', 'merma_id' => $id, 'costo' => $costo, 'numero' => Requerimientos::codigo($r), 'id_empresa_negocio' => $r->sucursal_origen,
                'descripcion' => 'MERMA: no llegó a '.$destino, 'lote' => $p['lote'] ?? null,
            ]);
        }
    }

    /** @return Collection<int, object> envíos que llevan días en camino sin que los reciban */
    public static function demorados(): Collection
    {
        return DB::table('requerimientos as r')->join('empresa_negocios as d', 'd.id_empresa_negocio', '=', 'r.id_empresa_negocio')
            ->join('empresa_negocios as o', 'o.id_empresa_negocio', '=', 'r.sucursal_origen')->where('r.estado', 'EN CAMINO')
            ->whereBetween('r.despachado_at', [now()->subDays(self::DIAS_OLVIDADO), now()->subDays(self::DIAS_DEMORA)])
            ->whereNull('r.aviso_demora_at')->orderBy('r.despachado_at')
            ->get(['r.id', 'r.numero', 'r.id_empresa_negocio', 'r.despachado_at', 'd.nombre_comercial as destino', 'o.nombre_comercial as origen']);
    }

    /** Avisa una sola vez por envío, de día, a los administradores con las alertas de Telegram prendidas */
    public static function avisarDemorados(): int
    {
        if (now()->hour < 8 || now()->hour >= 20 || ! AvisosTelegram::disponible() || ! Schema::hasTable('requerimientos') || ! self::disponible()) {
            return 0;
        }
        $demorados = self::demorados();
        foreach ($demorados as $r) {
            DB::table('requerimientos')->where('id', $r->id)->update(['aviso_demora_at' => now()]);
            AvisosTelegram::alerta((int) $r->id_empresa_negocio, '🚚 Envío sin recibir', Requerimientos::codigo($r)." salió de {$r->origen} a {$r->destino} el "
                .date('d/m H:i', strtotime($r->despachado_at)).' y nadie confirmó que llegó.');
        }
        AvisosTelegram::enviar();

        return $demorados->count();
    }
}

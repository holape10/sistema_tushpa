<?php

namespace App\Support;

use App\Models\Central\Cliente;
use App\Support\Asistente\ConsultaSegura;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\VisibilidadPanel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Explorador de bases para el dueño del sistema, de SOLO LECTURA: ver las tablas de una base, sus columnas y filas
 * (con búsqueda), y correr consultas SELECT con las mismas barreras del asistente de soporte (ConsultaSegura): una sola
 * sentencia de lectura, transacción READ ONLY, tiempo máximo, sin tocar otras bases ni las del motor, claves tapadas.
 */
class ExploradorBd
{
    public const POR_PAGINA = 50;

    /** Filas como mucho en pantalla y en el Excel de una consulta */
    public const FILAS_PANTALLA = 200;

    public const FILAS_EXCEL = 5000;

    /** Milisegundos como mucho para ver o buscar en una tabla grande */
    private const MILISEGUNDOS = 8000;

    /**
     * La base solo si es una de las que esa persona puede ver (nunca las del motor de MySQL): el dueño, todas; quien
     * tiene el permiso de Base de datos, solo las de las empresas de su marca (o, sin marca, las que creó). Nunca la central.
     */
    public static function base(?string $base, object $quien): ?string
    {
        $base = (string) $base;

        return $base !== '' && self::bases($quien)->contains('base', $base) ? $base : null;
    }

    /**
     * Las bases que esa persona puede abrir en el explorador.
     *
     * @return Collection<int, object>
     */
    public static function bases(object $quien): Collection
    {
        $todas = Servidor::bases();
        if ($quien->es_dueno ?? false) {
            return $todas;
        }
        if (! ($quien->puede_base_datos ?? false)) {
            return collect();
        }
        // Las mismas empresas que ve en el panel (su marca completa, o las que creó)
        $suyas = VisibilidadPanel::filtrar(Cliente::where('estado', '!=', 'ELIMINADO'), $quien)->pluck('base_datos')->filter()->all();

        return $todas->filter(fn ($b) => in_array($b->base, $suyas, true))->values();
    }

    /**
     * Las tablas de la base con su tamaño y filas aproximadas.
     *
     * @return Collection<int, object{tabla: string, total: int, filas: int}>
     */
    public static function tablas(string $base): Collection
    {
        return Servidor::tablasDe($base, 1000)->sortBy('tabla')->values();
    }

    /**
     * Columnas y una página de filas de una tabla (las más nuevas primero si tiene llave), con búsqueda opcional en
     * sus columnas de texto.
     *
     * Para la edición en la tabla también dice qué columnas se pueden editar y qué celdas llegan cortadas (textos largos):
     * esas no se editan, porque al guardarlas se perdería lo que no se ve.
     *
     * @return array{columnas: list<array{nombre: string, tipo: string, nulo: bool, llave: bool, auto: bool, defecto: bool, editable: bool}>, filas: list<array<string, mixed>>, hay_mas: bool, buscadas: list<string>, llave: list<string>, cortados: list<list<string>>}
     */
    public static function ver(string $base, string $tabla, ?string $buscar = null, int $pagina = 1): array
    {
        if (! preg_match('/^\w{1,64}$/', $tabla) || ! self::tablas($base)->contains('tabla', $tabla)) {
            throw new \InvalidArgumentException("No existe la tabla {$tabla} en {$base}.");
        }

        return Tenancy::en($base, function () use ($tabla, $buscar, $pagina) {
            [$llave, $columnas] = self::estructura($tabla);
            // Se busca en las columnas de texto y números (no en las de claves u ocultas)
            $buscadas = collect($columnas)->filter(fn ($c) => preg_match('/char|text|int|decimal|date/i', $c['tipo']) && ! preg_match('/pass|clave|secret|token|certificado/i', $c['nombre']))
                ->pluck('nombre')->take(20)->values()->all();
            $buscar = trim((string) $buscar);
            $conexion = DB::connection();
            $conexion->statement('SET SESSION MAX_EXECUTION_TIME = '.self::MILISEGUNDOS);
            try {
                $filas = DB::table($tabla)
                    ->when($buscar !== '' && $buscadas, fn ($q) => $q->where(function ($w) use ($buscadas, $buscar) {
                        foreach ($buscadas as $col) {
                            $w->orWhere($col, 'like', '%'.addcslashes($buscar, '%_\\').'%');
                        }
                    }))
                    ->when($llave, fn ($q) => $q->orderByDesc($llave[0]))
                    ->offset((max(1, $pagina) - 1) * self::POR_PAGINA)->limit(self::POR_PAGINA + 1)->get();
            } finally {
                $conexion->statement('SET SESSION MAX_EXECUTION_TIME = 0');
            }

            $pagina = $filas->take(self::POR_PAGINA);

            return ['columnas' => $columnas, 'filas' => $pagina->map(fn ($f) => ConsultaSegura::tapar((array) $f))->all(),
                'hay_mas' => $filas->count() > self::POR_PAGINA, 'buscadas' => $buscadas, 'llave' => $llave,
                'cortados' => $pagina->map(fn ($f) => EdicionTabla::cortados((array) $f))->all()];
        });
    }

    /**
     * Llave primaria y columnas de una tabla (de la base activa), con lo que se puede editar de cada una.
     *
     * @return array{0: list<string>, 1: list<array{nombre: string, tipo: string, nulo: bool, llave: bool, auto: bool, defecto: bool, editable: bool}>}
     */
    private static function estructura(string $tabla): array
    {
        $llave = collect(Schema::getIndexes($tabla))->firstWhere('primary', true)['columns'] ?? [];
        $columnas = collect(Schema::getColumns($tabla))->map(fn ($c) => ['nombre' => $c['name'], 'tipo' => $c['type'], 'nulo' => (bool) $c['nullable'],
            'llave' => in_array($c['name'], $llave, true), 'auto' => (bool) ($c['auto_increment'] ?? false), 'defecto' => ($c['default'] ?? null) !== null,
            'editable' => EdicionTabla::columnaEditable($c, $llave)])->values()->all();

        return [$llave, $columnas];
    }

    /**
     * Un «SELECT * FROM tabla [WHERE…] [ORDER BY…] [LIMIT…]» de una sola tabla con llave trae filas completas: se pueden editar
     * igual que al abrir la tabla. Con columnas elegidas, JOIN o subconsultas no se sabe a qué fila va cada cambio: null.
     *
     * @param  array{filas: list<array<string, mixed>>}  $resultado
     * @return array{tabla: string, columnas: list<array<string, mixed>>, filas: list<array<string, mixed>>, llave: list<string>, cortados: list<list<string>>}|null
     */
    public static function editableDeConsulta(string $base, string $sql, array $resultado): ?array
    {
        if (! preg_match('/^\s*select\s+\*\s+from\s+`?(\w{1,64})`?(.*)$/is', rtrim(trim($sql), ';'), $m)) {
            return null;
        }
        $resto = trim($m[2]);
        if (($resto !== '' && ! preg_match('/^(where|order\s+by|limit)\b/i', $resto)) || preg_match('/\b(join|union|select|from|into)\b/i', $resto)) {
            return null;
        }
        $tabla = $m[1];
        if (! self::tablas($base)->contains('tabla', $tabla)) {
            return null;
        }
        [$llave, $columnas] = Tenancy::en($base, fn () => self::estructura($tabla));
        $filas = $resultado['filas'];
        // Cada fila debe traer todas las columnas de la tabla (si no, no es la misma tabla o cambió)
        if (! $llave || ($filas && array_keys($filas[0]) !== array_column($columnas, 'nombre'))) {
            return null;
        }

        return ['tabla' => $tabla, 'columnas' => $columnas, 'filas' => $filas, 'llave' => $llave,
            'cortados' => array_map(fn ($f) => EdicionTabla::cortados((array) $f), $filas)];
    }

    /**
     * Una consulta de solo lectura en la base elegida.
     *
     * @return array{filas: list<array<string, mixed>>, total: int, cortado: bool}
     *
     * @throws \InvalidArgumentException con el motivo, para mostrarlo tal cual
     */
    public static function consultar(string $base, string $sql, int $maximo = self::FILAS_PANTALLA): array
    {
        return Tenancy::en($base, fn () => ConsultaSegura::ejecutar($sql, $maximo));
    }
}

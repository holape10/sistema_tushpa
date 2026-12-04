<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de botica de cada producto: principio activo (lo que cura: con él se buscan las otras marcas que reemplazan a un
 * producto), laboratorio y tipo de medicamento. Son listas de la empresa (las comparten sus sucursales) que se llenan solas
 * al escribir un nombre nuevo en el producto.
 */
class Farmacia
{
    /** tipo => [título de la pantalla, singular, columna en productos, ruta] */
    public const LISTAS = [
        'PRINCIPIO' => ['Principios activos', 'Principio activo', 'principio_activo_id', 'principios'],
        'LABORATORIO' => ['Laboratorios', 'Laboratorio', 'laboratorio_id', 'laboratorios'],
        'TIPO' => ['Tipos de medicamento', 'Tipo', 'tipo_medicamento_id', 'tipos'],
    ];

    /** Los tipos que ya trae la lista la primera vez (se pueden cambiar o quitar) */
    public const TIPOS_INICIALES = ['GENÉRICO', 'GENÉRICO DE MARCA', 'MARCA', 'NATURAL', 'DISPOSITIVO MÉDICO', 'COSMÉTICO'];

    /** Ley 32033 (art. 27.4): mínimo de medicamentos de marca que deben tener su genérico en DCI disponible */
    public const MINIMO_GENERICOS = 30;

    public static function disponible(): bool
    {
        return Schema::hasColumn('productos', 'principio_activo_id');
    }

    /** ¿Se muestran los campos de botica en el producto? (farmacia y clínica, o si el producto ya los tiene) */
    public static function seUsa(?object $producto = null): bool
    {
        return self::disponible() && (Rubros::permite('farmacia') || ($producto && ($producto->principio_activo_id || $producto->laboratorio_id)));
    }

    public static function tipoDeRuta(string $ruta): ?string
    {
        foreach (self::LISTAS as $tipo => $l) {
            if ($l[3] === $ruta) {
                return $tipo;
            }
        }

        return null;
    }

    /** @return array<int, string> id => nombre */
    public static function lista(string $tipo, string $empresa): array
    {
        if ($tipo === 'TIPO' && ! DB::table('farmacia_listas')->where('IdEmpresa', $empresa)->where('tipo', 'TIPO')->exists()) {
            foreach (self::TIPOS_INICIALES as $nombre) {
                DB::table('farmacia_listas')->insertOrIgnore(['tipo' => 'TIPO', 'nombre' => $nombre, 'IdEmpresa' => $empresa, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return DB::table('farmacia_listas')->where('IdEmpresa', $empresa)->where('tipo', $tipo)->orderBy('nombre')->pluck('nombre', 'id')->all();
    }

    public static function normalizar(?string $nombre): string
    {
        return mb_substr(mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $nombre))), 0, 255);
    }

    /** El id de ese nombre en la lista; si no está, se agrega (vacío = null) */
    public static function idDe(string $tipo, ?string $nombre, string $empresa): ?int
    {
        $nombre = self::normalizar($nombre);
        if ($nombre === '' || ! isset(self::LISTAS[$tipo])) {
            return null;
        }
        $id = DB::table('farmacia_listas')->where('IdEmpresa', $empresa)->where('tipo', $tipo)->where('nombre', $nombre)->value('id');

        return (int) ($id ?? DB::table('farmacia_listas')->insertGetId(['tipo' => $tipo, 'nombre' => $nombre, 'IdEmpresa' => $empresa,
            'created_at' => now(), 'updated_at' => now()]));
    }

    /**
     * Los campos de botica del producto a partir de lo que llegó del formulario (los nombres se vuelven ids)
     *
     * @return array<string, mixed>
     */
    public static function camposProducto(array $datos, string $empresa): array
    {
        if (! self::disponible()) {
            return [];
        }
        $texto = fn (string $campo, int $largo) => mb_substr(trim((string) ($datos[$campo] ?? '')), 0, $largo) ?: null;

        return [
            'principio_activo_id' => self::idDe('PRINCIPIO', $datos['principio_activo'] ?? null, $empresa),
            'laboratorio_id' => self::idDe('LABORATORIO', $datos['laboratorio'] ?? null, $empresa),
            'tipo_medicamento_id' => self::idDe('TIPO', $datos['tipo_medicamento'] ?? null, $empresa),
            'concentracion' => $texto('concentracion', 80),
            'registro_sanitario' => $texto('registro_sanitario', 30),
            'codigo_digemid' => $texto('codigo_digemid', 20),
        ];
    }

    /**
     * Productos de la sucursal que ya tienen esos códigos DIGEMID (para no crear dos veces el mismo medicamento y partir el stock)
     *
     * @param  array<int, string>  $codigos
     * @return array<string, array{id: int, nombre: string}> código => producto
     */
    public static function yaCreados(int $sucursal, array $codigos, ?int $sinContar = null): array
    {
        $codigos = array_values(array_filter(array_map(fn ($c) => trim((string) $c), $codigos)));
        if (! $codigos || ! self::disponible()) {
            return [];
        }

        return DB::table('productos')->where('id_empresa_negocio', $sucursal)->whereIn('codigo_digemid', $codigos)
            ->when($sinContar, fn ($q) => $q->where('IdProducto', '!=', $sinContar))->orderBy('IdProducto')->get(['IdProducto', 'pronom', 'codigo_digemid'])
            ->unique('codigo_digemid')->mapWithKeys(fn ($p) => [$p->codigo_digemid => ['id' => (int) $p->IdProducto, 'nombre' => $p->pronom]])->all();
    }

    /** @return array<int, string> id => nombre de cualquier lista (para mostrar los nombres de unos productos) */
    public static function nombres(iterable $ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();

        return $ids->isEmpty() || ! self::disponible() ? [] : DB::table('farmacia_listas')->whereIn('id', $ids)->pluck('nombre', 'id')->all();
    }

    /** ¿Cuántos productos usan cada elemento de la lista? */
    public static function usos(string $tipo, string $empresa): array
    {
        return DB::table('productos')->where('IdEmpresa', $empresa)->whereNotNull(self::LISTAS[$tipo][2])
            ->groupBy(self::LISTAS[$tipo][2])->selectRaw(self::LISTAS[$tipo][2].' as id, COUNT(*) as n')->pluck('n', 'id')->all();
    }

    /**
     * Ley 32033: de los principios activos que la sucursal vende de marca, ¿en cuántos tiene el genérico en DCI con stock?
     * Se cuenta por ítem (principio activo), no por unidades. Genérico = el tipo que se llama solo «GENÉRICO» o «GENÉRICO DCI»;
     * de marca = los tipos que dicen «MARCA» (también el genérico de marca).
     *
     * @return array{marca: int, con_generico: int, porcentaje: ?float, faltan: list<string>}
     */
    public static function ley32033(int $sucursal): array
    {
        $tipos = DB::table('farmacia_listas')->where('tipo', 'TIPO')
            ->where('IdEmpresa', DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->value('IdEmpresa'))->pluck('nombre', 'id');
        $sinTildes = fn ($n) => str_replace(['É', 'Í'], ['E', 'I'], (string) $n);
        $deMarca = $tipos->filter(fn ($n) => str_contains($sinTildes($n), 'MARCA'))->keys();
        $genericos = $tipos->filter(fn ($n) => preg_match('/^GENERICO( EN)?( \(?DCI\)?)?$/', $sinTildes($n)))->keys();
        $activos = fn () => DB::table('productos')->where('id_empresa_negocio', $sucursal)->where('proest', 'Activo')->whereNotNull('principio_activo_id');

        $principiosMarca = $deMarca->isEmpty() ? collect() : $activos()->whereIn('tipo_medicamento_id', $deMarca)->distinct()->pluck('principio_activo_id');
        $conGenerico = $genericos->isEmpty() || $principiosMarca->isEmpty() ? collect() : $activos()->whereIn('tipo_medicamento_id', $genericos)
            ->whereIn('principio_activo_id', $principiosMarca)
            ->whereExists(fn ($q) => $q->from('producto_stock')->whereColumn('producto_stock.IdProducto', 'productos.IdProducto')->where('producto_stock.stock', '>', 0))
            ->distinct()->pluck('principio_activo_id');
        $faltan = $principiosMarca->diff($conGenerico);

        return [
            'marca' => $principiosMarca->count(),
            'con_generico' => $conGenerico->count(),
            'porcentaje' => $principiosMarca->isEmpty() ? null : round($conGenerico->count() * 100 / $principiosMarca->count(), 1),
            'faltan' => array_values(collect(self::nombres($faltan))->sort()->all()),
        ];
    }
}

<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El menú que se ve según el negocio, para que cada cliente vea solo lo suyo (no se borra nada: solo se oculta).
 *  1. Tipo de local (restobar, hotel o club, en Editar empresa): un restaurante no ve el modo discoteca y una discoteca no
 *     ve cocina, llamador ni delivery. Sin elegir: AMBOS si ya usa algo de discoteca, si no RESTAURANTE.
 *  2. «Tomar Pedido» solo si alguna sucursal trabaja con pedidos (Mantenimiento › Sucursales).
 *  3. Lo propio de otro rubro (una botica no ve PV Grifo ni Hotel) se oculta, salvo que la empresa ya lo haya usado.
 *     «Ver todas las opciones del menú» en Editar empresa lo apaga.
 * Las opciones siguen funcionando por su dirección: esto solo ordena el menú y el Inicio.
 */
class MenuNegocio
{
    public const TIPOS_LOCAL = ['RESTAURANTE' => 'Restaurante', 'DISCOTECA' => 'Discoteca o bar', 'AMBOS' => 'Restaurante y discoteca'];

    /** Solo de discoteca */
    public const DE_DISCOTECA = ['/discoteca', '/dedicatorias', '/promotores'];

    /** Solo de restaurante (una discoteca o bar no los usa) */
    public const DE_RESTAURANTE = ['/cocina', '/llamador', '/autoservicio', '/entradas', '/motorizados', '/delivery', '/delivery/liquidacion',
        '/delivery/reporte', '/reportes/ventas-delivery'];

    /** Sirven en cualquier negocio aunque su rubro no los traiga de inicio: nunca se ocultan */
    private const COMUNES = ['/punto-venta', '/pv', '/pv-movil', '/punto-venta-ia', '/proformas', '/inventarios', '/transferencias',
        '/kardex/movimiento?tipo=I', '/kardex/movimiento?tipo=E', '/reportes/rentabilidad', '/reportes/compras', '/cuentas/cobrar/reporte',
        '/productos?tipo=6', '/reportes/ventas-vendedor', '/reservas', '/cupones', '/promociones'];

    /** @var array<string, mixed> Lo leído en esta petición (el menú se arma varias veces por página) */
    private static array $leido = [];

    public static function disponible(): bool
    {
        return Schema::hasColumn('empresa', 'tipo_local');
    }

    /** ¿La empresa elige su tipo de local? Restobar, hotel y club (o sin rubro) */
    public static function eligeTipoLocal(): bool
    {
        return Rubros::permite('restaurante');
    }

    /** Lo que eligió la empresa o, si no eligió, lo que se deduce de lo que usa */
    public static function tipoLocal(string $ruc): string
    {
        return self::recordar("tipo:{$ruc}", function () use ($ruc) {
            $elegido = self::disponible() ? DB::table('empresa')->where('IdEmpresa', $ruc)->value('tipo_local') : null;

            return isset(self::TIPOS_LOCAL[$elegido]) ? $elegido : (self::usaDiscoteca($ruc) ? 'AMBOS' : 'RESTAURANTE');
        });
    }

    /**
     * @param  Collection<int, object>  $modulos  con mod_url
     * @return Collection<int, object>
     */
    public static function filtrar(Collection $modulos, ?User $user): Collection
    {
        if (! $user || ! self::disponible()) {
            return $modulos;
        }
        $ruc = (string) $user->IdEmpresa;
        $completo = self::recordar("completo:{$ruc}", fn () => (bool) DB::table('empresa')->where('IdEmpresa', $ruc)->value('menu_completo'));
        $ocultar = [];

        if (self::eligeTipoLocal()) {
            $ocultar = match (self::tipoLocal($ruc)) {
                'RESTAURANTE' => self::DE_DISCOTECA,
                'DISCOTECA' => self::DE_RESTAURANTE,
                default => [],
            };
        }
        if (! $completo) {
            if (! self::trabajaPedidos($ruc)) {
                $ocultar[] = '/pedidos';
            }
            $ocultar = array_merge($ocultar, self::deOtroRubro());
        }
        if (! $ocultar) {
            return $modulos;
        }
        $ocultar = array_flip($ocultar);

        return $modulos->reject(fn ($m) => isset($ocultar[(string) $m->mod_url]))->values();
    }

    /** Opciones propias de otros rubros que esta empresa nunca usó */
    private static function deOtroRubro(): array
    {
        $rubro = Rubros::actual();
        if ($rubro === null) {
            return [];
        }

        return self::recordar("otro:{$rubro}", function () use ($rubro) {
            $propias = array_flip(Rubros::urls($rubro));
            $usadas = Schema::hasTable('menu_uso') ? DB::table('menu_uso')->distinct()->pluck('ruta')->all() : [];
            // Ya usada: esa ruta o una de sus pantallas (/hotel/reporte cuenta para /hotel)
            $usada = function (string $url) use ($usadas): bool {
                $ruta = strtok($url, '?');
                foreach ($usadas as $u) {
                    if ($u === $ruta || str_starts_with($u, $ruta.'/')) {
                        return true;
                    }
                }

                return false;
            };

            return array_values(array_filter(Rubros::exclusivas(), fn ($url) => ! isset($propias[$url]) && ! in_array($url, self::COMUNES, true)
                && ! $usada($url)));
        });
    }

    private static function trabajaPedidos(string $ruc): bool
    {
        return self::recordar("pedidos:{$ruc}", fn () => Schema::hasColumn('empresa_negocios', 'trabaja_pedidos')
            && DB::table('empresa_negocios')->where('IdEmpresa', $ruc)->where('trabaja_pedidos', true)->exists());
    }

    /** ¿Ya usa algo de discoteca? (bolsa de tragos, pantalla, dedicatorias, promotores) */
    private static function usaDiscoteca(string $ruc): bool
    {
        $sucursales = DB::table('empresa_negocios')->where('IdEmpresa', $ruc)->pluck('id_empresa_negocio');
        if (Discoteca::disponible()) {
            foreach ($sucursales as $suc) {
                $c = Discoteca::config((int) $suc);
                if ($c['bolsa'] || $c['ranking'] || $c['vigilancia'] || $c['rey'] || $c['dedicatoria'] > 0) {
                    return true;
                }
            }
            if (DB::table('bolsa_tragos')->whereIn('id_empresa_negocio', $sucursales)->exists()) {
                return true;
            }
        }
        if (DB::table('role_user')->where('role_id', 13)->whereIn('id_empresa_negocio', $sucursales)->exists()) {
            return true;
        }

        return Schema::hasTable('menu_uso') && DB::table('menu_uso')->whereIn('ruta', self::DE_DISCOTECA)
            ->whereIn('IdUsuario', DB::table('users')->where('IdEmpresa', $ruc)->select('IdUsuario'))->exists();
    }

    private static function recordar(string $clave, callable $calcular): mixed
    {
        $clave = DB::connection()->getDatabaseName().':'.$clave;

        return array_key_exists($clave, self::$leido) ? self::$leido[$clave] : (self::$leido[$clave] = $calcular());
    }

    /** Después de guardar la empresa y en las pruebas */
    public static function olvidar(): void
    {
        self::$leido = [];
    }
}

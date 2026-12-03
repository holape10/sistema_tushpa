<?php

namespace App\View\Composers;

use App\Models\EmpresaNegocio;
use App\Models\Modulo;
use App\Support\Estudio;
use App\Support\Rubros;
use App\Support\Sunat\BuzonSol;
use App\Support\Sunat\SunatService;
use App\Support\Tenancy\ModoSoporte;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MenuComposer
{
    /** Orden de los grupos del menú: primero lo del día a día, al final la configuración (los demás van después, por orden alfabético) */
    public const ORDEN_GRUPOS = [
        'Principal', 'Estudio', 'Ventas', 'Restaurante', 'Hotel', 'Gimnasio', 'Clínica', 'Colegio', 'Courier', 'Transportes', 'Avícola', 'Estacionamiento', 'Préstamos', 'Fidelización',
        'Compras', 'Almacén', 'Cuentas', 'Contactos', 'SUNAT', 'SIRE', 'Contabilidad', 'Planilla', 'Asistencia', 'Farmacias', 'Mantenimiento', 'Otros',
    ];

    public function compose(View $view): void
    {
        if (Auth::check()) {
            $user = Auth::user();
            // Soporte con «Puede hacer cambios»: el menú completo de la empresa (lo que tienen todos sus usuarios)
            $modulos = ModoSoporte::conTodo()
                ? Modulo::whereIn('mod_id', DB::table('modulos_usuario as mu')->join('users as u', 'u.IdUsuario', '=', 'mu.user_IdUsuario')
                    ->where('u.IdEmpresa', $user->IdEmpresa)->select('mu.mod_id'))->orderBy('mod_id')->get()
                : $user->modulos()->orderBy('mod_id')->get();
            $grupos = Rubros::filtrarMenu($modulos)->groupBy('mod_gen');
            $posicion = fn ($grupo) => ($i = array_search($grupo, self::ORDEN_GRUPOS, true)) === false ? 100 : $i;
            $view->with('menu', $grupos->sortBy(fn ($mods, $grupo) => sprintf('%03d %s', $posicion($grupo), $grupo)));
            $view->with('usuario', $user);
            $view->with('notifSunat', $user->esAdminOCaja() ? self::pendientesSunat($user) : null);
            $view->with('notifBuzon', self::buzonSinVer($user));
            // Nombre de la sucursal en la cabecera, solo si la empresa tiene más de una
            $sucursales = DB::table('empresa_negocios')->where('IdEmpresa', $user->IdEmpresa)->get(['id_empresa_negocio', 'nombre_comercial', 'tipo_negocio'])
                ->keyBy('id_empresa_negocio');
            $actual = $sucursales[$user->id_empresa_negocio] ?? null;
            $view->with('sucursalActual', $sucursales->count() > 1 && $actual ? EmpresaNegocio::etiqueta($actual) : null);
        }
    }

    /**
     * Buzón SUNAT: lo que llegó y nadie ha visto (para la segunda campanita). Null si no usa el buzón.
     *
     * @return array{total: int, urgentes: int, items: Collection}|null
     */
    public static function buzonSinVer($user): ?array
    {
        if (! BuzonSol::disponible() || ! $user->tieneModulo('/sunat/buzon')) {
            return null;
        }
        $rucs = Estudio::activo() ? Estudio::empresas($user)->pluck('IdEmpresa')->all() : [(string) $user->IdEmpresa];
        if (! DB::table('empresa')->whereIn('IdEmpresa', $rucs)->where('buzon_activo', true)->exists()) {
            return null;
        }
        $base = DB::table('buzon_sunat as b')->join('empresa as e', 'e.IdEmpresa', '=', 'b.IdEmpresa')->whereIn('b.IdEmpresa', $rucs)->whereNull('b.visto_at')
            ->when(! BuzonSol::conSunafil(), fn ($q) => $q->where('b.buzon', '!=', 'SUNAFIL'));

        return ['total' => (clone $base)->count(), 'urgentes' => (clone $base)->where('b.urgente', true)->count(),
            'items' => (clone $base)->orderByDesc('b.urgente')->orderByDesc('b.fecha')->limit(8)
                ->get(['b.id', 'b.asunto', 'b.fecha', 'b.urgente', 'b.buzon', 'e.NomEmpresa']), 'varias' => count($rucs) > 1];
    }

    /** Comprobantes electrónicos que aún no tienen respuesta final de SUNAT (para la campanita) */
    public static function pendientesSunat($user): array
    {
        $base = DB::table('cpe_cabecera')
            ->where('id_empresa_negocio', $user->id_empresa_negocio)
            ->whereIn('tdocod', SunatService::TIPOS_ELECTRONICOS)
            ->whereIn('est_sunat', array_merge(SunatService::ESTADOS_REENVIABLES, ['EN RESUMEN']))
            ->whereNull('ccabaj');

        $total = (clone $base)->count();

        $items = (clone $base)
            ->orderBy('ccafem')->orderBy('IdCpe_cabecera')
            ->limit(8)
            ->get(['IdCpe_cabecera', 'tdocod', 'serdoc', 'numdoc', 'ccafem', 'ccaitv', 'est_sunat']);

        // Boletas cerca del límite de 7 días para el resumen
        $vencidas = (clone $base)->where('ccafem', '<=', now()->subDays(5)->toDateString())->count();

        return compact('total', 'items', 'vencidas');
    }
}

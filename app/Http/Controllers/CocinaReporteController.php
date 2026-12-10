<?php

namespace App\Http\Controllers;

use App\Support\PrevisionCocina;
use App\Support\TiemposCocina;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Cocina: "Tiempos de cocina" (qué platos demoran y cuándo se atrasa la cocina) y "Qué preparar" (porciones e insumos
 * según lo que se vende ese día de la semana). Solo leen: no cambian nada de la pantalla de cocina ni de las ventas.
 */
class CocinaReporteController extends Controller
{
    private function autorizar(string $url): void
    {
        $user = Auth::user();
        abort_unless($user->esAdmin() || $user->tieneModulo($url), 403, 'No tienes acceso a esta pantalla.');
    }

    public function tiempos(Request $request): View
    {
        $this->autorizar('/reportes/tiempos-cocina');
        $sucursal = (int) Auth::user()->id_empresa_negocio;
        $desde = Carbon::parse($request->get('desde', now()->subDays(6)->toDateString()))->toDateString();
        $hasta = Carbon::parse($request->get('hasta', now()->toDateString()))->toDateString();
        if ($hasta < $desde) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        $estaciones = DB::table('configuracion_impresoras')->where('id_empresa_negocio', $sucursal)->where('activo', 1)->orderBy('descripcion')->get(['Id', 'descripcion']);
        $estacion = (int) $request->get('estacion') ?: null;
        if ($estacion && ! $estaciones->contains('Id', $estacion)) {
            $estacion = null;
        }

        return view('empresas.cocina.tiempos', TiemposCocina::datos($sucursal, $desde, $hasta, $estacion)
            + compact('desde', 'hasta', 'estaciones', 'estacion'));
    }

    public function prevision(Request $request): View
    {
        $this->autorizar('/cocina/que-preparar');
        $fecha = CarbonImmutable::parse($request->get('fecha', now()->addDay()->toDateString()))->startOfDay();

        return view('empresas.cocina.prevision', PrevisionCocina::para((int) Auth::user()->id_empresa_negocio, $fecha));
    }
}

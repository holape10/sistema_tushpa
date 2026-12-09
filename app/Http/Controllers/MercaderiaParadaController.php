<?php

namespace App\Http\Controllers;

use App\Models\Almacen;
use App\Support\Excel;
use App\Support\MercaderiaParada;
use App\Support\Unidades;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Reporte "Mercadería parada": productos con stock que no se venden hace tiempo y la plata que tienen metida */
class MercaderiaParadaController extends Controller
{
    /**
     * Filtros de la pantalla. Muestra costos y capital: el administrador, o quien tiene el reporte en su menú.
     *
     * @return array{dias: int, almacen: ?int, categoria: ?int, q: string, orden: string}
     */
    private function filtros(Request $request): array
    {
        $user = Auth::user();
        abort_unless($user->esAdmin() || $user->tieneModulo('/reportes/mercaderia-parada'), 403, 'No tienes acceso a este reporte.');
        $almacen = (int) $request->get('almacen') ?: null;
        // Solo un almacén de la propia sucursal
        if ($almacen && ! Almacen::where('id_almacen', $almacen)->where('id_empresa_negocio', $user->id_empresa_negocio)->exists()) {
            $almacen = null;
        }

        return [
            'dias' => in_array((int) $request->get('dias'), MercaderiaParada::DIAS, true) ? (int) $request->get('dias') : 60,
            'almacen' => $almacen,
            'categoria' => (int) $request->get('categoria') ?: null,
            'q' => trim((string) $request->get('q')),
            'orden' => $request->get('orden') === 'dias' ? 'dias' : 'valor',
        ];
    }

    private function datos(array $f): array
    {
        return MercaderiaParada::datos((int) Auth::user()->id_empresa_negocio, $f['dias'], $f['almacen'], $f['categoria'], $f['q'], $f['orden']);
    }

    public function index(Request $request): View
    {
        $f = $this->filtros($request);
        $sucursal = (int) Auth::user()->id_empresa_negocio;

        return view('empresas.reportes.mercaderia_parada', $this->datos($f) + [
            'filtros' => $f,
            'almacenes' => Almacen::where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->get(['id_almacen', 'descripcion']),
            'categorias' => DB::table('categorias')->where('id_empresa_negocio', $sucursal)->orderBy('cat_nom')->get(['cat_id', 'cat_nom']),
        ]);
    }

    public function excel(Request $request): BinaryFileResponse
    {
        $f = $this->filtros($request);
        $d = $this->datos($f);
        $fecha = fn (?string $v) => $v ? Carbon::parse($v)->format('d/m/Y') : 'Nunca';
        $filas = $d['productos']->map(fn ($p) => [
            $p->procod, $p->pronom, $p->cat_nom ?? '', $p->stock, Unidades::texto($p->stock, $p->umecod ?: 'NIU', $p->ume_equivalente, (float) $p->factor_equivalente),
            (float) $p->costo, $p->valor, (float) $p->propun, $fecha($p->ultima_venta), $p->dias ?? '', $fecha($p->ultimo_ingreso),
        ])->all();
        $filas[] = ['TOTAL', '', '', '', '', '', $d['capital'], '', '', '', ''];

        $ruta = (new Excel)->hoja('Mercadería parada', [
            ['Mercadería parada · sin vender '.$f['dias'].' días o más · al '.now()->format('d/m/Y')],
            ['Código', 'Producto', 'Categoría', 'Stock', 'Stock (unidad)', 'Costo S/', 'Valor al costo S/', 'Precio venta S/', 'Última venta', 'Días sin vender', 'Último ingreso'],
        ], $filas)->guardar();

        return response()->download($ruta, 'mercaderia_parada_'.now()->format('Ymd').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }
}

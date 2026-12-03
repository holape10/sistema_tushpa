<?php

namespace App\Http\Controllers;

use App\Jobs\RevisarBuzonSunat;
use App\Models\Empresa;
use App\Support\Bitacora;
use App\Support\Colas;
use App\Support\Estudio;
use App\Support\Sunat\BuzonSol;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * SUNAT › Buzón SUNAT: las notificaciones del Buzón SOL que el sistema leyó (en un estudio contable, las de todas sus
 * empresas juntas), si cada empresa se revisa y con qué usuario, y "Revisar ahora".
 */
class BuzonSunatController extends Controller
{
    /** @return list<string> RUC de las empresas que puede ver el usuario */
    private function rucs(): array
    {
        $user = Auth::user();
        abort_unless($user->tieneModulo('/sunat/buzon'), 403, 'No tienes acceso al Buzón SUNAT.');
        abort_unless(BuzonSol::disponible(), 404);

        return Estudio::activo() ? Estudio::empresas($user)->pluck('IdEmpresa')->map(fn ($r) => (string) $r)->all() : [(string) $user->IdEmpresa];
    }

    private function empresa(string $ruc): Empresa
    {
        abort_unless(in_array($ruc, $this->rucs(), true), 403, 'No tienes acceso a esa empresa.');

        return Empresa::findOrFail($ruc);
    }

    public function index(Request $request): View
    {
        $rucs = $this->rucs();
        $filtro = $request->get('ver', 'todas');
        $ruc = in_array($request->get('empresa'), $rucs, true) ? $request->get('empresa') : null;
        $empresas = Empresa::whereIn('IdEmpresa', $rucs)->orderBy('NomEmpresa')->get();
        $cliente = Tenancy::cliente();

        $notificaciones = DB::table('buzon_sunat as b')->join('empresa as e', 'e.IdEmpresa', '=', 'b.IdEmpresa')
            ->whereIn('b.IdEmpresa', $ruc ? [$ruc] : $rucs)
            ->when($filtro === 'nuevas', fn ($q) => $q->whereNull('b.visto_at'))
            ->when($filtro === 'urgentes', fn ($q) => $q->where('b.urgente', true))
            ->when(in_array($filtro, ['notificaciones', 'mensajes', 'sunafil'], true), fn ($q) => $q->where('b.buzon', mb_strtoupper($filtro)))
            // SUNAFIL apagado: lo que se hubiera leído de su casilla no se muestra
            ->when(! BuzonSol::conSunafil(), fn ($q) => $q->where('b.buzon', '!=', 'SUNAFIL'))
            ->orderByDesc('b.fecha')->orderByDesc('b.id')
            ->select('b.*', 'e.NomEmpresa')->paginate(50)->withQueryString();

        return view('empresas.sunat.buzon', [
            'empresas' => $empresas->map(fn (Empresa $e) => (object) ['ruc' => $e->IdEmpresa, 'nombre' => $e->NomEmpresa, 'activo' => (bool) $e->buzon_activo,
                'sunafil' => (bool) ($e->buzon_sunafil ?? false),
                'usuario' => $e->buzon_usuario, 'conClave' => BuzonSol::credenciales($e, $cliente) !== null]),
            'ultimas' => BuzonSol::ultimas($rucs), 'ultimasSunafil' => BuzonSol::ultimas($rucs, 'SUNAFIL'), 'conSunafil' => BuzonSol::conSunafil(),
            'sinVer' => DB::table('buzon_sunat')->whereIn('IdEmpresa', $rucs)->whereNull('visto_at')->count(),
            'notificaciones' => $notificaciones, 'filtro' => $filtro, 'ruc' => $ruc, 'variasEmpresas' => count($rucs) > 1,
            'puedeConfigurar' => Auth::user()->esAdmin(),
        ]);
    }

    /** Prender o apagar la revisión de una empresa y, opcional, su usuario SOL secundario solo para el buzón */
    public function guardar(Request $request, string $ruc): RedirectResponse
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el administrador configura el Buzón SUNAT.');
        $empresa = $this->empresa($ruc);
        $d = $request->validate([
            'activo' => 'boolean',
            'buzon_usuario' => 'nullable|string|min:3|max:20|regex:/^[A-Za-z0-9]+$/',
            'buzon_clave' => 'nullable|string|max:100',
            'quitar_secundario' => 'boolean',
        ], [], ['buzon_usuario' => 'usuario SOL secundario', 'buzon_clave' => 'clave del usuario secundario']);

        $empresa->buzon_activo = $request->boolean('activo');
        if (BuzonSol::conSunafil()) {
            $empresa->buzon_sunafil = $empresa->buzon_activo && $request->boolean('sunafil');
        }
        if ($request->boolean('quitar_secundario')) {
            $empresa->buzon_usuario = null;
            $empresa->buzon_clave = null;
        } elseif (! empty($d['buzon_usuario'])) {
            $empresa->buzon_usuario = mb_strtoupper($d['buzon_usuario']);
            if (! empty($d['buzon_clave'])) {
                $empresa->buzon_clave = $d['buzon_clave'];
            }
        }
        if ($empresa->buzon_activo && ! BuzonSol::credenciales($empresa, Tenancy::cliente())) {
            return back()->withInput()->withErrors(['buzon_usuario' => 'Esta empresa no tiene clave SOL guardada: escribe un usuario secundario y su clave.']);
        }
        $empresa->save();
        Bitacora::registrar('sunat.buzon', ($empresa->buzon_activo ? 'Activó' : 'Apagó').' la revisión del Buzón SUNAT de '.$empresa->NomEmpresa
            .($empresa->buzon_usuario ? ' (usuario secundario '.$empresa->buzon_usuario.')' : ''), null, ['alerta' => true]);

        return back()->with('success', $empresa->buzon_activo ? 'Listo: el sistema revisará este buzón tres veces al día.' : 'Revisión del buzón apagada.');
    }

    /** Revisar ahora: va a la cola (tarda alrededor de un minuto); sin trabajador de cola, se hace en el momento */
    public function revisar(string $ruc): JsonResponse
    {
        $this->empresa($ruc);
        set_time_limit(240);
        $antes = (int) DB::table('buzon_sunat_revisiones')->where('IdEmpresa', $ruc)->max('id');
        $enCola = Colas::despachar(new RevisarBuzonSunat(Tenancy::baseActual(), Tenancy::cliente()?->id, $ruc));
        if ($enCola) {
            return response()->json(['estado' => 'EN_COLA', 'texto' => 'Revisando en SUNAT…', 'nuevas' => 0], 202);
        }
        $r = DB::table('buzon_sunat_revisiones')->where('IdEmpresa', $ruc)->where('id', '>', $antes)->orderByDesc('id')->first();
        if (! $r) {
            return response()->json(['estado' => 'ERROR', 'texto' => 'Ya se está revisando este buzón.', 'nuevas' => 0], 422);
        }

        return response()->json(['estado' => $r->estado, 'texto' => BuzonSol::ESTADOS[$r->estado] ?? $r->estado, 'mensaje' => $r->mensaje, 'nuevas' => (int) $r->nuevas],
            in_array($r->estado, BuzonSol::LEIDO, true) ? 200 : 422);
    }

    /** Leer: abre la notificación en SUNAT (queda leída allá) y trae su contenido; va a la cola como "Revisar ahora" */
    public function leer(int $id): JsonResponse
    {
        $n = DB::table('buzon_sunat')->where('id', $id)->whereIn('IdEmpresa', $this->rucs())->first();
        abort_unless($n, 404);
        if ($n->leido_at) {
            return response()->json(['estado' => 'LEIDO']);
        }
        if (($n->buzon ?? '') === 'SUNAFIL') {
            return response()->json(['estado' => 'ERROR', 'texto' => 'Las de SUNAFIL se abren en su casilla electrónica.'], 422);
        }
        set_time_limit(300);
        DB::table('buzon_sunat')->where('id', $id)->update(['lectura' => 'EN_COLA', 'updated_at' => now()]);
        $enCola = Colas::despachar(new RevisarBuzonSunat(Tenancy::baseActual(), Tenancy::cliente()?->id, (string) $n->IdEmpresa, $id));
        $n = DB::table('buzon_sunat')->where('id', $id)->first();
        if ($enCola) {
            return response()->json(['estado' => 'EN_COLA', 'texto' => 'Abriendo en SUNAT…'], 202);
        }

        return $n->leido_at ? response()->json(['estado' => 'LEIDO']) : response()->json(['estado' => 'ERROR', 'texto' => $n->lectura ?: 'No se pudo abrir.'], 422);
    }

    /** Cómo va la lectura (la pantalla pregunta mientras está en la cola) */
    public function lectura(int $id): JsonResponse
    {
        $n = DB::table('buzon_sunat')->where('id', $id)->whereIn('IdEmpresa', $this->rucs())->first(['leido_at', 'lectura']);
        abort_unless($n, 404);

        return response()->json(['estado' => $n->leido_at ? 'LEIDO' : ($n->lectura === 'EN_COLA' ? 'EN_COLA' : 'ERROR'), 'texto' => $n->lectura]);
    }

    /** Un archivo de la notificación (el PDF de SUNAT o la captura), dentro del navegador */
    public function archivo(int $id, string $nombre)
    {
        $n = DB::table('buzon_sunat')->where('id', $id)->whereIn('IdEmpresa', $this->rucs())->first();
        abort_unless($n && in_array($nombre, json_decode((string) $n->archivos, true) ?: [], true), 404);
        $ruta = BuzonSol::carpeta($n).'/'.basename($nombre);
        abort_unless(Storage::disk('local')->exists($ruta), 404);

        return Storage::disk('local')->response($ruta, $nombre, [], 'inline');
    }

    /** Estudio contable: activar el buzón en todas sus empresas que ya tienen clave SOL */
    public function activarTodas(): RedirectResponse
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el administrador configura el Buzón SUNAT.');
        $cliente = Tenancy::cliente();
        $n = 0;
        foreach (Empresa::whereIn('IdEmpresa', $this->rucs())->where('buzon_activo', false)->get() as $e) {
            if (BuzonSol::credenciales($e, $cliente)) {
                $e->buzon_activo = true;
                $e->save();
                $n++;
            }
        }
        Bitacora::registrar('sunat.buzon', "Activó la revisión del Buzón SUNAT en {$n} empresa(s)", null, ['alerta' => true]);

        return back()->with('success', $n ? "Buzón activado en {$n} empresa(s)." : 'No hay más empresas con clave SOL para activar.');
    }

    /** Todas las que se ven en la pantalla (la empresa elegida o todas) quedan vistas */
    public function vistas(Request $request): RedirectResponse
    {
        $rucs = $this->rucs();
        $ruc = in_array($request->get('empresa'), $rucs, true) ? [$request->get('empresa')] : $rucs;
        $n = DB::table('buzon_sunat')->whereIn('IdEmpresa', $ruc)->whereNull('visto_at')->update(['visto_at' => now(), 'updated_at' => now()]);

        return back()->with('success', "{$n} notificación(es) marcadas como vistas.");
    }

    /** Marcar como vista (solo aquí: en SUNAT no se toca) */
    public function visto(Request $request, int $id): JsonResponse
    {
        $fila = DB::table('buzon_sunat')->where('id', $id)->whereIn('IdEmpresa', $this->rucs())->first();
        abort_unless($fila, 404);
        DB::table('buzon_sunat')->where('id', $id)->update(['visto_at' => $request->boolean('visto', true) ? now() : null, 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }
}

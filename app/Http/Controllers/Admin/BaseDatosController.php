<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Central\Cliente;
use App\Support\Asistente\AsistenteSql;
use App\Support\EdicionBd;
use App\Support\EdicionTabla;
use App\Support\Excel;
use App\Support\ExploradorBd;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Explorador de bases (solo el dueño), simple: tablas, filas con búsqueda y un solo cuadro de SQL. Las consultas de lectura
 * muestran sus filas (o un Excel); los cambios (UPDATE, DELETE, INSERT) se ejecutan directo después de poner una SEGUNDA
 * clave, que queda abierta un rato. Un asistente IA escribe la consulta por ti.
 */
class BaseDatosController extends Controller
{
    private function autorizar(): void
    {
        $yo = Auth::guard('superadmin')->user();
        // El dueño, o quien tiene el permiso de Base de datos (por ejemplo el experto de una marca: solo ve sus empresas)
        abort_unless((bool) $yo->es_dueno || (bool) ($yo->puede_base_datos ?? false), 403, 'No tienes permiso para usar la Base de datos.');
    }

    private function yo(): object
    {
        return Auth::guard('superadmin')->user();
    }

    /** ¿Está abierto el modo edición? (lo abre la segunda clave por unos minutos, solo para este usuario) */
    private function edicionActiva(Request $request): bool
    {
        $e = $request->session()->get('bd_edicion');

        return is_array($e) && (int) ($e['id'] ?? 0) === (int) $this->yo()->id && (int) ($e['hasta'] ?? 0) > now()->timestamp;
    }

    public function index(Request $request)
    {
        $this->autorizar();

        return $this->pantalla($request);
    }

    /**
     * Un solo cuadro: una consulta de lectura muestra sus filas (con «excel» las descarga, hasta 5 000); un UPDATE, DELETE,
     * INSERT o REPLACE se ejecuta de una vez si la segunda clave está puesta.
     */
    public function consulta(Request $request)
    {
        $this->autorizar();
        $d = $request->validate(['base' => 'required|string|max:64', 'sql' => 'required|string|max:20000']);
        $base = ExploradorBd::base($d['base'], $this->yo());
        abort_unless($base, 404, 'Esa base no existe.');
        // Queda anotado quién consultó qué (es la base de un cliente)
        Log::info('Explorador de bases', ['usuario' => $this->yo()->email, 'base' => $base, 'sql' => mb_substr($d['sql'], 0, 1000)]);

        if (preg_match('/^\s*(update|delete|insert|replace)\b/i', $d['sql'])) {
            if (! $this->edicionActiva($request)) {
                return $this->pantalla($request, ['error' => 'Para cambiar datos pon primero tu segunda clave (arriba).']);
            }
            try {
                $filas = EdicionBd::ejecutar($base, $d['sql'], $this->yo(), $request->ip());
            } catch (\InvalidArgumentException $e) {
                return $this->pantalla($request, ['error' => $e->getMessage()]);
            }

            return $this->pantalla($request, ['okCambio' => 'Listo: '.number_format($filas).' fila(s) cambiada(s).']);
        }

        try {
            $resultado = ExploradorBd::consultar($base, $d['sql'], $request->boolean('excel') ? ExploradorBd::FILAS_EXCEL : ExploradorBd::FILAS_PANTALLA);
        } catch (\InvalidArgumentException $e) {
            return $this->pantalla($request, ['error' => $e->getMessage()]);
        }
        if ($request->boolean('excel')) {
            $titulos = array_keys($resultado['filas'][0] ?? ['(sin filas)' => '']);
            $filas = array_map(fn ($f) => array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), array_values($f)), $resultado['filas']);
            $ruta = (new Excel)->hoja('Consulta', $titulos, $filas)->guardar();

            return response()->download($ruta, 'consulta_'.$base.'_'.now()->format('Ymd_His').'.xlsx')->deleteFileAfterSend();
        }

        return $this->pantalla($request, ['resultado' => $resultado,
            'resultadoEditable' => ExploradorBd::editableDeConsulta($base, $d['sql'], $resultado)]);
    }

    /**
     * Edición en la tabla: las celdas cambiadas, las filas borradas (➖) y las nuevas (➕), aplicadas juntas o ninguna
     * (EdicionTabla). Pide la segunda clave abierta, igual que una orden SQL.
     */
    public function tabla(Request $request): JsonResponse
    {
        $this->autorizar();
        $d = $request->validate(['base' => 'required|string|max:64', 'tabla' => 'required|string|max:64',
            'editar' => 'nullable|array', 'editar.*.llave' => 'required|array', 'editar.*.antes' => 'present|array', 'editar.*.valores' => 'required|array|min:1',
            'borrar' => 'nullable|array', 'borrar.*.llave' => 'required|array',
            'agregar' => 'nullable|array', 'agregar.*' => 'array']);
        $base = ExploradorBd::base($d['base'], $this->yo());
        if (! $base) {
            return response()->json(['ok' => false, 'mensaje' => 'Esa base no existe.'], 404);
        }
        if (! $this->edicionActiva($request)) {
            return response()->json(['ok' => false, 'mensaje' => 'Se cerró la edición: vuelve a poner tu segunda clave (arriba).'], 423);
        }
        try {
            $r = EdicionTabla::aplicar($base, $d['tabla'], $request->only(['editar', 'borrar', 'agregar']), $this->yo(), $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'mensaje' => 'Listo: '.$r['editadas'].' fila(s) editada(s), '.$r['borradas'].' borrada(s) y '.$r['agregadas'].' agregada(s).'] + $r);
    }

    /** El asistente IA sugiere la consulta (no ejecuta nada) */
    public function ia(Request $request)
    {
        $this->autorizar();
        $d = $request->validate(['base' => 'required|string|max:64', 'pregunta' => 'required|string|max:2000']);
        abort_unless(ExploradorBd::base($d['base'], $this->yo()), 404, 'Esa base no existe.');
        try {
            $r = AsistenteSql::sugerir($d['base'], (string) $this->yo()->email, $d['pregunta']);
        } catch (\RuntimeException $e) {
            return $this->pantalla($request, ['errorIa' => $e->getMessage(), 'pregunta' => $d['pregunta']]);
        }

        return $this->pantalla($request, ['respuestaIa' => $r['respuesta'], 'pregunta' => $d['pregunta']]);
    }

    /** Crea o cambia la segunda clave (pide la clave con que entró al panel, o la segunda clave actual) */
    public function clave(Request $request): RedirectResponse
    {
        $this->autorizar();
        $yo = $this->yo();
        $d = $request->validate(['actual' => 'required|string', 'nueva' => 'required|string|min:6'], [],
            ['actual' => 'clave actual', 'nueva' => 'segunda clave']);
        $valida = $yo->clave_bd ? Hash::check($d['actual'], $yo->clave_bd) : Hash::check($d['actual'], $yo->password);
        if (! $valida) {
            return $this->volver($request)->withErrors(['actual' => $yo->clave_bd ? 'La segunda clave actual no es correcta.' : 'Esa no es tu clave del panel.']);
        }
        if (Hash::check($d['nueva'], $yo->password)) {
            return $this->volver($request)->withErrors(['nueva' => 'La segunda clave debe ser distinta a la del panel.']);
        }
        DB::connection('central')->table('superadmins')->where('id', $yo->id)->update(['clave_bd' => Hash::make($d['nueva'])]);
        $request->session()->forget('bd_edicion');

        return $this->volver($request)->with('ok', 'Segunda clave guardada.');
    }

    /** Abre el modo edición por unos minutos con la segunda clave */
    public function desbloquear(Request $request): RedirectResponse
    {
        $this->autorizar();
        $yo = $this->yo();
        $d = $request->validate(['clave_bd' => 'required|string']);
        if (! $yo->clave_bd || ! Hash::check($d['clave_bd'], $yo->clave_bd)) {
            Log::warning('Explorador de bases: segunda clave incorrecta', ['usuario' => $yo->email, 'ip' => $request->ip()]);

            return $this->volver($request)->withErrors(['clave_bd' => 'Segunda clave incorrecta.']);
        }
        $request->session()->put('bd_edicion', ['id' => $yo->id, 'hasta' => now()->addMinutes(EdicionBd::MINUTOS)->timestamp]);

        return $this->volver($request)->with('ok', 'Listo: ya puedes cambiar datos por '.EdicionBd::MINUTOS.' minutos.');
    }

    public function bloquear(Request $request): RedirectResponse
    {
        $this->autorizar();
        $request->session()->forget('bd_edicion');

        return $this->volver($request)->with('ok', 'Cerrado: otra vez solo lectura.');
    }

    /** Vuelve al explorador en la misma base (no a la página anterior: puede ser el resultado de un POST) */
    private function volver(Request $request): RedirectResponse
    {
        return redirect()->route('admin.basedatos.index', array_filter(['base' => ExploradorBd::base($request->input('base'), $this->yo())]));
    }

    /** @return array<string, string> base => «nombre · RUC · subdominio · base» de las bases de empresas */
    private function etiquetas(): array
    {
        $res = [];
        foreach (Cliente::where('estado', '!=', 'ELIMINADO')->get() as $c) {
            $res[$c->base_datos] = ($c->nombre_comercial ?: $c->razon_social).' · '.$c->ruc.' · '.$c->host();
        }

        return $res;
    }

    private function pantalla(Request $request, array $extra = [])
    {
        $base = ExploradorBd::base($request->input('base'), $this->yo());
        $tabla = $base ? (string) $request->input('tabla', '') : '';
        $vista = null;
        $errorTabla = null;
        if ($base && $tabla !== '' && ! array_intersect_key($extra, array_flip(['resultado', 'error', 'respuestaIa', 'errorIa', 'okCambio']))) {
            try {
                $vista = ExploradorBd::ver($base, $tabla, $request->input('q'), (int) $request->input('pagina', 1));
            } catch (\Throwable $e) {
                $errorTabla = $e instanceof \InvalidArgumentException ? $e->getMessage() : 'No se pudo leer la tabla (¿demoró más de 8 segundos? prueba con una búsqueda más precisa).';
            }
        }
        $sesion = $request->session()->get('bd_edicion');

        return view('admin.basedatos', $extra + [
            'bases' => ExploradorBd::bases($this->yo()), 'etiquetas' => $this->etiquetas(), 'base' => $base, 'tablas' => $base ? ExploradorBd::tablas($base) : collect(),
            'tabla' => $tabla, 'vista' => $vista, 'errorTabla' => $errorTabla, 'q' => (string) $request->input('q', ''),
            'pagina' => max(1, (int) $request->input('pagina', 1)), 'sql' => (string) $request->input('sql', ''),
            'resultado' => $extra['resultado'] ?? null, 'resultadoEditable' => $extra['resultadoEditable'] ?? null, 'error' => $extra['error'] ?? null,
            'tieneClave' => (bool) $this->yo()->clave_bd, 'edicion' => $this->edicionActiva($request) ? (int) $sesion['hasta'] : null,
        ]);
    }
}

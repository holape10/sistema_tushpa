<?php

namespace App\Http\Controllers;

use App\Support\Impresion\Impresion;
use App\Support\Impresion\PlantillaTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ImpresionController extends Controller
{
    private function sucursal(): int
    {
        return (int) Auth::user()->id_empresa_negocio;
    }

    private function soloAdmin(): void
    {
        abort_unless(Auth::user()->esAdmin(), 403, 'Solo el Administrador configura las impresoras.');
    }

    // ------------------------------------------------------------------ impresión desde las pantallas

    /** Comprobante: imprime directo si el agente está conectado; si no, la pantalla usa la impresión del navegador */
    public function comprobante(Request $request, $id)
    {
        $cab = DB::table('cpe_cabecera')->where('IdCpe_cabecera', $id)->where('id_empresa_negocio', $this->sucursal())->first();
        abort_unless($cab, 404);

        // Reimpresión (Panel de Ventas): una sola copia
        $ok = Impresion::comprobante((int) $id, false, $request->boolean('reimpresion') ? 1 : null);

        return response()->json(['directa' => $ok, 'mensaje' => $ok ? $this->enviado() : $this->motivoNoDirecta()]);
    }

    public function precuenta($pedId)
    {
        abort_unless(DB::table('pedidos')->where('ped_id', $pedId)->where('id_empresa_negocio', $this->sucursal())->exists(), 404);
        $ok = Impresion::precuenta((int) $pedId);

        return response()->json(['directa' => $ok, 'mensaje' => $ok ? 'Precuenta: '.mb_strtolower($this->enviado()) : $this->motivoNoDirecta()]);
    }

    /** Con impresora configurada todo va al agente; si está apagado queda en cola y sale apenas se conecte */
    private function enviado(): string
    {
        return Impresion::agenteConectado($this->sucursal()) ? 'Enviado a la impresora.'
            : 'En cola: el agente de impresión no está conectado, se imprimirá apenas se conecte.';
    }

    private function motivoNoDirecta(): string
    {
        return 'No hay impresoras configuradas: se usará la impresión del navegador.';
    }

    // ------------------------------------------------------------------ configuración (admin)

    public function index()
    {
        $this->soloAdmin();
        $sucursal = $this->sucursal();

        return view('empresas.impresion.index', [
            'impresoras' => DB::table('configuracion_impresoras')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->orderBy('Id')->get(),
            'negocio' => DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first(),
            'conectado' => Impresion::agenteConectado($sucursal),
            'agentes' => DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)->where('contacto', '>=', now()->subDays(7))->orderBy('pc')->get(),
            'equipoActual' => Impresion::equipo($sucursal)?->pc,
            'cola' => DB::table('cola_impresion')->where('id_empresa_negocio', $sucursal)->orderByDesc('id')->limit(25)
                ->get(['id', 'impresora', 'tipo', 'referencia', 'estado', 'intentos', 'error', 'creado', 'impreso']),
            'categorias' => DB::table('categorias')->where('id_empresa_negocio', $sucursal)->orderBy('cat_nom')->get(['cat_id', 'cat_nom', 'impresora', 'impresora2']),
            'usuarios' => DB::table('users')->where('id_empresa_negocio', $sucursal)->where('estusu', 1)->orderBy('apeusu')->get(['IdUsuario', 'apeusu', 'terminal', 'impresora_barra']),
            // Varias barras con su almacén: cada PC de caja descuenta del suyo
            'almacenes' => DB::table('almacenes')->where('id_empresa_negocio', $sucursal)->orderByDesc('predeterminado')->orderBy('descripcion')->get(['id_almacen', 'descripcion', 'predeterminado']),
        ]);
    }

    private function datosImpresora(Request $request): array
    {
        $d = $request->validate([
            'descripcion' => 'required|string|max:30',
            'tip_conex_imp' => 'required|in:COMPARTIDO,RED,WINDOWS',
            'ruta' => ['required', 'string', 'max:100', $request->tip_conex_imp === 'RED'
                ? 'regex:/^[\w.\-]+(:\d{2,5})?$/' : 'regex:/^[^"<>|*?]+$/'],
            'columnas' => 'required|integer|in:32,42,48',
            'diseno' => 'nullable|in:CLASICO,MODERNO,COMPACTO,EN_LINEA,PERSONALIZADO',
            'predeterminado' => 'nullable|boolean',
            'abrir_cajon' => 'nullable|boolean',
            'sonar_comanda' => 'nullable|boolean',
            'letra_invertida' => 'nullable|boolean',
            'activo' => 'nullable|boolean',
        ], ['ruta.regex' => 'Para RED escribe la IP (ej. 192.168.1.50 o 192.168.1.50:9100); para COMPARTIDO el nombre con el que compartiste la impresora; para A4 el nombre de la impresora en Windows.'],
            ['descripcion' => 'Nombre', 'ruta' => 'Ruta / IP', 'tip_conex_imp' => 'Conexión']);

        return [
            'descripcion' => mb_strtoupper(trim($d['descripcion'])), 'tip_conex_imp' => $d['tip_conex_imp'], 'ruta' => trim($d['ruta']),
            'columnas' => (int) $d['columnas'], 'diseno' => $d['diseno'] ?? 'CLASICO', 'predeterminado' => (int) $request->boolean('predeterminado'),
        ] + (Schema::hasColumn('configuracion_impresoras', 'sonar_comanda') ? ['sonar_comanda' => (int) $request->boolean('sonar_comanda')] : []) + [
            'abrir_cajon' => (int) $request->boolean('abrir_cajon'), 'letra_invertida' => (int) $request->boolean('letra_invertida'), 'activo' => (int) $request->boolean('activo', true),
        ];
    }

    public function guardarImpresora(Request $request, $id = null)
    {
        $this->soloAdmin();
        $sucursal = $this->sucursal();
        $datos = $this->datosImpresora($request);

        DB::transaction(function () use ($datos, $id, $sucursal) {
            // Solo una predeterminada por sucursal
            if ($datos['predeterminado']) {
                DB::table('configuracion_impresoras')->where('id_empresa_negocio', $sucursal)->update(['predeterminado' => 0]);
            }
            if ($id) {
                DB::table('configuracion_impresoras')->where('Id', $id)->where('id_empresa_negocio', $sucursal)->update($datos);
            } else {
                DB::table('configuracion_impresoras')->insert($datos + ['id_empresa_negocio' => $sucursal, 'IdEmpresa' => Auth::user()->IdEmpresa]);
            }
        });

        return redirect()->route('impresion.index')->with('success', 'Impresora '.$datos['descripcion'].' guardada.');
    }

    // ------------------------------------------------------------------ diseño del ticket y vista previa

    /** Últimos comprobantes de la sucursal para la vista previa: tipo => IdCpe_cabecera */
    private function ejemplos(): array
    {
        $res = [];
        foreach (['03' => 'Boleta', '01' => 'Factura', '13' => 'Nota de venta'] as $tipo => $nombre) {
            if ($id = DB::table('cpe_cabecera')->where('id_empresa_negocio', $this->sucursal())->where('tdocod', $tipo)->whereNull('ccabaj')->max('IdCpe_cabecera')) {
                $res[$tipo] = ['id' => (int) $id, 'nombre' => $nombre];
            }
        }

        return $res;
    }

    /** Pantalla para armar el ticket (diseño personalizado) y ver cómo queda cualquier diseño, sin imprimir */
    public function diseno($id)
    {
        $this->soloAdmin();
        $imp = DB::table('configuracion_impresoras')->where('Id', $id)->where('id_empresa_negocio', $this->sucursal())->first();
        abort_unless($imp, 404);
        // Impresora A4: el diseño es el de la hoja A4 de la sucursal (Moderno o Simple), con la hoja de ejemplo al lado
        if ($imp->tip_conex_imp === 'WINDOWS') {
            return view('empresas.impresion.diseno_a4', ['imp' => $imp, 'ejemplos' => $this->ejemplos(),
                'disenoA4' => DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal())->value('diseno_a4') ?: 'MODERNO']);
        }

        return view('empresas.impresion.diseno', ['imp' => $imp, 'plantilla' => PlantillaTicket::leer($imp->plantilla ?? null), 'ejemplos' => $this->ejemplos()]);
    }

    public function guardarDiseno(Request $request, $id)
    {
        $this->soloAdmin();
        $d = $request->validate(['diseno' => 'required|in:CLASICO,MODERNO,COMPACTO,EN_LINEA,PERSONALIZADO', 'columnas' => 'required|integer|in:32,42,48',
            'plantilla' => 'nullable|string|max:20000']);
        $hecho = DB::table('configuracion_impresoras')->where('Id', $id)->where('id_empresa_negocio', $this->sucursal())->update([
            'diseno' => $d['diseno'], 'columnas' => (int) $d['columnas'],
            'plantilla' => json_encode(PlantillaTicket::leer($d['plantilla'] ?? null), JSON_UNESCAPED_UNICODE),
        ]);
        abort_unless($hecho !== false, 404);

        return redirect()->route('impresion.diseno', $id)->with('success', 'Diseño del ticket guardado.');
    }

    /** Diseño de la hoja A4 de la sucursal (el mismo que se elige en Editar sucursal) */
    public function guardarDisenoA4(Request $request, $id)
    {
        $this->soloAdmin();
        $d = $request->validate(['diseno_a4' => 'required|in:MODERNO,SIMPLE']);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal())->update(['diseno_a4' => $d['diseno_a4']]);

        return redirect()->route('impresion.diseno', $id)->with('success', 'Diseño A4 guardado.');
    }

    /** La vista previa del ticket con el diseño que se está armando (no se guarda ni se imprime nada) */
    public function vista(Request $request, $id)
    {
        $this->soloAdmin();
        $d = $request->validate(['diseno' => 'required|in:CLASICO,MODERNO,COMPACTO,EN_LINEA,PERSONALIZADO', 'columnas' => 'required|integer|in:32,42,48',
            'plantilla' => 'nullable|array|max:60', 'ejemplo' => 'nullable|integer']);
        $imp = DB::table('configuracion_impresoras')->where('Id', $id)->where('id_empresa_negocio', $this->sucursal())->first();
        abort_unless($imp, 404);
        $ejemplos = collect($this->ejemplos())->pluck('id')->all();
        $cpe = in_array((int) ($d['ejemplo'] ?? 0), $ejemplos, true) ? (int) $d['ejemplo'] : ($ejemplos[0] ?? null);
        $cab = $cpe ? DB::table('cpe_cabecera')->where('IdCpe_cabecera', $cpe)->first() : null;
        if (! $cab) {
            return response()->json(['html' => '<p class="p-6 text-center text-sm text-gray-500">Haz una venta en esta sucursal para ver la vista previa con un comprobante real.</p>']);
        }
        $prueba = (object) array_merge((array) $imp, ['diseno' => $d['diseno'], 'columnas' => (int) $d['columnas'],
            'plantilla' => PlantillaTicket::leer($d['plantilla'] ?? null)]);

        return response()->json(['html' => view('empresas.impresion._vista', ['lineas' => Impresion::vistaPrevia($cab, $prueba), 'columnas' => (int) $d['columnas']])->render()]);
    }

    public function eliminarImpresora($id)
    {
        $this->soloAdmin();
        $sucursal = $this->sucursal();
        DB::table('configuracion_impresoras')->where('Id', $id)->where('id_empresa_negocio', $sucursal)->delete();
        DB::table('categorias')->where('id_empresa_negocio', $sucursal)->where('impresora', $id)->update(['impresora' => null]);
        DB::table('categorias')->where('id_empresa_negocio', $sucursal)->where('impresora2', $id)->update(['impresora2' => null]);
        DB::table('users')->where('id_empresa_negocio', $sucursal)->where('terminal', $id)->update(['terminal' => null]);
        DB::table('users')->where('id_empresa_negocio', $sucursal)->where('impresora_barra', $id)->update(['impresora_barra' => null]);
        DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)->where('impresora_caja', $id)->update(['impresora_caja' => null]);
        DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)->where('impresora_barra', $id)->update(['impresora_barra' => null]);

        return back()->with('success', 'Impresora eliminada.');
    }

    public function prueba($id)
    {
        $this->soloAdmin();
        $imp = Impresion::impresora((int) $id, $this->sucursal());
        abort_unless($imp, 404);
        Impresion::prueba($imp);
        $aviso = Impresion::agenteConectado($this->sucursal()) ? '' : ' (el agente no está conectado: se imprimirá cuando se conecte)';

        return back()->with('success', 'Prueba enviada a '.$imp->descripcion.$aviso.'.');
    }

    /** Manda solo el pitido (y un papelito) para saber si esa ticketera suena */
    public function pruebaSonido($id)
    {
        $this->soloAdmin();
        $imp = Impresion::impresora((int) $id, $this->sucursal());
        abort_unless($imp && $imp->tip_conex_imp !== 'WINDOWS', 404);
        Impresion::pruebaSonido($imp);

        return back()->with('success', 'Prueba de sonido enviada a '.$imp->descripcion.'.');
    }

    /** Cuántas copias salen de cada comanda y de cada comprobante */
    public function copias(Request $request)
    {
        $this->soloAdmin();
        $d = $request->validate(['copias_comanda' => 'required|integer|between:1,5', 'copias_comprobante' => 'required|integer|between:1,5']);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $this->sucursal())->update($d + [
            'comanda_al_cobrar' => $request->boolean('comanda_al_cobrar'), 'exigir_operacion' => $request->boolean('exigir_operacion'), 'nombre_corto' => $request->boolean('nombre_corto'),
        ]);

        return back()->with('success', "Guardado: comandas {$d['copias_comanda']} copia(s), comprobantes {$d['copias_comprobante']} copia(s).");
    }

    /**
     * "Esta PC es CAJA01": el navegador lo recuerda (cookie de 5 años) y lo que se cobra aquí sale en las impresoras de
     * esa PC. Vacío = este navegador no es una caja (usa la impresora del usuario).
     */
    public function equipo(Request $request)
    {
        abort_unless(Auth::user()->esAdminOCaja(), 403);
        $pc = mb_strtoupper(trim((string) $request->input('pc', '')));
        if ($pc === '') {
            Cookie::queue(Cookie::forget(Impresion::COOKIE_EQUIPO));

            return back()->with('success', 'Este navegador ya no está asignado a ninguna caja.');
        }
        abort_unless(Impresion::equipos($this->sucursal())->contains('pc', $pc), 422, 'Esa PC no tiene impresoras asignadas.');
        Cookie::queue(Impresion::COOKIE_EQUIPO, $pc, 60 * 24 * 365 * 5);

        return back()->with('success', "Listo: en este navegador los comprobantes y comandas saldrán en las impresoras de {$pc}.");
    }

    /** Qué impresora usa cada categoría (cocina/bar), cada PC de caja y cada usuario (caja) */
    public function asignaciones(Request $request)
    {
        $this->soloAdmin();
        $sucursal = $this->sucursal();
        $validas = DB::table('configuracion_impresoras')->where('id_empresa_negocio', $sucursal)->pluck('Id')->map(fn ($v) => (int) $v)->all();
        $limpiar = fn ($v) => in_array((int) $v, $validas, true) ? (int) $v : null;

        $copias = (array) $request->input('categoria2', []);
        foreach ((array) $request->input('categoria', []) as $cat => $imp) {
            $principal = $limpiar($imp);
            $segunda = $limpiar($copias[$cat] ?? null);
            DB::table('categorias')->where('cat_id', $cat)->where('id_empresa_negocio', $sucursal)->update([
                'impresora' => $principal, 'impresora2' => $principal && $segunda !== $principal ? $segunda : null,
            ]);
        }
        $barrasEquipo = (array) $request->input('equipo_barra', []);
        $almacenesEquipo = (array) $request->input('equipo_almacen', []);
        $almacenes = DB::table('almacenes')->where('id_empresa_negocio', $sucursal)->pluck('id_almacen')->map(fn ($v) => (int) $v)->all();
        foreach ((array) $request->input('equipo_caja', []) as $pc => $imp) {
            $almacen = (int) ($almacenesEquipo[$pc] ?? 0);
            DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)->where('pc', $pc)->update([
                'impresora_caja' => $limpiar($imp), 'impresora_barra' => $limpiar($barrasEquipo[$pc] ?? null),
                'id_almacen' => in_array($almacen, $almacenes, true) ? $almacen : null,
            ]);
        }
        $barras = (array) $request->input('barra', []);
        foreach ((array) $request->input('usuario', []) as $usu => $imp) {
            DB::table('users')->where('IdUsuario', $usu)->where('id_empresa_negocio', $sucursal)
                ->update(['terminal' => $limpiar($imp), 'impresora_barra' => $limpiar($barras[$usu] ?? null)]);
        }

        return back()->with('success', 'Asignaciones guardadas.');
    }

    public function reintentar($id)
    {
        $this->soloAdmin();
        // Solo trabajos con error o sin confirmar (los impresos ya no guardan su contenido)
        DB::table('cola_impresion')->where('id', $id)->where('id_empresa_negocio', $this->sucursal())
            ->whereIn('estado', [1, 9])->whereNotNull('contenido')
            ->update(['estado' => 0, 'intentos' => 0, 'error' => null, 'entregado' => null]);

        return back()->with('success', 'Trabajo enviado otra vez a la cola.');
    }

    /**
     * Agente con una clave NUEVA (el agente anterior de esta sucursal deja de funcionar).
     *  - completo: ZIP con worker.php, config.ini de esta sucursal, iniciar.bat, invisible.vbs y LEEME.txt
     *  - clave:    solo el bloque para agregar al config.ini de una PC que ya tiene el agente (varias empresas en una PC)
     */
    /** Instalador (.exe) del agente: lo sube el dueño en el panel admin; es el mismo para todas las empresas */
    public static function rutaInstalador(): string
    {
        return storage_path('app/agente/Instalar_Agente_TUSHPA.exe');
    }

    /**
     * Genera una clave nueva para la sucursal (la anterior deja de servir) y devuelve el bloque que va en config.ini.
     * Así cada instalación o descarga deja una sola clave válida.
     */
    private function bloqueClave(int $sucursal, bool $nueva = false): array
    {
        $token = $nueva ? null : self::claveVigente($sucursal);
        if (! $token) {
            $token = Str::random(48);
            DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->update([
                'token_impresion' => hash('sha256', $token), 'token_impresion_cifrado' => Crypt::encryptString($token),
            ]);
        }

        $negocio = DB::table('empresa_negocios as n')->join('empresa as e', 'e.IdEmpresa', '=', 'n.IdEmpresa')
            ->where('n.id_empresa_negocio', $sucursal)->first(['n.nombre_comercial', 'e.NomEmpresa', 'e.IdEmpresa']);
        $nombre = trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', (string) ($negocio->nombre_comercial ?: $negocio->NomEmpresa))) ?: 'SUCURSAL';
        $seccion = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $negocio->IdEmpresa.'_'.$sucursal));
        $bloque = "[{$seccion}]\r\n; {$nombre}\r\ntipo = nuevo\r\nservidor = \"".rtrim(url('/'), '/')."\"\r\ntoken = \"{$token}\"\r\n";

        return [$seccion, $bloque];
    }

    /** La clave actual de la sucursal (para instalar otra PC con la misma); null si no hay o no se puede leer */
    private static function claveVigente(int $sucursal): ?string
    {
        $n = DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)->first(['token_impresion', 'token_impresion_cifrado']);
        try {
            $token = $n && $n->token_impresion_cifrado ? Crypt::decryptString($n->token_impresion_cifrado) : null;
        } catch (\Throwable) {
            return null;
        }

        return $token && hash_equals((string) $n->token_impresion, hash('sha256', $token)) ? $token : null;
    }

    public function descargarAgente(Request $request)
    {
        $this->soloAdmin();
        $sucursal = $this->sucursal();
        // "Clave nueva": las PCs con la clave anterior dejan de imprimir (por ejemplo, si se perdió una PC)
        if ($request->boolean('nueva')) {
            $this->bloqueClave($sucursal, true);
        }

        // Instalador: el nombre del .exe lleva esta dirección y un código de un solo uso; al instalarse lo canjea por la clave
        if ($request->input('modo') === 'instalador') {
            if (! is_file(self::rutaInstalador())) {
                return back()->with('error', 'El instalador aún no está disponible. Usa "Descargar agente (ZIP)" o escríbenos a soporte.');
            }
            $codigo = $this->codigoInstalacion($sucursal);

            return response()->download(self::rutaInstalador(), 'Instalar_Agente_TUSHPA@'.$request->getHost().'@'.$codigo.'.exe',
                ['Content-Type' => 'application/octet-stream']);
        }

        [$seccion, $bloque] = $this->bloqueClave($sucursal);

        if ($request->input('modo') === 'clave') {
            return response($bloque, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="agregar-al-config-'.$seccion.'.txt"',
            ]);
        }

        $carpeta = resource_path('stubs/agente');
        $zipRuta = tempnam(sys_get_temp_dir(), 'agente');
        $zip = new \ZipArchive;
        $zip->open($zipRuta, \ZipArchive::OVERWRITE);
        $zip->addFile($carpeta.'/worker.php', 'worker.php');
        $zip->addFromString('config.ini', str_replace('__SISTEMAS__', $bloque, file_get_contents($carpeta.'/config.ini')));
        foreach (['iniciar.bat', 'invisible.vbs', 'LEEME.txt'] as $archivo) {
            $zip->addFile($carpeta.'/'.$archivo, $archivo);
        }
        $zip->close();

        return response()->download($zipRuta, 'agente-impresion.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Código de instalación de un solo uso (vale 3 días). Sin letras que se confundan (0/O, 1/I) */
    private function codigoInstalacion(int $sucursal): string
    {
        $alfabeto = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $codigo = '';
            for ($i = 0; $i < 10; $i++) {
                $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            }
        } while (DB::table('agente_codigos')->where('codigo', $codigo)->exists());
        DB::table('agente_codigos')->insert(['codigo' => $codigo, 'id_empresa_negocio' => $sucursal, 'expira' => now()->addDays(3),
            'created_at' => now(), 'updated_at' => now()]);

        return $codigo;
    }

    /** Código para escribir a mano en el instalador (si el .exe se renombró): dirección@código */
    public function codigoAgente()
    {
        $this->soloAdmin();

        return response()->json(['codigo' => request()->getHost().'@'.$this->codigoInstalacion($this->sucursal())]);
    }

    /**
     * Comando de PowerShell que descarga el instalador desde este servidor y lo ejecuta, con el nombre que lleva la
     * dirección y un código de un solo uso. Al no bajarse con el navegador, no salen los avisos de Chrome ni de Windows.
     */
    public function comandoAgente()
    {
        $this->soloAdmin();
        abort_unless(is_file(self::rutaInstalador()), 404, 'El instalador aún no está disponible.');
        $archivo = 'Instalar_Agente_TUSHPA@'.request()->getHost().'@'.$this->codigoInstalacion($this->sucursal()).'.exe';
        $comando = "[Net.ServicePointManager]::SecurityProtocol = 'Tls12'; \$f = \"\$env:TEMP\\{$archivo}\"; "
            ."Invoke-WebRequest -UseBasicParsing '".route('impresion.agente.exe')."' -OutFile \$f; Start-Process \$f -Wait";

        return response()->json(['comando' => $comando]);
    }

    /** El instalador (.exe) sin sesión, para el comando de PowerShell. Es el mismo para todas las empresas y no lleva claves */
    public function instaladorExe()
    {
        abort_unless(is_file(self::rutaInstalador()), 404);

        return response()->download(self::rutaInstalador(), 'Instalar_Agente_TUSHPA.exe', ['Content-Type' => 'application/octet-stream']);
    }

    /**
     * El instalador canjea su código por el bloque de config.ini (con una clave nueva). Sin sesión; el código es de un
     * solo uso y vence a los 3 días.
     */
    public function instalarAgente(Request $request, string $codigo)
    {
        $fila = DB::table('agente_codigos')->where('codigo', strtoupper($codigo))->first();
        if (! $fila || $fila->usado || now()->greaterThan($fila->expira)) {
            return response("Codigo no valido o vencido. Descarga de nuevo el instalador desde el sistema (Impresoras).\r\n", 404,
                ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        DB::table('agente_codigos')->where('id', $fila->id)->update(['usado' => now(), 'usado_ip' => $request->ip(), 'updated_at' => now()]);
        [, $bloque] = $this->bloqueClave((int) $fila->id_empresa_negocio);

        return response($bloque, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    // ------------------------------------------------------------------ API del agente (sin sesión, con token)

    /** PC de una impresora compartida ("CAJA02/CPE2", "\\\\CAJA02\\CPE2"); null si es de red, A4 local o sin PC */
    public static function pcDeRuta(string $ruta, string $conexion): ?string
    {
        if ($conexion === 'RED') {
            return null;
        }
        $r = trim(str_replace('/', '\\', preg_replace('#^smb://#i', '', trim($ruta))), '\\');
        $partes = explode('\\', $r, 2);

        return count($partes) === 2 && $partes[0] !== '' && $partes[1] !== '' ? strtoupper($partes[0]) : null;
    }

    private function sucursalDelToken(Request $request): int
    {
        $token = (string) $request->header('X-Token', '');
        abort_if(strlen($token) < 20, 401);
        $id = DB::table('empresa_negocios')->where('token_impresion', hash('sha256', $token))->value('id_empresa_negocio');
        abort_unless($id, 401);

        return (int) $id;
    }

    /**
     * Trabajos pendientes de la sucursal. El agente pregunta cada 2 s con espera=0 (responde al instante y no deja
     * procesos PHP ocupados); con espera=N el servidor la mantiene abierta hasta N s (agentes antiguos).
     */
    public function trabajos(Request $request)
    {
        $sucursal = $this->sucursalDelToken($request);
        $espera = max(0, min(25, (int) $request->query('espera', 20)));
        $limite = microtime(true) + $espera;
        @set_time_limit($espera + 15);

        // "Agente conectado" (se considera caído a los 90 s). El agente pregunta cada 2 s: se anota solo cada 30 s, porque
        // cada escritura espera al disco y, con muchas sucursales, la base escribía sin parar día y noche
        $vence = now()->subSeconds(30);
        DB::table('empresa_negocios')->where('id_empresa_negocio', $sucursal)
            ->where(fn ($q) => $q->whereNull('impresion_contacto')->orWhere('impresion_contacto', '<=', $vence))->update(['impresion_contacto' => now()]);
        $miPc = strtoupper(mb_substr(trim((string) $request->query('pc', '')), 0, 60));
        // PCs con agente (conectado en los últimos 7 días): lo de sus impresoras compartidas solo lo imprime ese agente,
        // en su misma PC. Si está apagado el trabajo espera a que se prenda (otra PC no llega a esa impresora por la red).
        $agentes = DB::table('impresion_agentes')->where('id_empresa_negocio', $sucursal)
            ->where('contacto', '>=', now()->subDays(7))->pluck('contacto', 'pc')->all();
        if ($miPc !== '' && ($agentes[$miPc] ?? '') <= $vence->toDateTimeString()) {
            DB::table('impresion_agentes')->updateOrInsert(['id_empresa_negocio' => $sucursal, 'pc' => $miPc], ['contacto' => now()]);
            $agentes[$miPc] = now()->toDateTimeString();
        }
        $pcsConAgente = array_map('strval', array_keys($agentes));
        $esMio = function (object $t) use ($miPc, $pcsConAgente) {
            $pc = self::pcDeRuta((string) $t->ruta, (string) $t->tip_conex_imp);

            return $pc === null || ! in_array($pc, $pcsConAgente, true) || $pc === $miPc;
        };

        // Lo que se le puede entregar: pendiente, o entregado hace más de 90 s sin confirmación (el agente se cayó a medio camino)
        $porEntregar = fn ($q) => $q->where('id_empresa_negocio', $sucursal)
            ->where(fn ($q) => $q->where('estado', 0)
                ->orWhere(fn ($q2) => $q2->where('estado', 1)->where('entregado', '<', now()->subSeconds(90))->where('intentos', '<', 3)));

        do {
            // Mientras no hay nada solo se hace una lectura liviana (sin bloqueo ni escritura):
            // con muchas sucursales conectadas la base no carga trabajo cuando nadie imprime
            if (! DB::table('cola_impresion')->where($porEntregar)->exists()) {
                if (microtime(true) + 0.7 >= $limite) {
                    break;   // espera=0 (el agente pregunta cada 2 s): responde al instante
                }
                usleep(700000);

                continue;
            }

            $ids = DB::transaction(function () use ($porEntregar, $esMio) {
                $candidatos = DB::table('cola_impresion')->where($porEntregar)->orderBy('id')->limit(40)->lockForUpdate()->pluck('id');
                $ids = DB::table('cola_impresion as c')->leftJoin('configuracion_impresoras as i', 'i.Id', '=', 'c.id_impresora')
                    ->whereIn('c.id', $candidatos)->orderBy('c.id')->get(['c.id', 'i.ruta', 'i.tip_conex_imp'])
                    ->filter($esMio)->take(10)->pluck('id');
                if ($ids->isNotEmpty()) {
                    DB::table('cola_impresion')->whereIn('id', $ids)->update(['estado' => 1, 'entregado' => now(), 'intentos' => DB::raw('intentos + 1')]);
                }

                return $ids;
            });

            if ($ids->isNotEmpty()) {
                $trabajos = DB::table('cola_impresion as c')
                    ->leftJoin('configuracion_impresoras as i', 'i.Id', '=', 'c.id_impresora')
                    ->whereIn('c.id', $ids)->orderBy('c.id')
                    ->get(['c.id', 'c.tipo', 'c.referencia', 'c.contenido', 'i.descripcion', 'i.ruta', 'i.tip_conex_imp']);

                return response()->json(['trabajos' => $trabajos]);
            }
            // Hay trabajos pero son de las impresoras de otra PC (su agente los imprime)
            if (microtime(true) + 0.7 < $limite) {
                usleep(700000);
            }
        } while (microtime(true) < $limite);

        return response()->json(['trabajos' => []]);
    }

    public function resultado(Request $request)
    {
        $sucursal = $this->sucursalDelToken($request);
        $request->validate(['id' => 'required|integer', 'ok' => 'required|boolean', 'error' => 'nullable|string|max:250']);

        DB::table('cola_impresion')->where('id', $request->id)->where('id_empresa_negocio', $sucursal)->update(
            $request->boolean('ok')
                ? ['estado' => 2, 'impreso' => now(), 'error' => null, 'contenido' => null] // ya impreso: no se guarda el contenido
                : ['estado' => 9, 'error' => mb_substr((string) $request->error, 0, 250)]
        );

        return response()->json(['ok' => true]);
    }
}

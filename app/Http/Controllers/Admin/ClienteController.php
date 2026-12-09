<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Central\Cliente;
use App\Models\Central\Plan;
use App\Models\Central\Superadmin;
use App\Models\User;
use App\Support\ConsultaPeru;
use App\Support\Estudio;
use App\Support\LogosClientes;
use App\Support\Rubros;
use App\Support\Sunat\SunatService;
use App\Support\Tenancy\AlertasPanel;
use App\Support\Tenancy\ConsumoXml;
use App\Support\Tenancy\Eliminador;
use App\Support\Tenancy\Provisionador;
use App\Support\Tenancy\Reiniciador;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\VisibilidadPanel;
use App\Support\Ubigeo;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    /** Vencimiento del certificado con el que se avisa: el manual del panel o, si no hay, el real */
    public const CERT_VENCE = 'COALESCE(cert_vence_manual, cert_vence)';

    private function esDueno(): bool
    {
        return (bool) Auth::guard('superadmin')->user()->es_dueno;
    }

    /** Empresas que ve este usuario del panel: el dueño todas; los de una marca, todas las de su marca; los demás, las que crearon */
    private function mios()
    {
        return VisibilidadPanel::filtrar(Cliente::query(), Auth::guard('superadmin')->user(), 'clientes');
    }

    /** La marca del usuario del panel (null = TUSHPA) */
    private function marcaId(): ?int
    {
        $marca = Auth::guard('superadmin')->user()->marca_id;

        return $marca ? (int) $marca : null;
    }

    /** Un plan solo vale para las empresas de su misma marca (los de TUSHPA para las de TUSHPA) */
    private function planDeOtraMarca(?int $planId, ?int $marcaId): bool
    {
        return $planId && (int) (Plan::find($planId)?->marca_id ?? 0) !== (int) ($marcaId ?? 0);
    }

    private function autorizar(Cliente $cliente): void
    {
        abort_unless(VisibilidadPanel::puedeVer(Auth::guard('superadmin')->user(), $cliente), 404);
    }

    /**
     * Comprobantes emitidos por tipo (01 factura, 03 boleta, 07/08 notas, 13 nota de venta…), total y del mes.
     * Se lee de la base de cada empresa y se guarda 10 minutos para no cargar el panel.
     *
     * @return array{tipos: array<string,int>, total: int, mes: int}
     */
    private function comprobantes(Cliente $cliente): array
    {
        return Cache::store('file')->remember("panel-cpe-{$cliente->id}", 600, function () use ($cliente) {
            try {
                return Tenancy::en($cliente->base_datos, function () {
                    if (! Schema::hasTable('cpe_cabecera')) {
                        return ['tipos' => [], 'total' => 0, 'mes' => 0, 'pendientes' => 0];
                    }
                    $tipos = DB::table('cpe_cabecera')->whereNull('ccabaj')->groupBy('tdocod')->orderBy('tdocod')
                        ->selectRaw('tdocod, COUNT(*) n')->pluck('n', 'tdocod')->map(fn ($n) => (int) $n)->all();
                    $mes = DB::table('cpe_cabecera')->whereNull('ccabaj')->where('ccafem', '>=', now()->startOfMonth()->toDateString())->count();
                    // Lo de la campanita de la empresa (sin respuesta de SUNAT), contado como en su pantalla de comprobantes pendientes
                    $pendientes = DB::table('cpe_cabecera')->whereIn('tdocod', SunatService::TIPOS_ELECTRONICOS)->whereNull('ccabaj')
                        ->where(fn ($x) => $x->whereNull('est_sunat')->orWhereRaw("UPPER(TRIM(est_sunat)) NOT REGEXP '^(ACEPTAD|OBSERVAD|ANULAD|RECHAZAD)'"))->count();

                    return ['tipos' => $tipos, 'total' => array_sum($tipos), 'mes' => $mes, 'pendientes' => $pendientes];
                });
            } catch (\Throwable $e) {
                return ['tipos' => [], 'total' => 0, 'mes' => 0, 'pendientes' => 0];
            }
        });
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->get('q'));
        $filtro = (string) $request->get('filtro');
        $limiteEliminar = now()->subDays(config('sitio.dias_para_eliminar'))->toDateString();
        // El dueño puede ver solo las empresas de un usuario del panel (los totales también se calculan solo de ese usuario)
        $usuario = $this->esDueno() ? (int) $request->get('usuario') : 0;
        // Rubro del negocio (restobar, comercio…); "sin" = los que aún no tienen rubro
        $rubro = (string) $request->get('rubro');
        $rubro = $rubro === 'sin' || isset(Rubros::RUBROS[$rubro]) ? $rubro : '';
        $base = fn () => $this->mios()->when($usuario, fn ($w) => $w->where('clientes.creado_por', $usuario));
        $porRubro = $base()->where('estado', '!=', 'ELIMINADO')->groupBy('rubro')->selectRaw('rubro, COUNT(*) AS cantidad')->pluck('cantidad', 'rubro');
        $base = fn () => $this->mios()->when($usuario, fn ($w) => $w->where('clientes.creado_por', $usuario))
            ->when($rubro === 'sin', fn ($w) => $w->where(fn ($x) => $x->whereNull('clientes.rubro')->orWhere('clientes.rubro', '')))
            ->when($rubro !== '' && $rubro !== 'sin', fn ($w) => $w->where('clientes.rubro', $rubro));
        $clientes = $base()->with('planContratado')
            ->when($filtro === '', fn ($w) => $w->where('estado', '!=', 'ELIMINADO'))
            ->when($filtro === 'prueba', fn ($w) => $w->where('estado', 'ACTIVO')->whereNotNull('prueba_hasta'))
            ->when($filtro === 'web', fn ($w) => $w->where('origen', 'web')->where('estado', '!=', 'ELIMINADO'))
            ->when($filtro === 'eliminar', fn ($w) => $w->where('estado', 'SUSPENDIDO')->where('suspendido_el', '<=', $limiteEliminar))
            ->when($filtro === 'eliminados', fn ($w) => $w->where('estado', 'ELIMINADO'))
            // Con alertas por revisar (⚠️): cambios delicados que nadie del panel descartó aún
            ->when($filtro === 'alertas', fn ($w) => $w->whereIn('clientes.id', $this->conAlertas()))
            // Los contadores de arriba también filtran (los vencidos y por vencer, del que vence primero)
            ->when($filtro === 'activos', fn ($w) => $w->where('estado', 'ACTIVO'))
            ->when($filtro === 'suspendidos', fn ($w) => $w->where('estado', 'SUSPENDIDO'))
            ->when($filtro === 'vencidos', fn ($w) => $w->where('estado', 'ACTIVO')->where('vence_el', '<', now()->toDateString())->orderBy('vence_el'))
            ->when($filtro === 'por_vencer', fn ($w) => $w->where('estado', 'ACTIVO')->whereBetween('vence_el', [now()->toDateString(), now()->addDays(7)->toDateString()])->orderBy('vence_el'))
            // Certificado digital vencido o que vence en 30 días (el que vence primero arriba)
            ->when($filtro === 'certificados', fn ($w) => $w->where('estado', 'ACTIVO')->whereRaw(self::CERT_VENCE.' <= ?', [now()->addDays(30)->toDateString()])->orderByRaw(self::CERT_VENCE))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('ruc', 'like', $q.'%')
                ->orWhere('subdominio', 'like', $q.'%')
                ->orWhere('razon_social', 'like', '%'.$q.'%')
                ->orWhere('nombre_comercial', 'like', '%'.$q.'%')))
            ->orderByDesc('id')
            ->paginate(100)->withQueryString();

        $totales = [
            'activos' => $base()->where('estado', 'ACTIVO')->count(),
            'suspendidos' => $base()->where('estado', 'SUSPENDIDO')->count(),
            'vencidos' => $base()->where('estado', 'ACTIVO')->where('vence_el', '<', now()->toDateString())->count(),
            'por_vencer' => $base()->where('estado', 'ACTIVO')->whereBetween('vence_el', [now()->toDateString(), now()->addDays(7)->toDateString()])->count(),
            'certificados' => $base()->where('estado', 'ACTIVO')->whereRaw(self::CERT_VENCE.' <= ?', [now()->addDays(30)->toDateString()])->count(),
            // Ingreso mensual de los clientes activos según su plan
            'ingreso' => (float) $base()->where('clientes.estado', 'ACTIVO')->whereNull('clientes.prueba_hasta')
                ->join('planes', 'planes.id', '=', 'clientes.plan_id')->sum('planes.precio'),
            'en_prueba' => $base()->where('estado', 'ACTIVO')->whereNotNull('prueba_hasta')->count(),
            'para_eliminar' => $base()->where('estado', 'SUSPENDIDO')->where('suspendido_el', '<=', $limiteEliminar)->count(),
        ];
        $comprobantes = $clientes->getCollection()->mapWithKeys(fn ($cl) => [$cl->id => $this->comprobantes($cl)]);
        $alertas = AlertasPanel::pendientes($clientes->pluck('id'));
        $totales['alertas'] = $base()->whereIn('clientes.id', $this->conAlertas())->count();
        // XML de compras pedidos a json.pe este mes (cada consulta usa créditos de la cuenta de TUSHPA)
        $consumoXml = ConsumoXml::delMes();
        $totales['xml'] = (int) $consumoXml->sum('consultas');
        $usuarios = $this->esDueno() ? Superadmin::orderBy('nombre')->pluck('nombre', 'id') : collect();

        $porUsuario = $this->esDueno() ? Cliente::where('estado', '!=', 'ELIMINADO')->groupBy('creado_por')
            ->select('creado_por', DB::raw('COUNT(*) as n'))->pluck('n', 'creado_por') : collect();

        return view('admin.clientes.index', compact('clientes', 'totales', 'q', 'filtro', 'comprobantes', 'usuarios', 'limiteEliminar', 'usuario', 'porUsuario', 'consumoXml', 'rubro', 'porRubro', 'alertas'));
    }

    /** Clientes con alertas sin descartar */
    private function conAlertas(): array
    {
        return Schema::connection('central')->hasTable('panel_alertas')
            ? DB::connection('central')->table('panel_alertas')->whereNull('descartada_el')->distinct()->pluck('cliente_id')->all()
            : [];
    }

    public function create()
    {
        return view('admin.clientes.form', ['cliente' => new Cliente, 'planes' => $this->planes($this->marcaId()),
            'dominio' => $this->marcaId() ? (string) Auth::guard('superadmin')->user()->marca?->dominio : config('tenancy.dominio'),
            'rubros' => Rubros::RUBROS, 'catalogo' => Rubros::catalogo(), 'menuActual' => null]);
    }

    public function store(Request $request)
    {
        $d = $request->validate($this->reglas() + [
            // 99999999999 = empresa de demostración (para que prueben el sistema)
            // Un RUC que ya tiene sistema puede tener otro aparte (otra sede): bd_{RUC}_2, con su propio subdominio
            'ruc' => ['required', 'regex:/^((10|15|17|20)\d{9}|99999999999)$/'],
            'direccion' => 'required|string|max:255',
            'ubigeo' => 'nullable|digits:6',
            'usuario' => 'nullable|string|max:60',
            'password' => 'nullable|string|min:8|max:60',
            'rubro' => ['required', Rule::in(array_keys(Rubros::RUBROS))],
            'modulos' => 'nullable|array', 'modulos.*' => 'string|max:100',
        ], [
            'ruc.regex' => 'El RUC debe tener 11 dígitos y empezar con 10, 15, 17 o 20 (o 99999999999 para una demo).',
        ] + $this->mensajes(), $this->nombres());
        if ($error = $this->errorSubdominio($d['subdominio'] ?? null)) {
            return back()->withInput()->withErrors(['subdominio' => $error]);
        }
        if ($this->planDeOtraMarca($d['plan_id'] ?? null, $this->marcaId())) {
            return back()->withInput()->withErrors(['plan_id' => 'Ese plan no es de tu panel.']);
        }
        $d['plan'] = isset($d['plan_id']) ? Plan::find($d['plan_id'])?->nombre : null;
        // La empresa de un revendedor con marca entra por su dominio y su base lleva su prefijo (bd_ws_…)
        $d['marca_id'] = $this->marcaId();
        // Ese RUC ya tiene sistema (en este panel o en el de otra marca, por ejemplo para otro negocio): se crea otro
        // aparte, con su propia base y su propio rango de resúmenes en SUNAT (Provisionador::siguienteSede)
        $otro = Cliente::where('ruc', $d['ruc'])->where('estado', '!=', 'ELIMINADO')->first();
        if ($otro && empty($d['subdominio'])) {
            return back()->withInput()->withErrors(['subdominio' => "El RUC ya tiene sistema ({$otro->host()}). Para crearle otro aparte (otra sede) ponle un subdominio propio, ej. ".mb_strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($otro->nombre_comercial ?: 'empresa'))).'2.']);
        }
        $d['otra_sede'] = (bool) $otro;

        // Si no se escriben, el usuario y la contraseña son el RUC (igual que el registro inicial /config)
        $d['usuario'] = ($d['usuario'] ?? null) ?: $d['ruc'];
        $d['password'] = ($d['password'] ?? null) ?: $d['ruc'];
        // Menú con el que arranca su administrador: lo marcado en el formulario (o el del rubro)
        $d['modulos'] = ! empty($d['modulos']) ? $d['modulos'] : Rubros::urls($d['rubro']);

        set_time_limit(180); // crear la base y correr las migraciones toma unos segundos

        try {
            $cliente = Provisionador::crear($d);
            $cliente->update(['creado_por' => Auth::guard('superadmin')->id()]);
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'No se pudo crear el cliente: '.(config('app.debug') ? $e->getMessage() : 'revisa el log.'));
        }

        return redirect()->route('admin.clientes.index')->with('creado', [
            'razon_social' => $cliente->razon_social, 'id' => $cliente->id,
            'url' => $cliente->url(),
            'base' => $cliente->base_datos,
            'usuario' => $d['usuario'],
            'password' => $d['password'],
        ]);
    }

    public function edit(Cliente $cliente)
    {
        $this->autorizar($cliente);

        return view('admin.clientes.form', ['cliente' => $cliente, 'planes' => $this->planes($cliente->marca_id ? (int) $cliente->marca_id : null),
            'dominio' => $cliente->dominio(),
            'usuarios' => $this->esDueno() ? Superadmin::when($cliente->marca_id, fn ($q) => $q->where('marca_id', $cliente->marca_id), fn ($q) => $q->whereNull('marca_id'))
                ->orderBy('nombre')->pluck('nombre', 'id') : collect(),
            'rubros' => Rubros::RUBROS, 'catalogo' => Rubros::catalogo(), 'menuActual' => $this->menuAdministrador($cliente),
            'historialXml' => ConsumoXml::historial((int) $cliente->id)]);
    }

    public function update(Request $request, Cliente $cliente)
    {
        $this->autorizar($cliente);
        $d = $request->validate($this->reglas() + ['creado_por' => 'nullable|integer|exists:central.superadmins,id',
            'rubro' => ['nullable', Rule::in(array_keys(Rubros::RUBROS))],
            'cambiar_menu' => 'nullable|boolean', 'modulos' => 'nullable|array', 'modulos.*' => 'string|max:100',
            'sol_usuario' => 'nullable|string|max:20', 'sol_clave' => 'nullable|string|max:60', 'cert_vence_manual' => 'nullable|date'],
            $this->mensajes(), $this->nombres() + ['cert_vence_manual' => 'vencimiento manual del certificado']);
        $d['sol_usuario'] = mb_strtoupper(trim((string) ($d['sol_usuario'] ?? ''))) ?: null;
        $d['sol_clave'] = ($d['sol_clave'] ?? null) ?: null;
        $d['representante'] = mb_strtoupper(trim((string) ($d['representante'] ?? ''))) ?: null;
        // El campo viene con la fecha real: si no se cambió, no queda como manual (así sigue al certificado nuevo que suba)
        if (array_key_exists('cert_vence_manual', $d) && $d['cert_vence_manual']
            && Carbon::parse($d['cert_vence_manual'])->toDateString() === $cliente->cert_vence?->toDateString()) {
            $d['cert_vence_manual'] = null;
        }
        if (! $this->esDueno()) {
            unset($d['creado_por']);   // solo el dueño reasigna empresas
        }
        // Se reasigna solo a un usuario de su misma marca (su dominio y su base no cambian)
        if (! empty($d['creado_por']) && (int) (Superadmin::find($d['creado_por'])?->marca_id ?? 0) !== (int) ($cliente->marca_id ?? 0)) {
            return back()->withInput()->withErrors(['creado_por' => 'Ese usuario es de otra marca: la empresa solo puede pasar a un usuario de su misma marca.']);
        }
        if ($this->planDeOtraMarca($d['plan_id'] ?? null, $cliente->marca_id ? (int) $cliente->marca_id : null)) {
            return back()->withInput()->withErrors(['plan_id' => 'Ese plan no es de la marca de esta empresa.']);
        }
        if ($error = $this->errorSubdominio($d['subdominio'] ?? null, $cliente)) {
            return back()->withInput()->withErrors(['subdominio' => $error]);
        }
        $d['subdominio'] = ($d['subdominio'] ?? null) ?: null;
        $d['plan'] = isset($d['plan_id']) ? Plan::find($d['plan_id'])?->nombre : null;
        $menu = ! empty($d['cambiar_menu']) ? ($d['modulos'] ?? []) : null;
        unset($d['cambiar_menu'], $d['modulos']);
        $eraEstudio = ! empty(Rubros::RUBROS[$cliente->rubro ?? '']['estudio']);
        $cliente->update($d);

        // Pasó a ser estudio contable: su empresa queda como el estudio y su administrador ve "Empresas del estudio"
        if (! $eraEstudio && ! empty(Rubros::RUBROS[$cliente->rubro ?? '']['estudio'])) {
            try {
                Tenancy::en($cliente->base_datos, fn () => Estudio::activar($cliente->ruc));
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('admin.clientes.index')->with('ok', "Se actualizó {$cliente->razon_social}, pero no se pudo activar su estudio: ".$e->getMessage());
            }
        }

        $aviso = '';
        if ($menu !== null) {
            try {
                $n = $this->guardarMenuAdministrador($cliente, $menu);
                $aviso = " Menú de sus administradores actualizado ({$n} opciones).";
            } catch (\Throwable $e) {
                report($e);
                $aviso = ' No se pudo actualizar su menú: '.$e->getMessage();
            }
        }

        return redirect()->route('admin.clientes.index')->with('ok', "Se actualizó {$cliente->razon_social}.".$aviso);
    }

    /** URLs del menú que hoy tiene el administrador principal de la empresa (null si no se pudo leer su base) */
    private function menuAdministrador(Cliente $cliente): ?array
    {
        try {
            return Tenancy::en($cliente->base_datos, function () {
                $admin = DB::table('role_user')->where('role_id', 2)->orderBy('user_IdUsuario')->value('user_IdUsuario');

                return $admin ? DB::table('modulos_usuario as mu')->join('modulos as m', 'm.mod_id', '=', 'mu.mod_id')
                    ->where('mu.user_IdUsuario', $admin)->pluck('m.mod_url')->unique()->values()->all() : [];
            });
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Pone el menú elegido a todos los administradores de la empresa; los demás usuarios no pueden tener más que eso */
    private function guardarMenuAdministrador(Cliente $cliente, array $urls): int
    {
        return Tenancy::en($cliente->base_datos, function () use ($urls) {
            $ids = Rubros::ids($urls);
            $admins = DB::table('role_user')->where('role_id', 2)->pluck('user_IdUsuario')->unique();
            DB::transaction(function () use ($admins, $ids) {
                foreach ($admins as $id) {
                    User::find($id)?->modulos()->sync($ids);
                }
                // Lo que se quitó al administrador tampoco lo ven sus trabajadores
                DB::table('modulos_usuario')->whereNotIn('mod_id', $ids ?: [0])->delete();
            });

            return count($ids);
        });
    }

    /**
     * Advertencia antes de suspender: el cliente la ve en su sistema (todas las pantallas) con la fecha límite.
     * Si se marca, se suspende solo al pasar esa fecha (tarea programada clientes:suspender-vencidos).
     */
    public function aviso(Request $request, Cliente $cliente)
    {
        $this->autorizar($cliente);
        $d = $request->validate([
            'aviso_mensaje' => 'required|string|min:10|max:600',
            'aviso_fecha' => 'nullable|date|after_or_equal:today',
            'aviso_suspender' => 'nullable|boolean',
        ], [], ['aviso_mensaje' => 'el mensaje', 'aviso_fecha' => 'la fecha límite']);
        if (! empty($d['aviso_suspender']) && empty($d['aviso_fecha'])) {
            return back()->withErrors(['aviso_fecha' => 'Para suspender automáticamente elige la fecha límite.']);
        }
        $cliente->update(['aviso_mensaje' => trim($d['aviso_mensaje']), 'aviso_fecha' => $d['aviso_fecha'] ?? null,
            'aviso_suspender' => (int) ($d['aviso_suspender'] ?? 0), 'aviso_creado' => now()]);

        return back()->with('ok', "Advertencia enviada a {$cliente->razon_social}: la verá al entrar a su sistema.");
    }

    public function quitarAviso(Cliente $cliente)
    {
        $this->autorizar($cliente);
        $cliente->update(['aviso_mensaje' => null, 'aviso_fecha' => null, 'aviso_suspender' => 0]);

        return back()->with('ok', "Se quitó la advertencia de {$cliente->razon_social}.");
    }

    /** Suspender (p. ej. por falta de pago) o reactivar: el cliente suspendido ve un aviso en vez del sistema */
    public function estado(Request $request, Cliente $cliente)
    {
        $this->autorizar($cliente);
        if ($cliente->activo()) {
            $d = $request->validate(['motivo' => 'nullable|string|max:150']);
            $cliente->update(['estado' => 'SUSPENDIDO', 'motivo_suspension' => $d['motivo'] ?? null, 'suspendido_el' => now()->toDateString()]);

            return back()->with('ok', "Se suspendió {$cliente->razon_social}.");
        }

        if ($cliente->estado === 'ELIMINADO') {
            return back()->with('error', 'Esta empresa fue eliminada: vuelve a crearla con "Nuevo cliente".');
        }
        // Al reactivar (ya pagó) se quitan la advertencia y la prueba gratis
        $cliente->update(['estado' => 'ACTIVO', 'motivo_suspension' => null, 'aviso_mensaje' => null, 'aviso_fecha' => null, 'aviso_suspender' => 0,
            'prueba_hasta' => null, 'suspendido_el' => null]);

        return back()->with('ok', "Se reactivó {$cliente->razon_social}.");
    }

    /** Pagó durante la prueba gratis: deja de estar en prueba y vence en un mes (se puede cambiar en Editar) */
    public function pagado(Cliente $cliente)
    {
        $this->autorizar($cliente);
        abort_unless($cliente->activo(), 422);
        $cliente->update(['prueba_hasta' => null, 'vence_el' => now()->addMonth()->toDateString(),
            'notas' => trim($cliente->notas.PHP_EOL.'Pagó y salió de la prueba el '.now()->format('d/m/Y').'.')]);

        return back()->with('ok', "{$cliente->razon_social} ya no está en prueba. Vence el ".now()->addMonth()->format('d/m/Y').'. Recuerda pasarlo a SUNAT producción cuando suba su certificado.');
    }

    /**
     * Elimina la base de una empresa suspendida (p. ej. no pagó al terminar la prueba). Solo el dueño, escribiendo el RUC.
     * Antes se saca un respaldo; si el respaldo falla no se borra nada.
     */
    public function eliminar(Request $request, Cliente $cliente)
    {
        abort_unless($this->esDueno(), 403, 'Solo el dueño del sistema elimina empresas.');
        if (trim((string) $request->input('confirmacion')) !== $cliente->ruc) {
            return back()->with('error', 'No se eliminó: el RUC escrito no coincide.');
        }
        try {
            $respaldo = Eliminador::eliminar($cliente);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Cache::store('file')->forget("panel-cpe-{$cliente->id}");

        return back()->with('ok', "Se eliminó {$cliente->razon_social}. Respaldo guardado en storage/app/respaldos/".basename($respaldo).'.');
    }

    /** Borra todo de la empresa, también del panel (solo el dueño, solo suspendidas o eliminadas; hay que escribir su RUC) */
    public function eliminarTodo(Request $request, Cliente $cliente)
    {
        abort_unless($this->esDueno(), 403, 'Solo el dueño del sistema elimina empresas.');
        if (trim((string) $request->input('confirmacion')) !== $cliente->ruc) {
            return back()->with('error', 'No se eliminó: el RUC escrito no coincide.');
        }
        set_time_limit(1800);
        try {
            $copia = Eliminador::eliminarDefinitivo($cliente, $request->boolean('copia'));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Cache::store('file')->forget("panel-cpe-{$cliente->id}");

        return redirect()->route('admin.clientes.index')->with('ok', "Se eliminó todo de {$cliente->razon_social} ({$cliente->ruc}): ya no está en el panel ni en el servidor."
            .($copia ? ' Quedó una copia en Respaldos ("Ya no existe: '.$cliente->base_datos.'").' : ''));
    }

    // ------------------------------------------------------------------ dejar la empresa en cero

    /** Qué se borrará al reiniciar (para revisar antes de confirmar) */
    /** El dueño reinicia cualquier empresa; los demás usuarios del panel, solo las que crearon */
    public function reiniciarPrevia(Cliente $cliente)
    {
        $this->autorizar($cliente);

        return view('admin.clientes.reiniciar', ['cliente' => $cliente, 'previa' => Reiniciador::previa($cliente)]);
    }

    /** Borra los movimientos, deja el stock en 0 y reinicia los correlativos (con respaldo antes) */
    public function reiniciar(Request $request, Cliente $cliente)
    {
        $this->autorizar($cliente);
        if (trim((string) $request->input('confirmacion')) !== $cliente->ruc) {
            return back()->with('error', 'No se reinició: el RUC escrito no coincide.');
        }
        @set_time_limit(600);
        try {
            $r = Reiniciador::reiniciar($cliente);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        Cache::store('file')->forget("panel-cpe-{$cliente->id}");

        return redirect()->route('admin.clientes.index')->with('ok', "{$cliente->razon_social} quedó en cero: se borraron {$r['borrados']} registros de movimientos, el stock está en 0"
            .($r['reinicia_electronicos'] ? ' y todos los correlativos empiezan desde 1.' : '. Las series electrónicas siguen su numeración (ya hay comprobantes en SUNAT); notas de venta y proformas empiezan desde 1.')
            .' Respaldo: '.basename($r['respaldo']));
    }

    // ------------------------------------------------------------------ logos de clientes de la web

    public function logos()
    {
        abort_unless($this->esDueno(), 403);

        return view('admin.logos', ['logos' => LogosClientes::todos()]);
    }

    public function logosSubir(Request $request)
    {
        abort_unless($this->esDueno(), 403);
        $request->validate(['logos' => 'required|array|max:30', 'logos.*' => 'image|mimes:png,jpg,jpeg,webp|max:5120'],
            ['logos.*.image' => 'Solo imágenes PNG, JPG o WEBP.', 'logos.*.max' => 'Cada imagen puede pesar hasta 5 MB.'], ['logos' => 'logos']);
        $subidos = 0;
        foreach ($request->file('logos') as $imagen) {
            try {
                LogosClientes::subir($imagen);
                $subidos++;
            } catch (\RuntimeException $e) {
                return back()->with('error', $e->getMessage().($subidos ? " (se subieron {$subidos} antes)" : ''));
            }
        }

        return back()->with('ok', $subidos === 1 ? 'Se subió 1 logo.' : "Se subieron {$subidos} logos.");
    }

    public function logoEliminar(Request $request)
    {
        abort_unless($this->esDueno(), 403);

        return LogosClientes::eliminar((string) $request->input('archivo'))
            ? back()->with('ok', 'Logo quitado de la web.')
            : back()->with('error', 'No se encontró ese logo.');
    }

    // ------------------------------------------------------------------ mensajes de la web

    public function mensajesWeb()
    {
        abort_unless($this->esDueno(), 403);
        $mensajes = DB::connection('central')->table('web_contactos')->orderBy('atendido')->orderByDesc('id')->paginate(30);

        return view('admin.mensajes', compact('mensajes'));
    }

    public function mensajeWebAtendido(int $id)
    {
        abort_unless($this->esDueno(), 403);
        DB::connection('central')->table('web_contactos')->where('id', $id)->update(['atendido' => true, 'updated_at' => now()]);

        return back()->with('ok', 'Mensaje marcado como atendido.');
    }

    /**
     * Pide el certificado https al servidor: deja una marca que el servidor (root) atiende al instante
     * con deploy/ssl-clientes.sh (systemd .path) o, como respaldo, en el cron de cada minuto.
     */
    public function https(Cliente $cliente)
    {
        $this->autorizar($cliente);
        @mkdir(storage_path('app'), 0775, true);
        file_put_contents(storage_path('app/ssl-solicitud'), $cliente->host().' '.now()->toDateTimeString()."\n", FILE_APPEND);

        return back()->with('ok', "Se pidió el https de {$cliente->host()}. Estará listo en unos segundos (máximo 1 minuto); recarga la página para ver el candado.");
    }

    // ------------------------------------------------------------------ planes

    /** Planes: el dueño maneja los de TUSHPA; un revendedor con marca, los suyos (con sus propios precios) */
    private function puedeEditarPlanes(): bool
    {
        return $this->esDueno() || $this->marcaId() !== null;
    }

    public function planesIndex()
    {
        $planes = Plan::query()->when($this->marcaId(), fn ($q, $m) => $q->where('marca_id', $m), fn ($q) => $q->whereNull('marca_id'))
            ->orderBy('orden')->orderBy('precio')->get();
        $uso = Cliente::where('estado', 'ACTIVO')->whereNotNull('plan_id')->groupBy('plan_id')->selectRaw('plan_id, COUNT(*) n')->pluck('n', 'plan_id');

        return view('admin.planes.index', compact('planes', 'uso'));
    }

    public function planesGuardar(Request $request, ?Plan $plan = null)
    {
        abort_unless($this->puedeEditarPlanes(), 403, 'Solo el dueño del sistema cambia los planes.');
        // Cada uno solo los de su marca
        abort_if($plan && $plan->exists && (int) ($plan->marca_id ?? 0) !== (int) ($this->marcaId() ?? 0), 404);
        $d = $request->validate([
            'nombre' => 'required|string|max:60', 'precio' => 'required|numeric|min:0|max:99999', 'precio_anual' => 'nullable|numeric|min:0|max:999999',
            'implementacion' => 'nullable|numeric|min:0|max:999999',
            'descripcion' => 'nullable|string|max:255', 'caracteristicas' => 'nullable|string|max:3000',
            'max_usuarios' => 'nullable|integer|min:1|max:9999', 'orden' => 'nullable|integer|min:0|max:999',
        ], [], ['max_usuarios' => 'máximo de usuarios', 'precio_anual' => 'precio anual', 'implementacion' => 'implementación']);
        $d += ['destacado' => $request->boolean('destacado'), 'tienda_virtual' => $request->boolean('tienda_virtual'),
            'activo' => $request->boolean('activo', true), 'en_web' => $request->boolean('en_web', true)];
        $d['implementacion'] = ($d['implementacion'] ?? null) ?: null;
        $d['nombre'] = mb_strtoupper(trim($d['nombre']));
        $d['orden'] = $d['orden'] ?? 0;

        if ($d['destacado']) {
            // Un solo "Más popular" en cada marca
            Plan::where('id', '!=', $plan?->id ?? 0)->when($this->marcaId(), fn ($q, $m) => $q->where('marca_id', $m), fn ($q) => $q->whereNull('marca_id'))
                ->update(['destacado' => false]);
        }
        if ($plan && $plan->exists) {
            $plan->update($d);
            Cliente::where('plan_id', $plan->id)->update(['plan' => $d['nombre']]);
        } else {
            Plan::create($d + ['marca_id' => $this->marcaId()]);
        }

        return redirect()->route('admin.planes.index')->with('ok', "Plan {$d['nombre']} guardado.");
    }

    /**
     * Eliminar un plan. Solo si ninguna empresa (activa o suspendida) lo tiene: si no, primero se les cambia de plan.
     * Las empresas eliminadas que lo tenían se quedan con el nombre del plan, sin el enlace.
     */
    public function planesEliminar(Plan $plan): RedirectResponse
    {
        abort_unless($this->puedeEditarPlanes(), 403, 'Solo el dueño del sistema cambia los planes.');
        abort_if((int) ($plan->marca_id ?? 0) !== (int) ($this->marcaId() ?? 0), 404);
        $enUso = Cliente::where('plan_id', $plan->id)->where('estado', '!=', 'ELIMINADO')->count();
        if ($enUso > 0) {
            return back()->withErrors(['plan' => "No se puede eliminar el plan {$plan->nombre}: lo tienen {$enUso} empresa(s). Cámbialas de plan primero o solo desactívalo."]);
        }
        Cliente::where('plan_id', $plan->id)->update(['plan_id' => null]);
        $plan->delete();

        return redirect()->route('admin.planes.index')->with('ok', "Plan {$plan->nombre} eliminado.");
    }

    /** Los planes que se pueden asignar a una empresa de esa marca (null = los de TUSHPA) */
    private function planes(?int $marcaId = null)
    {
        return Plan::where('activo', true)->when($marcaId, fn ($q, $m) => $q->where('marca_id', $m), fn ($q) => $q->whereNull('marca_id'))
            ->orderBy('orden')->orderBy('precio')->get();
    }

    private function errorSubdominio(?string $sub, ?Cliente $actual = null): ?string
    {
        return Tenancy::errorSubdominio($sub, $actual);
    }

    /** Aviso en vivo: ¿el subdominio está libre? (?cliente= al editar, para no chocar consigo mismo) */
    public function revisarSubdominio(Request $request, string $sub)
    {
        $actual = $request->filled('cliente') ? Cliente::find((int) $request->cliente) : null;

        $dominio = $actual ? $actual->dominio() : ($this->marcaId() ? (string) Auth::guard('superadmin')->user()->marca?->dominio : null);

        return response()->json(Tenancy::revisarSubdominio($sub, $actual, $dominio));
    }

    /** Ubigeos por el nombre de la ciudad o distrito (o por su código) */
    public function ubigeos(Request $request)
    {
        return response()->json(Ubigeo::buscar((string) $request->get('q')));
    }

    public function consultarRuc(string $ruc)
    {
        // Si ese RUC ya tiene sistema, se avisa: al guardar se le crea otro aparte (otra sede, con su propio subdominio)
        $sistemas = Cliente::where('ruc', $ruc)->where('estado', '!=', 'ELIMINADO')->orderBy('id')->get()->map(fn ($c) => $c->host())->all();
        // Padrón de SUNAT propio y, de respaldo, apiperu.dev; si ninguno responde, se llena a mano
        if ($d = ConsultaPeru::ruc($ruc)) {
            return response()->json(['nom' => $d['nombre'], 'dir' => $d['direccion'], 'ubigeo' => $d['ubigeo'], 'sistemas' => $sistemas]);
        }

        return response()->json(['error' => 'No se encontró el RUC. Ingresa los datos manualmente.'], 404);
    }

    private function reglas(): array
    {
        return [
            'razon_social' => 'required|string|max:255',
            'nombre_comercial' => 'nullable|string|max:255',
            'plan_id' => 'nullable|integer|exists:central.planes,id',
            'subdominio' => ['nullable', 'string', 'max:40', 'regex:/^(?!\d+$)[a-z0-9][a-z0-9-]*[a-z0-9]$/'],
            'vence_el' => 'nullable|date',
            'representante' => 'nullable|string|max:150',
            'representante_dni' => ['nullable', 'regex:/^(\d{8}|[A-Za-z0-9]{9,12})$/'],
            'contacto_nombre' => 'nullable|string|max:120',
            'contacto_telefono' => 'nullable|string|max:20',
            'contacto_correo' => 'nullable|email|max:120',
            'notas' => 'nullable|string|max:2000',
            // Solo cuenta en los estudios contables: cuántas empresas de sus clientes pueden llevar
            'max_empresas' => 'nullable|integer|min:1|max:9999',
        ];
    }

    private function mensajes(): array
    {
        return ['subdominio.regex' => 'El subdominio solo lleva letras minúsculas, números y guiones (ej. demo, mi-tienda), y no puede ser solo números.'];
    }

    private function nombres(): array
    {
        return [
            'ruc' => 'RUC', 'razon_social' => 'razón social', 'nombre_comercial' => 'nombre comercial',
            'direccion' => 'dirección', 'vence_el' => 'vencimiento', 'contacto_correo' => 'correo de contacto', 'representante_dni' => 'DNI del representante',
            'password' => 'contraseña',
        ];
    }
}

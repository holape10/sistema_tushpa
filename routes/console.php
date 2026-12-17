<?php

use App\Jobs\AvanzarDescargasEstudio;
use App\Jobs\ProbarCola;
use App\Models\Central\Cliente;
use App\Models\Central\Superadmin;
use App\Models\Central\SuperadminCobro;
use App\Models\Producto;
use App\Models\User;
use App\Support\AgendaPanel;
use App\Support\Antiguo\CargadorSql;
use App\Support\Antiguo\Importador;
use App\Support\Asistente\TelegramAsistente;
use App\Support\AvisosCelular;
use App\Support\AvisosTelegram;
use App\Support\ClinicaRecordatorios;
use App\Support\Colas;
use App\Support\DemoDatos;
use App\Support\Discoteca;
use App\Support\Estudio;
use App\Support\EstudioDescargas;
use App\Support\GeoIp;
use App\Support\ImagenProducto;
use App\Support\MenusUsuarios;
use App\Support\PadronRuc;
use App\Support\PanelDueno;
use App\Support\Procesos;
use App\Support\Promociones;
use App\Support\RevisaEsto;
use App\Support\Sedes\CatalogoCentral;
use App\Support\Sedes\Envio;
use App\Support\Sedes\TorreControl;
use App\Support\Sunat\BuzonSol;
use App\Support\Sunat\Comunicados;
use App\Support\Sunat\ConsultaTickets;
use App\Support\Sunat\EnvioProgramado;
use App\Support\Sunat\RescateEnvios;
use App\Support\Sunat\Ssco;
use App\Support\TelegramCitas;
use App\Support\Tenancy\CertificadosClientes;
use App\Support\Tenancy\DatosCobro;
use App\Support\Tenancy\Inventario;
use App\Support\Tenancy\PartePanel;
use App\Support\Tenancy\Provisionador;
use App\Support\Tenancy\Respaldos;
use App\Support\Tenancy\Tenancy;
use App\Support\Vencimientos;
use App\Support\VentasCuaderno;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ---------------- Multi-empresa ----------------

Artisan::command('central:instalar', function () {
    $base = config('database.connections.central.database');
    // La base central se crea con la conexión del .env (sin base elegida todavía)
    config(['database.connections.central_sin_base' => array_merge(config('database.connections.central'), ['database' => null])]);
    DB::connection('central_sin_base')
        ->statement("CREATE DATABASE IF NOT EXISTS `{$base}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $this->call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
    $this->info("Base central lista: {$base}. Ahora crea tu usuario con: php artisan superadmin:crear");
})->purpose('Crea la base central del multi-empresa y sus tablas');

Artisan::command('superadmin:crear', function () {
    $nombre = $this->ask('Nombre');
    $email = $this->ask('Correo');
    $password = $this->secret('Contraseña (mínimo 10 caracteres)');

    $v = Validator::make(compact('nombre', 'email', 'password'), [
        'nombre' => 'required|string|max:120',
        'email' => 'required|email|unique:central.superadmins,email',
        'password' => 'required|string|min:10',
    ]);
    if ($v->fails()) {
        foreach ($v->errors()->all() as $e) {
            $this->error($e);
        }

        return 1;
    }

    Superadmin::create(compact('nombre', 'email', 'password'));
    $this->info('Listo. Entra en '.config('tenancy.esquema').'://'.config('tenancy.subdominio_admin').'.'.(config('tenancy.dominio') ?: 'TU_DOMINIO').'/'.config('tenancy.ruta_admin'));
})->purpose('Crea un usuario del panel multi-empresa');

Artisan::command('demo:cargar {cuenta=demos : Subdominio o RUC de la empresa demo}', function (string $cuenta) {
    $cliente = Cliente::where('subdominio', $cuenta)->orWhere('ruc', $cuenta)->first();
    if (! $cliente) {
        $this->error("No hay una empresa con el subdominio o RUC {$cuenta}.");

        return 1;
    }
    Tenancy::conectar($cliente->base_datos);
    $admin = User::where('estusu', 1)->orderBy('IdUsuario')->get()->first(fn ($u) => $u->esAdmin());
    if (! $admin) {
        $this->error('La empresa no tiene un usuario administrador activo.');

        return 1;
    }
    $this->info("Cargando datos de ejemplo en {$cliente->razon_social} ({$cliente->base_datos})…");
    $resumen = (new DemoDatos($admin))->cargar();
    foreach ($resumen as $que => $n) {
        $this->line("  + {$n} {$que}");
    }
    // Una sucursal por rubro con solo sus datos: al elegir el rubro en el login se entra ahí
    $this->info('Sucursales por rubro:');
    foreach (DemoDatos::porRubros($admin) as $sucursal => $nuevos) {
        $this->line("  · {$sucursal}".($nuevos ? ': '.collect($nuevos)->map(fn ($n, $que) => "{$n} {$que}")->implode(', ') : ': al día'));
    }
    $this->info('Listo.');
})->purpose('Carga productos, clientes y datos de todos los rubros en la empresa demo, y una sucursal con solo sus datos por cada rubro (se puede repetir sin duplicar)');

Artisan::command('estudio:activar {ruc : RUC de la empresa que será el estudio contable} {--cliente= : RUC del cliente TUSHPA en cuya base (vacío = la base actual)}', function () {
    $activar = function () {
        Estudio::activar($this->argument('ruc'));
        $this->info('Estudio contable activado con la empresa '.$this->argument('ruc').'. Su administrador ya ve "Empresas del estudio".');
    };
    if ($ruc = $this->option('cliente')) {
        $cliente = Cliente::where('ruc', $ruc)->firstOrFail();
        Tenancy::en($cliente->base_datos, $activar);
    } else {
        $activar();
    }
})->purpose('Convierte una base en estudio contable: su empresa es el estudio y registra dentro las empresas de sus clientes');

// La base plantilla al día (actualizar.sh, con el sistema ya atendiendo): crear una empresa copia la plantilla, no espera
Artisan::command('clientes:plantilla', function () {
    if (! Tenancy::activa()) {
        return;
    }
    $central = DB::connection('central');
    if (! (int) $central->selectOne('SELECT GET_LOCK(?, 300) AS l', ['tushpa_plantilla'])->l) {
        $this->line('La plantilla se está usando: queda para la próxima.');

        return;
    }
    try {
        Provisionador::alDia();
        $this->info('Plantilla al día ('.Provisionador::plantilla().').');
    } catch (Throwable $e) {
        $this->error($e->getMessage());
    } finally {
        $central->selectOne('SELECT RELEASE_LOCK(?) AS l', ['tushpa_plantilla']);
    }
})->purpose('Pone al día la base plantilla con que se crean las empresas');

Artisan::command('clientes:migrar {--ruc= : Solo este cliente}', function () {
    $clientes = Cliente::query()
        ->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))
        ->orderBy('id')->get();

    if ($clientes->isEmpty()) {
        $this->warn('No hay clientes para migrar.');

        return 0;
    }

    $fallas = 0;
    foreach ($clientes as $cliente) {
        $this->line("<info>{$cliente->ruc}</info> {$cliente->razon_social} ({$cliente->base_datos})");
        try {
            $salida = Provisionador::migrar($cliente);
            $this->line('   '.(str_contains($salida, 'Nothing to migrate') ? 'Al día' : str_replace("\n", "\n   ", $salida)));
        } catch (Throwable $e) {
            $fallas++;
            $this->error('   '.$e->getMessage());
        }
    }

    $this->newLine();
    $fallas ? $this->error("{$fallas} cliente(s) con errores.") : $this->info("{$clientes->count()} cliente(s) al día.");

    return $fallas ? 1 : 0;
})->purpose('Corre las migraciones pendientes en la base de cada cliente');

Artisan::command('antiguo:cargar {archivo : Ruta del respaldo .sql, .zip o .sql.gz del sistema antiguo} {--ruc= : RUC de la empresa que lo importará}', function () {
    $archivo = $this->argument('archivo');
    if (! is_file($archivo)) {
        $this->error("No existe el archivo {$archivo}");

        return 1;
    }
    $ruc = preg_replace('/\D/', '', (string) $this->option('ruc'));
    if ($ruc === '') {
        $this->error('Indica el RUC de la empresa con --ruc= (la base queda visible solo para esa empresa en Importar Sistema Antiguo).');

        return 1;
    }
    $bd = 'antiguo_'.$ruc.'_'.now()->format('Ymd_His');
    $this->info("Cargando en la base {$bd}…");
    $inicio = microtime(true);
    $res = CargadorSql::cargar($archivo, $bd);
    $this->info(sprintf('Listo en %.1f s: %d sentencias ejecutadas, %d omitidas.', microtime(true) - $inicio, $res['ejecutadas'], $res['omitidas']));
    $this->line('Tablas: '.implode(', ', $res['tablas']));
    foreach ($res['errores'] as $e) {
        $this->warn('  '.$e);
    }
    $this->info('Ahora entra a Mantenimiento > Importar Sistema Antiguo y elige esa base.');

    return 0;
})->purpose('Carga un respaldo del sistema antiguo en una base temporal para importarlo');

Artisan::command('antiguo:importar {bd : Base temporal cargada con antiguo:cargar} {--ruc= : RUC de la empresa (cliente) que recibe los datos}
    {--mapa= : Sucursal antigua:sucursal nueva, separadas por coma (ej. 20:1,22:2)} {--usuario= : Usuario (login) administrador de la empresa}
    {--secciones=* : Secciones a importar (por defecto todas)}
    {--base= : Si el RUC tiene varios sistemas (sedes), la base del que recibe los datos (ej. bd_ws_20123456789_2)}', function () {
    $bd = (string) $this->argument('bd');
    $ruc = preg_replace('/\D/', '', (string) $this->option('ruc'));
    if ($ruc === '' || ! preg_match('/^antiguo_'.$ruc.'_\d{8}_\d{6}$/', $bd)) {
        $this->error('La base debe ser una antiguo_{RUC}_… cargada con antiguo:cargar para ese mismo RUC.');

        return 1;
    }
    $clientes = Cliente::where('ruc', $ruc)->where('estado', '!=', 'ELIMINADO')->orderBy('id')->get();
    $base = (string) $this->option('base');
    $cliente = $base !== '' ? $clientes->firstWhere('base_datos', $base) : ($clientes->count() === 1 ? $clientes->first() : null);
    if (! $cliente) {
        $this->error($clientes->isEmpty() ? "No hay un cliente con RUC {$ruc}."
            : ($base !== '' ? "La base {$base} no es de ese RUC." : "El RUC {$ruc} tiene varios sistemas: indica cuál con --base= (".$clientes->pluck('base_datos')->implode(', ').').'));

        return 1;
    }
    $mapa = [];
    foreach (array_filter(explode(',', (string) $this->option('mapa'))) as $par) {
        if (! preg_match('/^\s*(\d+)\s*:\s*(\d+)\s*$/', $par, $m)) {
            $this->error("--mapa mal escrito en \"{$par}\": usa sucursalAntigua:sucursalNueva, por ejemplo 20:1,22:2");

            return 1;
        }
        $mapa[(int) $m[1]] = (int) $m[2];
    }
    $secciones = $this->option('secciones') ?: array_keys(Importador::SECCIONES);
    $invalidas = array_diff($secciones, array_keys(Importador::SECCIONES));
    if (! $mapa || $invalidas) {
        $this->error(! $mapa ? 'Indica con --mapa qué sucursal antigua va a cuál sucursal nueva (ej. --mapa=20:1,22:2).'
            : 'Secciones no válidas: '.implode(', ', $invalidas).'. Usa: '.implode(', ', array_keys(Importador::SECCIONES)));

        return 1;
    }

    return Tenancy::en($cliente->base_datos, function () use ($bd, $secciones, $mapa) {
        $admin = User::where('email', (string) $this->option('usuario'))->first();
        if (! $admin || ! $admin->esAdmin()) {
            $this->error('Indica con --usuario= el login de un administrador de la empresa.');

            return 1;
        }
        $sucursales = DB::table('empresa_negocios')->where('IdEmpresa', $admin->IdEmpresa)->pluck('nombre_comercial', 'id_empresa_negocio');
        foreach ($mapa as $nueva) {
            if (! isset($sucursales[$nueva])) {
                $this->error("La sucursal nueva {$nueva} no existe en la empresa {$admin->IdEmpresa}. Créala antes en Sucursales.");

                return 1;
            }
        }
        // El importador registra todo a nombre del administrador (inventario inicial, kardex…)
        Auth::login($admin);
        Importador::conectar($bd);
        $inicio = microtime(true);
        // Primero catálogos y usuarios de TODAS las sucursales; luego historial y stock (cada venta encuentra a su vendedor)
        foreach (Importador::porSucursales($admin, $mapa, ['secciones' => $secciones, 'dia0' => 'domingo']) as $antigua => $r) {
            $this->info("Sucursal antigua {$antigua} → {$sucursales[$r['nueva']]} ({$r['nueva']})");
            foreach ($r['secciones'] as $seccion => $n) {
                $this->line(sprintf('  %-12s %s', $seccion, collect($n)->map(fn ($v, $k) => "{$k}: {$v}")->implode(' · ')));
            }
            foreach ($r['avisos'] as $aviso) {
                $this->warn('  • '.$aviso);
            }
        }
        $this->info(sprintf('Listo en %.0f s.', microtime(true) - $inicio));

        return 0;
    });
})->purpose('Importa las sucursales del sistema antiguo (base temporal) en las sucursales nuevas, sin límite de tiempo');

Artisan::command('usuarios:recortar-menus {--ruc= : Solo esta empresa} {--aplicar : Quitar de verdad (sin esto solo muestra)}', function () {
    // Cada usuario solo puede tener opciones del menú de su empresa (el de su administrador principal)
    $clientes = Cliente::where('estado', '!=', 'ELIMINADO')->when($this->option('ruc'), fn ($q, $r) => $q->where('ruc', $r))->orderBy('ruc')->get();
    $total = 0;
    foreach ($clientes as $cliente) {
        try {
            $sobran = Tenancy::en($cliente->base_datos, fn () => MenusUsuarios::recortar((bool) $this->option('aplicar')));
        } catch (Throwable $e) {
            $this->warn("{$cliente->ruc}: ".$e->getMessage());

            continue;
        }
        if ($sobran) {
            $this->info("{$cliente->ruc} {$cliente->razon_social}");
            foreach ($sobran as $s) {
                $this->line("   {$s['usuario']}: {$s['quitar']} opciones de más");
                $total++;
            }
        }
    }
    $this->info($total ? ($this->option('aplicar') ? "Listo: {$total} usuario(s) quedaron solo con el menú de su empresa."
        : "{$total} usuario(s) tienen opciones de más. Vuelve a correrlo con --aplicar para quitarlas.") : 'Ningún usuario tiene opciones fuera del menú de su empresa.');

    return 0;
})->purpose('Quita a los usuarios las opciones del menú que su empresa no tiene (las que dejó la importación del sistema antiguo)');

// ---------------- Mantenimiento diario ----------------

Artisan::command('impresion:limpiar', function () {
    // La base principal (.env) y la de cada cliente del multi-empresa
    $bases = collect([Tenancy::baseActual()]);
    try {
        $bases = $bases->merge(Cliente::query()->pluck('base_datos'));
    } catch (Throwable $e) {
        // Sin base central (una sola empresa): solo la principal
    }

    foreach ($bases->filter()->unique() as $bd) {
        try {
            $n = Tenancy::en($bd, function () {
                if (! Schema::hasTable('cola_impresion')) {
                    return 0;
                }

                // Lo impreso o con error no sirve más; lo pendiente solo se guarda si es de las últimas 24 horas
                return DB::table('cola_impresion')
                    ->where(fn ($q) => $q->whereIn('estado', [2, 9])->orWhere('creado', '<', now()->subDay()))
                    ->delete();
            });
            $this->line("{$bd}: {$n} trabajo(s) de impresión borrados");
        } catch (Throwable $e) {
            $this->error("{$bd}: ".$e->getMessage());
        }
    }
})->purpose('Vacía la cola de impresión (lo impreso y lo viejo) en todas las empresas');

Schedule::command('impresion:limpiar')->dailyAt('04:00');

// Copias de seguridad automáticas: cada noche, de todas las bases (sistema, panel y empresas); quedan las últimas 7 de cada una
Artisan::command('respaldos:todas', function () {
    $r = Respaldos::todas('automatica');
    foreach ($r['ok'] as $ruta) {
        $this->line('✔ '.basename($ruta));
    }
    foreach ($r['fallas'] as $base => $error) {
        $this->error("✘ {$base}: {$error}");
    }
    $borradas = collect(array_keys(Respaldos::bases()))->sum(fn ($base) => Respaldos::limpiarAutomaticas($base));
    $this->info(count($r['ok']).' copia(s) listas; '.$borradas.' automática(s) vieja(s) borradas.');
})->purpose('Saca una copia de seguridad de todas las bases y borra las automáticas más viejas');

Schedule::command('respaldos:todas')->dailyAt('03:00')->withoutOverlapping(120);

// Padrón reducido del RUC (SUNAT lo publica ~3:08 a. m.): consultas de RUC y DNI propias, sin depender de otra API.
// En el servidor tarda unas 2 h 30 min: empieza 3:15 para terminar antes de que abran los negocios
Artisan::command('padron:actualizar {--limite= : Solo para pruebas: carga las primeras N filas}', function () {
    $this->info('Descargando el padrón de SUNAT (unos 380 MB)…');
    $limite = $this->option('limite') ? (int) $this->option('limite') : null;
    try {
        $r = PadronRuc::actualizar(fn (int $n) => $this->line('  '.number_format($n).' RUC cargados…'), $limite, fn (string $m) => $this->line($m));
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info('Listo: '.number_format($r['filas']).' RUC en '.gmdate('H:i:s', $r['segundos']).'.');
})->purpose('Descarga el padrón reducido del RUC de SUNAT y lo carga para las consultas de RUC y DNI');

Schedule::command('padron:actualizar')->dailyAt('03:15')->withoutOverlapping(240)->runInBackground();

// Sujetos sin capacidad operativa: las listas de SUNAT (gratis, en Excel) para marcar a esos proveedores en Compras y el SIRE
Artisan::command('sunat:ssco', function () {
    try {
        foreach (Ssco::actualizar() as $tipo => $n) {
            $this->info("{$tipo}: ".number_format($n).' RUC');
        }
    } catch (Throwable $e) {
        $this->error($e->getMessage());
    }
})->purpose('Baja de SUNAT las listas de sujetos sin capacidad operativa (SSCO)');
Schedule::command('sunat:ssco')->dailyAt('05:10')->withoutOverlapping(30);

// Comunicados públicos de SUNAT (mantenimientos, caídas, fraudes): iguales para todos, no son del Buzón SOL de nadie
Artisan::command('sunat:comunicados', function () {
    try {
        $this->info('Comunicados nuevos: '.Comunicados::actualizar());
    } catch (Throwable $e) {
        $this->error($e->getMessage());
    }
})->purpose('Lee los comunicados de la web de SUNAT (y los mantenimientos anunciados)');
Schedule::command('sunat:comunicados')->hourlyAt(7)->withoutOverlapping(30);

// Ubicación aproximada por IP (DB-IP Lite, sale cada mes): para mostrar en la web el contacto del partner de cada región
Artisan::command('geoip:actualizar', function () {
    try {
        $r = GeoIp::actualizar();
    } catch (Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Listo: {$r['filas']} rangos de IP del Perú ({$r['archivo']}).");
})->purpose('Descarga la base de ubicación por IP (DB-IP Lite) y carga los rangos del Perú');

Schedule::command('geoip:actualizar')->monthlyOn(6, '05:30')->withoutOverlapping(60);

// Las imágenes de promociones subidas antes de achicarlas: pasan a WEBP chico para que tushpa.app cargue rápido
Artisan::command('promos:optimizar', function () {
    $n = 0;
    foreach (Promociones::db()->whereNotNull('imagen')->where('imagen', 'not like', '%.webp')->get(['id', 'imagen']) as $p) {
        $nueva = Promociones::optimizarImagen($p->imagen);
        if ($nueva !== $p->imagen) {
            Promociones::db()->where('id', $p->id)->update(['imagen' => $nueva]);
            $this->line("{$p->imagen} → {$nueva} (".round(filesize(public_path($nueva)) / 1024).' KB)');
            $n++;
        }
    }
    $this->info("{$n} imagen(es) optimizada(s).");
})->purpose('Achica y pasa a WEBP las imágenes de las promociones de la web');

// Advertencias de pago del panel: al pasar la fecha límite (si se marcó "suspender automáticamente") la empresa se suspende
Artisan::command('clientes:suspender-vencidos', function () {
    if (! Tenancy::activa()) {
        return;
    }
    $vencidos = Cliente::where('estado', 'ACTIVO')->where('aviso_suspender', 1)
        ->whereNotNull('aviso_fecha')->where('aviso_fecha', '<', now()->toDateString())->get();
    foreach ($vencidos as $c) {
        $c->update(['estado' => 'SUSPENDIDO', 'suspendido_el' => now()->toDateString(),
            'motivo_suspension' => 'Falta de pago (venció el '.Carbon::parse($c->aviso_fecha)->format('d/m/Y').')']);
        $this->info("Suspendido: {$c->ruc} {$c->razon_social}");
    }

    // Registro desde la web: terminó la prueba gratis y no activó un plan
    $pruebas = Cliente::where('estado', 'ACTIVO')->whereNotNull('prueba_hasta')->where('prueba_hasta', '<', now()->toDateString())->get();
    foreach ($pruebas as $c) {
        $c->update(['estado' => 'SUSPENDIDO', 'suspendido_el' => now()->toDateString(),
            'motivo_suspension' => 'Terminó la prueba gratis ('.$c->prueba_hasta->format('d/m/Y').')']);
        $this->info("Prueba terminada: {$c->ruc} {$c->razon_social}");
    }
    $this->info(($vencidos->count() + $pruebas->count()).' empresa(s) suspendida(s).');
})->purpose('Suspende las empresas cuya advertencia de pago o prueba gratis venció');

Schedule::command('clientes:suspender-vencidos')->dailyAt('00:15');

Artisan::command('sunat:rescatar {--ruc= : Solo esta empresa}', function () {
    // Una sola empresa (sin multi-empresa) o cada empresa activa del panel
    $bases = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->pluck('base_datos', 'ruc')
        : collect(['local' => null]);
    foreach ($bases as $ruc => $base) {
        try {
            $r = $base ? Tenancy::en($base, fn () => RescateEnvios::ejecutar()) : RescateEnvios::ejecutar();
        } catch (Throwable $e) {
            $this->error("{$ruc}: ".$e->getMessage());

            continue;
        }
        if ($r['enviados'] || $r['fallidos']) {
            $this->line("<info>{$ruc}</info> enviados {$r['enviados']} · aceptados {$r['aceptados']} · con problema {$r['fallidos']}");
            foreach ($r['detalle'] as $d) {
                $this->line("   {$d}");
            }
        }
    }
})->purpose('Envía a SUNAT las facturas (desde el día 2) y boletas (desde el día 5) que nadie envió y están por vencer');

// Cada hora: los resúmenes diarios ENVIADO o EN PROCESO (de hace más de una hora) se consultan solos en SUNAT
Artisan::command('sunat:tickets {--ruc= : Solo esta empresa}', function () {
    $bases = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->pluck('base_datos', 'ruc')
        : collect(['local' => null]);
    foreach ($bases as $ruc => $base) {
        try {
            $r = $base ? Tenancy::en($base, fn () => ConsultaTickets::ejecutar()) : ConsultaTickets::ejecutar();
            Auth::logout();
        } catch (Throwable $e) {
            $this->error("{$ruc}: ".$e->getMessage());

            continue;
        }
        if ($r['consultados']) {
            $this->line("<info>{$ruc}</info> tickets consultados {$r['consultados']} · aceptados {$r['aceptados']} · rechazados {$r['rechazados']} · siguen en proceso {$r['siguen']}");
        }
    }
})->purpose('Consulta en SUNAT los resúmenes diarios que siguen en proceso (los que se enviaron hace más de una hora)');

Schedule::command('sunat:tickets')->hourlyAt(50)->withoutOverlapping(50);

// Cada mañana a las 7:00: el parte de soporte al Telegram del dueño (y de cada usuario del panel, sus empresas)
Artisan::command('panel:parte {--ruc= : Solo esta empresa}', function () {
    if (! Tenancy::activa()) {
        $this->line('Solo con el multi-empresa activo.');

        return;
    }
    $this->info('Parte enviado a '.PartePanel::enviar($this->option('ruc')).' Telegram(s).');
})->purpose('Manda por Telegram las empresas con algo urgente o importante (el diagnóstico del panel)');

Schedule::command('panel:parte')->dailyAt('07:00')->withoutOverlapping(60);

// Cada hora de 7am a 10pm: lo que está por vencer el plazo de SUNAT se envía solo
Schedule::command('sunat:rescatar')->hourlyAt(20)->between('07:00', '22:00')->withoutOverlapping(50);

// Envío programado (Empresas › Envío a SUNAT › Programado): a la hora que eligió cada empresa, facturas una por una y
// boletas en resumen diario. Se revisa cada 10 minutos; a cada empresa le toca una vez al día.
Artisan::command('sunat:programado {--ruc= : Solo esta empresa}', function () {
    $bases = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->pluck('base_datos', 'ruc')
        : collect(['local' => null]);
    foreach ($bases as $ruc => $base) {
        try {
            $r = $base ? Tenancy::en($base, fn () => Schema::hasColumn('empresa', 'envio_hora') ? EnvioProgramado::ejecutar() : null)
                : EnvioProgramado::ejecutar();
        } catch (Throwable $e) {
            $this->error("{$ruc}: ".$e->getMessage());

            continue;
        }
        if ($r && $r['empresas']) {
            $this->line("<info>{$ruc}</info> facturas {$r['facturas']} · resúmenes {$r['resumenes']} · con problema {$r['fallidos']}");
            foreach ($r['detalle'] as $d) {
                $this->line("   {$d}");
            }
        }
    }
})->purpose('Envía a SUNAT a la hora programada de cada empresa: facturas una por una y boletas en resumen diario');

Schedule::command('sunat:programado')->everyTenMinutes()->withoutOverlapping(30);

Artisan::command('clinica:recordatorios {--ruc= : Solo esta empresa}', function () {
    // Los doctores que tocaron Iniciar en el bot de Telegram (de cualquier empresa)
    TelegramCitas::recibir();
    $bases = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->pluck('base_datos', 'ruc')
        : collect(['local' => null]);
    foreach ($bases as $ruc => $base) {
        try {
            $r = $base ? Tenancy::en($base, fn () => ClinicaRecordatorios::ejecutar()) : ClinicaRecordatorios::ejecutar();
        } catch (Throwable $e) {
            $this->error("{$ruc}: ".$e->getMessage());

            continue;
        }
        if ($r['pacientes'] || $r['doctores'] || $r['errores']) {
            $this->line("<info>{$ruc}</info> pacientes {$r['pacientes']} · doctores {$r['doctores']} · con error {$r['errores']}");
        }
    }
})->purpose('Recuerda por WhatsApp/correo las citas de mañana a los pacientes y a sus doctores');

// Cada 15 minutos: el recordatorio horas antes de cada cita (de 5am a 10:45pm, también para las citas temprano) y,
// desde la hora que eligió cada clínica (por defecto 6pm), el de las citas de mañana
Schedule::command('clinica:recordatorios')->everyFifteenMinutes()->between('05:00', '22:45')->withoutOverlapping(14);

Artisan::command('push:claves {--forzar : Cambiarlas aunque ya existan (los celulares tendrán que activar avisos de nuevo)}', function () {
    $env = base_path('.env');
    $texto = file_get_contents($env);
    if (preg_match('/^VAPID_PUBLIC_KEY=.+$/m', $texto) && ! $this->option('forzar')) {
        $this->info('Las claves de avisos al celular ya existen.');

        return;
    }
    $claves = VAPID::createVapidKeys();
    foreach (['VAPID_PUBLIC_KEY' => $claves['publicKey'], 'VAPID_PRIVATE_KEY' => $claves['privateKey']] as $nombre => $valor) {
        $texto = preg_match("/^{$nombre}=.*$/m", $texto)
            ? preg_replace("/^{$nombre}=.*$/m", "{$nombre}={$valor}", $texto)
            : rtrim($texto, "\n")."\n{$nombre}={$valor}\n";
    }
    file_put_contents($env, $texto);
    $this->info('Claves de avisos al celular creadas en el .env.');
})->purpose('Crea las claves VAPID de los avisos al celular del mozo (una sola vez)');

Artisan::command('dueno:resumen {--noche : Negocios que atienden de noche (resumen de la noche que terminó)} {--ruc= : Solo esta empresa}', function () {
    $noche = (bool) $this->option('noche');
    // Los que tocaron Iniciar en el bot de Telegram (de cualquier empresa)
    TelegramCitas::recibir();
    // De día: el resumen de hoy (a las 11 pm) · de noche: el de la noche que empezó ayer a mediodía (a las 12:05 pm)
    $fecha = $noche ? now()->subDay() : now();
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $enviados = 0;
    foreach ($clientes as $cliente) {
        $enviar = function () use ($noche, $fecha, &$enviados) {
            if (! Schema::hasTable('push_suscripciones') || ! Schema::hasColumn('push_suscripciones', 'dueno')) {
                return;
            }
            $sucursales = DB::table('empresa_negocios')->where('atiende_de_noche', $noche)
                ->whereIn('id_empresa_negocio', DB::table('push_suscripciones')->where('dueno', true)->select('id_empresa_negocio'))
                ->pluck('id_empresa_negocio');
            foreach ($sucursales as $suc) {
                $enviados += (int) PanelDueno::avisarCierre((int) $suc, $fecha);
            }
            AvisosCelular::enviar();   // ahora, con la base de esta empresa (no al terminar el comando)
        };
        try {
            if ($cliente) {
                // Los enlaces del aviso abren el sistema de esta empresa (su subdominio)
                URL::forceRootUrl($cliente->url());
                Tenancy::en($cliente->base_datos, $enviar);
            } else {
                $enviar();
            }
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
    URL::forceRootUrl(null);
    $this->info("Resúmenes enviados: {$enviados}");
})->purpose('Manda al celular de los dueños y socios el resumen del día (o de la noche)');

// Modo discoteca: cada 15 minutos, lo que se va a acabar y lo que se sale de lo normal, por Telegram al dueño
Artisan::command('discoteca:vigilar {--ruc= : Solo esta empresa}', function () {
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $avisos = 0;
    foreach ($clientes as $cliente) {
        $vigilar = function () use (&$avisos) {
            if (! Discoteca::disponible()) {
                return;
            }
            foreach (DB::table('empresa_negocios')->whereNotNull('discoteca')->pluck('id_empresa_negocio') as $suc) {
                if (! Discoteca::config((int) $suc)['vigilancia']) {
                    continue;
                }
                foreach (Discoteca::vigilar((int) $suc) as $a) {
                    AvisosTelegram::alerta((int) $suc, $a['titulo'], $a['texto']);
                    $avisos++;
                }
            }
            AvisosTelegram::enviar();   // ahora, con la base de esta empresa
        };
        try {
            $cliente ? Tenancy::en($cliente->base_datos, $vigilar) : $vigilar();
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
    $this->info("Avisos: {$avisos}");
})->purpose('Modo discoteca: avisa por Telegram lo que se acaba en cada barra y lo que se sale de lo normal en la noche');
Schedule::command('discoteca:vigilar')->everyFifteenMinutes()->withoutOverlapping(14);

// Buzón SOL de SUNAT: tres veces al día entra al buzón de cada empresa que lo activó (con una pausa entre una y otra:
// SUNAT deja una sola sesión por RUC y no conviene entrar seguido) y avisa por Telegram lo nuevo
Artisan::command('sunat:buzon {--ruc= : Solo este cliente TUSHPA (su base)} {--empresa= : Solo esta empresa (RUC)}', function () {
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $primera = true;
    foreach ($clientes as $cliente) {
        $revisar = function () use ($cliente, &$primera) {
            foreach (BuzonSol::empresasActivas() as $empresa) {
                if ($this->option('empresa') && $empresa->IdEmpresa !== $this->option('empresa')) {
                    continue;
                }
                if (! $primera) {
                    Sleep::for(20)->seconds();
                }
                $primera = false;
                $r = BuzonSol::revisar($empresa, $cliente);
                $this->line("{$empresa->IdEmpresa} {$empresa->NomEmpresa}: ".BuzonSol::ESTADOS[$r['estado']].($r['nuevas'] ? " · {$r['nuevas']} nueva(s)" : '')
                    .($r['mensaje'] ? ' · '.$r['mensaje'] : ''));
            }
            AvisosTelegram::enviar();
        };
        try {
            $cliente ? Tenancy::en($cliente->base_datos, $revisar) : $revisar();
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
})->purpose('Buzón SOL de SUNAT: lee el buzón de las empresas que lo activaron y avisa por Telegram las notificaciones nuevas');
Schedule::command('sunat:buzon')->cron('30 7,13,19 * * *')->withoutOverlapping(120);

// Resumen al celular del dueño: los negocios de día a las 11 pm, los de noche a las 12:05 pm (cuando cierra la noche)
Schedule::command('dueno:resumen')->dailyAt('23:00')->withoutOverlapping(30);
Schedule::command('dueno:resumen --noche')->dailyAt('12:05')->withoutOverlapping(30);

// "Revisa esto" por Telegram: lo raro del día anterior (los de noche, cuando cierra la noche). Solo si hubo algo
Artisan::command('dueno:revisa {--noche : Negocios que atienden de noche} {--ruc= : Solo esta empresa}', function () {
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $tarea = fn () => RevisaEsto::avisar(now()->subDay(), (bool) $this->option('noche'));
    foreach ($clientes as $cliente) {
        try {
            $n = $cliente ? Tenancy::en($cliente->base_datos, $tarea) : $tarea();
            if ($n) {
                $this->info(($cliente?->ruc ?? 'local').": {$n} aviso(s)");
            }
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
})->purpose('Avisa por Telegram lo raro del día anterior a los administradores que lo prendieron');
Schedule::command('dueno:revisa')->dailyAt('09:00')->withoutOverlapping(60);
Schedule::command('dueno:revisa --noche')->dailyAt('12:20')->withoutOverlapping(60);

Artisan::command('cobros:optimizar-qr', function () {
    if (! Tenancy::activa() || ! Schema::connection('central')->hasTable('superadmin_cobros')) {
        return;
    }
    $n = 0;
    foreach (SuperadminCobro::whereNotNull('qr')->get() as $cobro) {
        // Solo los pesados (más de 150 KB): los demás ya cargan rápido
        if (! is_file(public_path($cobro->qr)) || filesize(public_path($cobro->qr)) < 150 * 1024) {
            continue;
        }
        $nueva = DatosCobro::optimizar($cobro->qr);
        if ($nueva !== $cobro->qr) {
            $cobro->update(['qr' => $nueva]);
            $n++;
        }
    }
    $this->info("QR optimizados: {$n}");
})->purpose('Achica los QR de pago pesados (pantalla de suspendido) a WebP');

Artisan::command('certificados:revisar', function () {
    if (! Tenancy::activa()) {
        return;
    }
    $n = CertificadosClientes::avisar();
    $this->info($n ? "Aviso por Telegram: {$n} empresa(s) con el certificado por vencer o vencido." : 'Ningún certificado por vencer.');
})->purpose('Copia al panel el vencimiento del certificado digital de cada empresa y avisa por Telegram los que están por vencer');

// Cada mañana: certificados digitales por vencer (aviso al Telegram del dueño)
Schedule::command('certificados:revisar')->dailyAt('08:00')->withoutOverlapping(30);

// ---------------- Limpieza de lo de prueba (a mano, con cuidado) ----------------

Artisan::command('clientes:inventario', function () {
    $empresas = Inventario::empresas();
    $this->info(count($empresas).' empresa(s) en el panel:');
    $this->table(['ID', 'RUC', 'Empresa', 'Estado', 'Marca', 'Base', 'MB', 'Comprobantes', 'Último', 'Creada'], array_map(fn ($e) => [
        $e['id'], $e['ruc'], mb_strimwidth($e['nombre'], 0, 34, '…'), $e['estado'], $e['marca'], $e['existe'] ? $e['base'] : $e['base'].' (no existe)',
        $e['mb'], $e['comprobantes'] ?? '-', $e['ultimo'] ?? '-', $e['creada'],
    ], $empresas));

    $tamanos = Inventario::tamanos();
    $huerfanas = Inventario::huerfanas();
    $this->newLine();
    if (! $huerfanas) {
        $this->info('No hay bases huérfanas en el servidor.');

        return 0;
    }
    $this->warn(count($huerfanas).' base(s) en el servidor que no usa ninguna empresa (huérfanas):');
    $this->table(['Base', 'MB'], array_map(fn ($b) => [$b, $tamanos[$b] ?? 0], $huerfanas));
    $this->warn('OJO: "huérfana" = este sistema no la usa. Si en este servidor tienes OTROS sistemas, sus bases también salen aquí: no las borres.');
    $this->line('Para borrar una (saca su respaldo antes): php artisan bases:eliminar-huerfana NOMBRE_DE_LA_BASE');

    return 0;
})->purpose('Lista las empresas (tamaño, comprobantes, último uso) y las bases que no usa nadie. Solo lee: no cambia nada');

Artisan::command('bases:eliminar-huerfana {base : Nombre exacto de la base} {--si : Confirmar (sin esto solo muestra lo que haría)}', function (string $base) {
    if ($motivo = Inventario::motivoParaNoBorrar($base, Inventario::protegidas(), Inventario::basesDelServidor())) {
        $this->error("No se borra {$base}: {$motivo}");

        return 1;
    }
    $mb = Inventario::tamanos()[$base] ?? 0;
    if (! $this->option('si')) {
        $this->warn("Se sacaría un respaldo de {$base} ({$mb} MB) y luego se borraría. Para hacerlo de verdad agrega --si");

        return 0;
    }
    try {
        $respaldo = Inventario::eliminarHuerfana($base);
    } catch (Throwable $e) {
        $this->error('No se borró nada: '.$e->getMessage());

        return 1;
    }
    $this->info("Base {$base} borrada. Respaldo: {$respaldo}");

    return 0;
})->purpose('Borra una base que no usa ninguna empresa, siempre con su respaldo antes (nunca las del sistema, del panel ni de una empresa)');

// ---------------------------------------------------------------- Trabajador de colas (deploy/colas-instalar.sh)
Artisan::command('colas:estado', function () {
    $e = Colas::estado();
    $this->line($e['vivo'] ? '<info>✔ El trabajador de colas está trabajando</info> (último latido hace '.$e['latido'].' s)'
        : '<comment>✘ No hay trabajador de colas corriendo</comment>'.($e['latido'] !== null ? ' (último latido hace '.$e['latido'].' s)' : ' (nunca ha corrido)')
            ."\n  No pasa nada: las tareas se hacen en el momento, como siempre.");
    $this->line('  Tareas esperando en la cola: '.($e['pendientes'] ?? 'la cola aún no existe (falta migrar la base central)'));
    $this->line('  Tareas que fallaron: '.($e['fallidas'] ?? '-'));
})->purpose('Dice si el trabajador de colas está corriendo y cuántas tareas esperan');

Artisan::command('colas:probar', function () {
    $marca = (string) Str::uuid();
    @unlink(storage_path('framework/cola-prueba'));
    Bus::dispatchToQueue((new ProbarCola($marca))->onConnection('database'));
    $this->line('Mandé una tarea de prueba a la cola. Esperando que el trabajador la atienda (hasta 30 segundos)…');
    for ($i = 0; $i < 30; $i++) {
        sleep(1);
        if (@file_get_contents(storage_path('framework/cola-prueba')) === $marca) {
            $this->info('✔ El trabajador la atendió en '.($i + 1).' s: la cola funciona.');

            return 0;
        }
    }
    $this->error('✘ Nadie atendió la tarea en 30 s. Revisa: systemctl status tushpa-colas');

    return 1;
})->purpose('Manda una tarea de prueba y confirma que el trabajador de colas la atiende');

Artisan::command('procesos:limpiar', function () {
    $this->info(Procesos::limpiar().' archivo(s) de procesos vencidos borrados.');
})->purpose('Borra los archivos listos para descargar que ya pasaron sus 24 horas');

Schedule::command('procesos:limpiar')->dailyAt('04:30');

// Cronograma de vencimientos SUNAT: el del año y, desde octubre, el del siguiente (la SUNAT lo publica en diciembre)
Artisan::command('sunat:cronograma {anio? : Año a descargar (por defecto el actual y, desde octubre, el siguiente)}', function () {
    $anios = $this->argument('anio') ? [(int) $this->argument('anio')]
        : array_filter([now()->year, now()->month >= 10 ? now()->year + 1 : null]);
    $fallo = 0;
    foreach ($anios as $anio) {
        if (! $this->argument('anio') && Vencimientos::tieneOficial($anio)) {
            $this->line("{$anio}: ya está el cronograma oficial.");

            continue;
        }
        try {
            $this->line(Vencimientos::descargar($anio)
                ? "<info>{$anio}: cronograma oficial descargado de la SUNAT.</info>"
                : "{$anio}: la SUNAT aún no lo publica; se usan las fechas calculadas.");
        } catch (Throwable $e) {
            $this->error("{$anio}: {$e->getMessage()}");
            $fallo = 1;
        }
    }

    return $fallo;
})->purpose('Descarga el cronograma de vencimientos mensuales de la web de la SUNAT');

Schedule::command('sunat:cronograma')->dailyAt('06:20')->withoutOverlapping(10);

// Estudio contable: descarga automática del SIRE y de los XML de compras (el día del mes que elige el estudio)
Artisan::command('estudio:descargas {--ruc= : Solo este estudio}', function () {
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $mandados = 0;
    foreach ($clientes as $cliente) {
        $hayQueHacer = function () {
            if (! Schema::hasTable('estudio_programacion') || ! Estudio::activo()) {
                return false;
            }

            return EstudioDescargas::toca() || DB::table('estudio_descargas')->whereIn('estado', ['PENDIENTE', 'PROCESO'])->exists();
        };
        try {
            $toca = $cliente ? Tenancy::en($cliente->base_datos, $hayQueHacer) : $hayQueHacer();
            Estudio::olvidar();
            if ($toca) {
                Colas::despachar(new AvanzarDescargasEstudio($cliente?->base_datos ?? Tenancy::baseActual(), $cliente?->id));
                $mandados++;
            }
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
    $this->info("{$mandados} estudio(s) con descargas en curso.");
})->purpose('Avanza la descarga automática del SIRE y los XML de los estudios contables');

Schedule::command('estudio:descargas')->everyTenMinutes()->withoutOverlapping(30);

// Cuántas empresas lleva cada estudio contable, para el panel (además se anota cada vez que cambian)
Artisan::command('estudio:contar', function () {
    if (! Tenancy::activa()) {
        return;
    }
    $n = 0;
    foreach (Cliente::where('estado', '!=', 'ELIMINADO')->get() as $cliente) {
        try {
            app()->instance('tenancy.cliente', $cliente);
            Tenancy::en($cliente->base_datos, function () use (&$n) {
                if (Schema::hasTable('estudio_empresas') && Estudio::activo()) {
                    Estudio::anotarEnPanel();
                    $n++;
                }
            });
            Estudio::olvidar();
        } catch (Throwable $e) {
            $this->error("{$cliente->ruc}: {$e->getMessage()}");
        } finally {
            app()->forgetInstance('tenancy.cliente');
        }
    }
    $this->info("{$n} estudio(s) contable(s) contados.");
})->purpose('Anota en el panel cuántas empresas lleva cada estudio contable');

Schedule::command('estudio:contar')->dailyAt('05:40')->withoutOverlapping(30);

// Agenda del panel: avisa por Telegram antes de cada evento (y lee quién vinculó su Telegram)
Artisan::command('agenda:avisos', function () {
    TelegramCitas::recibir();
    $n = AgendaPanel::avisar();
    if ($n) {
        $this->info("{$n} aviso(s) de agenda enviados.");
    }
})->purpose('Manda por Telegram los avisos de la agenda del panel');

Schedule::command('agenda:avisos')->everyFiveMinutes()->withoutOverlapping(10);

// El Asistente IA por Telegram: lee lo que le escribieron al bot y responde las preguntas de los administradores
Artisan::command('telegram:responder', function () {
    TelegramCitas::recibir();
    $n = TelegramAsistente::responder();
    if ($n) {
        $this->info("{$n} pregunta(s) respondida(s) por Telegram.");
    }
})->purpose('Responde por Telegram las preguntas de los administradores al Asistente IA');

Schedule::command('telegram:responder')->everyMinute()->withoutOverlapping(5);

// El resumen de ventas por Telegram, a la hora que eligió cada administrador (Mantenimiento › Avisos por Telegram)
Artisan::command('telegram:resumenes {--ruc= : Solo esta empresa}', function () {
    TelegramCitas::recibir();
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $enviados = 0;
    foreach ($clientes as $cliente) {
        try {
            $enviados += $cliente ? Tenancy::en($cliente->base_datos, fn () => AvisosTelegram::resumenesProgramados()) : AvisosTelegram::resumenesProgramados();
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
    if ($enviados) {
        $this->info("Resúmenes por Telegram: {$enviados}");
    }
})->purpose('Manda por Telegram el resumen de ventas a la hora que eligió cada administrador');

Schedule::command('telegram:resumenes')->everyFifteenMinutes()->withoutOverlapping(14);

// Mis sedes: aplica los precios programados (y termina las promociones) y avisa por Telegram si una sede se pone en rojo
Artisan::command('sedes:vigilar {--ruc= : Solo esta empresa}', function () {
    $clientes = Tenancy::activa()
        ? Cliente::where('estado', 'ACTIVO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->get()
        : collect([null]);
    $tarea = fn () => [CatalogoCentral::aplicarProgramados(), TorreControl::vigilar(), Envio::avisarDemorados()];
    foreach ($clientes as $cliente) {
        try {
            [$precios, $avisos, $demorados] = $cliente ? Tenancy::en($cliente->base_datos, $tarea) : $tarea();
            if ($precios || $avisos || $demorados) {
                $this->info(($cliente?->ruc ?? 'local').": {$precios} precio(s), {$avisos} aviso(s), {$demorados} envío(s) sin recibir");
            }
        } catch (Throwable $e) {
            $this->error(($cliente?->ruc ?? 'local').': '.$e->getMessage());
        }
    }
})->purpose('Precios programados de todas las sedes y avisos de sede en rojo');

Schedule::command('sedes:vigilar')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('ventas:cuaderno {archivo : JSON con las hojas del cuaderno (database/seeders/data/...)} {--tipo=13 : 13 = nota de venta, 03 = boleta} {--usuario= : IdUsuario que vende (vacío = el administrador con turno abierto)} {--grabar : Grabar de verdad (sin esto solo revisa y no deja nada)}', function () {
    $ruta = is_file($this->argument('archivo')) ? $this->argument('archivo') : base_path($this->argument('archivo'));
    $cuaderno = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
    if (! is_array($cuaderno) || empty($cuaderno['hojas'])) {
        $this->error('No pude leer el archivo '.$ruta);

        return 1;
    }
    if (! in_array($this->option('tipo'), ['13', '03'], true)) {
        $this->error('--tipo debe ser 13 (nota de venta) o 03 (boleta).');

        return 1;
    }
    $correr = function () use ($cuaderno) {
        $user = $this->option('usuario')
            ? User::find((int) $this->option('usuario'))
            : User::whereIn('IdUsuario', DB::table('turnos')->where('estado', 'ABIERTO')->pluck('IdUsuario'))->get()->first(fn ($u) => $u->esAdmin());
        if (! $user) {
            return ['ok' => false, 'mensajes' => ['No hay un administrador con turno abierto: abre la caja o indica --usuario=ID.']];
        }
        $this->line("Vende: {$user->IdUsuario} · ".$user->apeusu.' · fecha '.$cuaderno['fecha']);

        return VentasCuaderno::cargar($user, $cuaderno, (string) $this->option('tipo'), (bool) $this->option('grabar'));
    };
    $base = Tenancy::activa() ? Cliente::where('ruc', $cuaderno['ruc'] ?? '')->value('base_datos') : null;
    if (Tenancy::activa() && ! $base) {
        $this->error('No encontré la empresa '.($cuaderno['ruc'] ?? ''));

        return 1;
    }
    $r = $base ? Tenancy::en($base, $correr) : $correr();
    foreach ($r['mensajes'] as $m) {
        $r['ok'] ? $this->line($m) : $this->error($m);
    }
    if ($r['ok']) {
        $this->info($this->option('grabar') ? 'Listo: ventas grabadas.' : 'Revisión OK: no se grabó nada. Vuelve a correrlo con --grabar.');
    }

    return $r['ok'] ? 0 : 1;
})->purpose('Pasa al sistema, de una sola vez, las ventas de un cuaderno (una venta por hoja) con su fecha');

Artisan::command('productos:optimizar-fotos {--ruc= : Solo esta empresa}', function () {
    $bases = Tenancy::activa()
        ? Cliente::where('estado', '!=', 'ELIMINADO')->when($this->option('ruc'), fn ($q, $ruc) => $q->where('ruc', $ruc))->pluck('base_datos', 'ruc')
        : collect(['local' => null]);
    $total = 0;
    foreach ($bases as $ruc => $base) {
        $optimizar = function () {
            $n = 0;
            if (! Schema::hasTable('productos')) {
                return 0;
            }
            DB::table('productos')->where(fn ($w) => $w->whereNotNull('imagenproducto')->orWhereNotNull('imagenes_extra'))
                ->orderBy('IdProducto')->chunkById(200, function ($productos) use (&$n) {
                    foreach ($productos as $p) {
                        $cambios = [];
                        $nueva = ImagenProducto::optimizarGuardada($p->imagenproducto);
                        if ($nueva !== $p->imagenproducto) {
                            $cambios['imagenproducto'] = $nueva;
                        }
                        $extras = Producto::fotosExtra($p->imagenes_extra);
                        $nuevas = array_map(fn ($r) => ImagenProducto::optimizarGuardada($r), $extras);
                        if ($nuevas !== $extras) {
                            $cambios['imagenes_extra'] = json_encode($nuevas);
                        }
                        if ($cambios) {
                            DB::table('productos')->where('IdProducto', $p->IdProducto)->update($cambios);
                            $n++;
                        }
                    }
                }, 'IdProducto');

            return $n;
        };
        try {
            $n = $base ? Tenancy::en($base, $optimizar) : $optimizar();
        } catch (Throwable $e) {
            $this->error("{$ruc}: ".$e->getMessage());

            continue;
        }
        if ($n) {
            $this->line("{$ruc}: {$n} producto(s) con fotos optimizadas");
        }
        $total += $n;
    }
    $this->info("Listo: {$total} producto(s) con fotos optimizadas.");
})->purpose('Pasa a WEBP liviano (con miniatura) las fotos de productos que se guardaron pesadas (sistema antiguo o subidas antes)');

<?php

use App\Http\Middleware\AvisarCambios;
use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\CajaEnPausa;
use App\Http\Middleware\ContarUsoMenu;
use App\Http\Middleware\ControlEquipo;
use App\Http\Middleware\EmpresaDelEstudio;
use App\Http\Middleware\IdentificarEmpresa;
use App\Http\Middleware\ModoSoporte;
use App\Http\Middleware\PermisoDelMenu;
use App\Http\Middleware\RegistrarVisita;
use App\Http\Middleware\SoloEnPanel;
use App\Http\Middleware\SoloMenuContador;
use App\Http\Middleware\SoloWifiLocal;
use App\Support\MonitorErrores;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            // Panel multi-empresa: https://admin.{dominio}/{ruta} (solo si el multi-empresa está activo). El dominio es el
            // de TUSHPA o el de una marca (admin.wilcatsystems.pe): IdentificarEmpresa decide cuál vale y SoloEnPanel cierra el resto
            if (config('tenancy.dominio')) {
                Route::middleware(['web', SoloEnPanel::class])
                    ->domain(config('tenancy.subdominio_admin').'.{panelDominio}')
                    ->where(['panelDominio' => '[a-z0-9._-]+'])
                    ->prefix(config('tenancy.ruta_admin'))
                    ->name('admin.')
                    ->group(base_path('routes/admin.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Antes que todo (incluida la sesión): elige la base de datos según el subdominio
        $middleware->prepend(IdentificarEmpresa::class);
        // El contador solo entra a las secciones de su menú
        // Mozos y promotores solo con el Wi-Fi del local (si la sucursal lo activó)
        // Estudio contable: cada usuario solo en las empresas que puede ver (antes que cualquier pantalla)
        // Equipos (PC/celular) de cada usuario: los nuevos se avisan al dueño y los bloqueados se sacan
        $middleware->web(append: [ModoSoporte::class, CajaEnPausa::class, ControlEquipo::class, EmpresaDelEstudio::class, SoloMenuContador::class, PermisoDelMenu::class, SoloWifiLocal::class, AvisarCambios::class, CabecerasSeguridad::class, RegistrarVisita::class.':demos', ContarUsoMenu::class]);
        // Los avisos de Culqi llegan de su servidor (sin sesión): se confirman preguntándole a Culqi
        $middleware->validateCsrfTokens(except: ['culqi/webhook']);

        $middleware->redirectGuestsTo(fn (Request $request) => $request->attributes->get('panel_admin')
            ? route('admin.login')
            : '/login');
        // aquí luego registramos un middleware "VerificarEmpresaCreada"
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Monitor de errores: se anota en el panel y avisa al Telegram del dueño (además del log de siempre)
        $exceptions->report(fn (Throwable $e) => MonitorErrores::registrar($e));
        // Sesión vencida en una consulta de fondo (la campanita de SUNAT, refrescos de pantalla): 401 sin anotarla como
        // "la página que querías ver"; si no, al volver a ingresar el sistema mandaba a esa consulta suelta
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if (! $request->expectsJson() && $request->header('Sec-Fetch-Mode', 'navigate') === 'navigate') {
                return null;
            }

            return response()->json(['message' => 'Tu sesión venció.', 'mensaje' => 'Tu sesión venció.', 'ok' => false], 401);
        });
        // Un número más grande de lo que entra en la base (alguien escribió 1243124124): se avisa como dato mal escrito
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! MonitorErrores::numeroFueraDeRango($e)) {
                return null;
            }
            $mensaje = 'Uno de los números es demasiado grande. Revisa los montos o cantidades.';

            return $request->expectsJson()
                ? response()->json(['message' => $mensaje, 'mensaje' => $mensaje], 422)
                : back()->withInput()->withErrors(['numero' => $mensaje]);
        });
        // Un servicio de afuera (SUNAT, consulta de DNI o RUC) no respondió a tiempo: se dice claro, sin el error técnico
        $exceptions->render(function (ConnectionException $e, Request $request) {
            $mensaje = 'SUNAT (o el servicio externo) no respondió a tiempo. Intenta de nuevo en unos minutos.';

            return $request->expectsJson() || $request->header('Sec-Fetch-Mode', 'navigate') !== 'navigate'
                ? response()->json(['message' => $mensaje, 'mensaje' => $mensaje, 'ok' => false], 503)
                : back()->withInput()->with('error', $mensaje);
        });
        // "Sin permiso" pedido desde una pantalla (fetch, no al abrir la página): se responde el motivo real en JSON para
        // que el aviso diga qué falta ("Solo Administrador o Caja pueden vender") y no un mensaje genérico
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 403 || (! $request->expectsJson() && $request->header('Sec-Fetch-Mode', 'navigate') === 'navigate')) {
                return null;
            }
            $mensaje = trim($e->getMessage());
            if ($mensaje === '' || in_array($mensaje, ['This action is unauthorized.', 'Forbidden'], true)) {
                $mensaje = 'No tienes permiso para esta acción. Pide acceso al administrador.';
            }

            return response()->json(['message' => $mensaje, 'mensaje' => $mensaje, 'ok' => false], 403, $e->getHeaders());
        });
    })->create();

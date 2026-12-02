<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\TableroInicio;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anota las pantallas que abre cada usuario (solo pantallas, no los pedidos de datos) para sus accesos rápidos del Inicio.
 * Si falla, la página sale igual.
 */
class ContarUsoMenu
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        $usuario = Auth::user();
        if ($usuario instanceof User && $request->isMethod('GET') && ! $request->ajax() && ! $request->expectsJson()
            && $respuesta->getStatusCode() === 200 && str_contains((string) $respuesta->headers->get('Content-Type'), 'text/html')) {
            TableroInicio::anotarUso((int) $usuario->IdUsuario, $request->path());
        }

        return $respuesta;
    }
}

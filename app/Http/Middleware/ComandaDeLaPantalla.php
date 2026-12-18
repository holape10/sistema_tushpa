<?php

namespace App\Http\Middleware;

use App\Support\ComandaAbierta;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cada pantalla de comanda trabaja con la suya (ver ComandaAbierta): antes de la acción se carga y al terminar se guarda.
 * Las peticiones de una misma pantalla van en fila, para que un cambio no pise a otro.
 */
class ComandaDeLaPantalla
{
    public function handle(Request $request, Closure $next): Response
    {
        $clave = ComandaAbierta::clave($request);
        if (! $clave) {
            return $next($request); // pantalla abierta antes de esta mejora: sigue con la sesión
        }

        $candado = Cache::lock(ComandaAbierta::llave($clave).':candado', 30);
        try {
            $candado->block(12);
        } catch (LockTimeoutException) {
            return response()->json(['success' => false, 'message' => 'El cambio anterior aún se está guardando. Intenta de nuevo.']);
        }

        try {
            return $this->atender($request, $next, $clave);
        } finally {
            $candado->release();
        }
    }

    private function atender(Request $request, Closure $next, string $clave): Response
    {
        $envio = $request->routeIs('comandas.enviar');
        $estado = ComandaAbierta::cargar($clave);

        if ($estado === null || isset($estado['enviada'])) {
            if (! $request->expectsJson()) {
                $volver = redirect()->route('comandas.seleccion');

                return $estado === null ? $volver->with('error', 'Vuelve a elegir la mesa.') : $volver;
            }
            if ($envio && isset($estado['enviada'])) {
                return response()->json($estado['enviada']);
            }

            return response()->json(['success' => false, 'salir' => true,
                'message' => $estado === null ? 'Esta comanda ya no está abierta. Vuelve a elegir la mesa.' : 'Esta comanda ya se envió. Vuelve a abrir la mesa.']);
        }

        $respuesta = $next($request);

        if ($envio && $respuesta instanceof JsonResponse && ($respuesta->getData(true)['success'] ?? false)) {
            ComandaAbierta::enviada($clave, $respuesta->getData(true));
        } elseif (session('comanda_order_type')) {
            ComandaAbierta::guardar($clave);
        }

        return $respuesta;
    }
}

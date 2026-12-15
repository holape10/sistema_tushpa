<?php

namespace App\Http\Controllers;

use App\Support\CartaMesa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lo que piden los clientes desde el QR de su mesa, en la pantalla de mesas del mozo y la caja:
 * aceptar un pedido (se suma a la mesa y va a cocina), rechazarlo, o marcar como atendido "llamar al mozo" y "la cuenta".
 * Caja también recibe aquí los pedidos de fuera (delivery y recojo por la carta) y los confirma.
 */
class SolicitudCartaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $caja = Auth::user()->esAdminOCaja();
        abort_if($request->boolean('web') && ! $caja, 403);

        return response()->json(CartaMesa::pendientes((int) Auth::user()->id_empresa_negocio, $caja, $request->boolean('web')));
    }

    public function aceptar(Request $request, int $id): JsonResponse
    {
        // Lo que dejó el mozo de cada producto del pedido (si bajó o quitó algo)
        $d = $request->validate(['cantidades' => 'nullable|array', 'cantidades.*' => 'numeric|min:0|max:999', 'envio' => 'nullable|numeric|min:0|max:9999']);
        try {
            return response()->json(['ok' => true, 'mensaje' => CartaMesa::aceptar(Auth::user(), $id, $d['cantidades'] ?? null, isset($d['envio']) ? (float) $d['envio'] : null)]);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()]);
        }
    }

    public function rechazar(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motivo' => 'nullable|string|max:150']);
        try {
            CartaMesa::rechazar(Auth::user(), $id, $d['motivo'] ?? null);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()]);
        }

        return response()->json(['ok' => true, 'mensaje' => 'Pedido rechazado: el cliente lo ve en su celular.']);
    }
}

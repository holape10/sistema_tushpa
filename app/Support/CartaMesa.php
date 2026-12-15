<?php

namespace App\Support;

use App\Models\EmpresaNegocio;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Producto;
use App\Models\User;
use App\Support\Impresion\Impresion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carta QR de la mesa: el cliente escanea el QR de su mesa y desde su celular pide platos, llama al mozo o pide la cuenta.
 * Nada entra solo a cocina: le aparece al mozo en su pantalla de mesas y él lo acepta (así nadie pide desde fuera
 * con una foto del QR). Al aceptar, los platos se suman al pedido de la mesa (o la abren) y salen a cocina como
 * cualquier comanda. El QR lleva una firma: no se puede cambiar el número de mesa en el enlace.
 */
class CartaMesa
{
    public const TIPOS = ['PEDIDO', 'MOZO', 'CUENTA'];

    /** Minutos en que una solicitud sin atender deja de mostrarse */
    public const VIGENCIA = 90;

    public static function firma(int $mesId): string
    {
        return substr(hash_hmac('sha256', 'mesa:'.$mesId, (string) config('app.key')), 0, 8);
    }

    public static function firmaValida(int $mesId, ?string $firma): bool
    {
        return $firma !== null && hash_equals(self::firma($mesId), $firma);
    }

    /** ¿Se pide desde el QR de esta mesa? (sucursal con la opción activa y QR firmado) */
    public static function permite(EmpresaNegocio $negocio, ?object $mesa, ?string $firma): bool
    {
        return $negocio->carta_pedido_mesa && $mesa && self::firmaValida((int) $mesa->mes_id, $firma);
    }

    /**
     * El cliente pide platos, llama al mozo o pide la cuenta.
     *
     * @param  array<int, array{id: int, cantidad: int, presentacion?: ?int, nota?: ?string}>  $items
     * @return array{token: string, tipo: string, total: ?float}
     *
     * @throws \RuntimeException con un mensaje para el cliente
     */
    public static function solicitar(EmpresaNegocio $negocio, object $mesa, string $tipo, array $items = [], ?string $nombre = null, ?string $nota = null): array
    {
        $suc = (int) $negocio->id_empresa_negocio;
        $lineas = null;
        $total = null;
        if ($tipo === 'PEDIDO') {
            // Modo discoteca: la dedicatoria se pide desde su botón aunque el producto no esté en la carta
            $lineas = self::lineasDeCarta($suc, $items, Discoteca::productoDedicatoria($suc));
            $total = round(collect($lineas)->sum(fn ($l) => $l['precio'] * $l['cantidad']), 2);
        } else {
            // Llamar al mozo o pedir la cuenta: si ya hay una igual esperando, no se repite
            $ya = DB::table('carta_solicitudes')->where('id_empresa_negocio', $suc)->where('mes_id', $mesa->mes_id)->where('tipo', $tipo)
                ->where('estado', 'PENDIENTE')->where('created_at', '>=', now()->subMinutes(self::VIGENCIA))->value('token');
            if ($ya) {
                return ['token' => $ya, 'tipo' => $tipo, 'total' => null];
            }
        }
        $token = Str::random(32);
        DB::table('carta_solicitudes')->insert([
            'id_empresa_negocio' => $suc, 'mes_id' => $mesa->mes_id, 'tipo' => $tipo,
            'items' => $lineas !== null ? json_encode($lineas, JSON_UNESCAPED_UNICODE) : null, 'total' => $total,
            'nombre' => mb_substr(mb_strtoupper(trim((string) $nombre)), 0, 60) ?: null,
            'nota' => mb_substr(mb_strtoupper(trim((string) $nota)), 0, 150) ?: null,
            'estado' => 'PENDIENTE', 'token' => $token, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Las pantallas de mesas de la sucursal suenan al instante (tiempo real)
        TiempoReal::avisar((int) $negocio->id_empresa_negocio, ['solicitudes']);
        // Y los celulares que activaron avisos, aunque tengan la pantalla apagada
        $piso = isset($mesa->pis_id) ? DB::table('pisos')->where('pis_id', $mesa->pis_id)->value('pis_nom') : null;
        AvisosCelular::solicitudCarta($suc, Mesa::etiqueta($piso, $mesa->mes_nom ?? null) ?: 'Mesa', $tipo, $total);

        return ['token' => $token, 'tipo' => $tipo, 'total' => $total];
    }

    /**
     * Productos y precios de la carta (no los del navegador). También lo usan el delivery de la carta y el kiosko de
     * autoservicio. Un plato con entrada o "arma tu trío" trae lo que eligió el cliente, validado igual que en la comanda.
     *
     * @return array<int, array{IdProducto: int, presentacion: ?int, factor: float, nombre: string, precio: float, cantidad: float, nota: string, opciones: ?array, opciones_texto: string}>
     */
    public static function lineasDeCarta(int $suc, array $items, ?array $dedicatoria = null): array
    {
        $carta = collect(Carta::categorias($suc))->flatMap(fn ($c) => $c['productos'])->keyBy('id');
        if ($dedicatoria) {
            $carta[$dedicatoria['id']] = ['id' => $dedicatoria['id'], 'nombre' => $dedicatoria['nombre'], 'precio' => $dedicatoria['precio'], 'presentaciones' => [], 'opciones' => []];
        }
        $lineas = [];
        foreach ($items as $item) {
            $producto = $carta[(int) $item['id']] ?? null;
            if (! $producto) {
                throw new \RuntimeException('Uno de los productos ya no está en la carta. Actualiza la página y vuelve a armar tu pedido.');
            }
            // Una dedicatoria sin mensaje no tiene qué mostrar en la pantalla
            if ($dedicatoria && $producto['id'] === $dedicatoria['id'] && trim((string) ($item['nota'] ?? '')) === '') {
                throw new \RuntimeException('Escribe el mensaje de tu dedicatoria.');
            }
            $presentacion = ! empty($item['presentacion']) ? collect($producto['presentaciones'])->firstWhere('id', (int) $item['presentacion']) : null;
            if (! empty($item['presentacion']) && ! $presentacion) {
                throw new \RuntimeException("La presentación elegida de {$producto['nombre']} ya no está disponible.");
            }
            // Lleva entrada o arma tu trío: lo elegido se valida en el servidor (como el mozo en la comanda)
            $opciones = null;
            if (! empty($producto['opciones'])) {
                try {
                    $opciones = OpcionesPlato::elegir($producto['id'], (array) ($item['opciones'] ?? []));
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException("{$producto['nombre']}: ".lcfirst($e->getMessage()));
                }
            }
            $lineas[] = [
                'IdProducto' => $producto['id'], 'presentacion' => $presentacion['id'] ?? null, 'factor' => (float) ($presentacion['factor'] ?? 1),
                'nombre' => $producto['nombre'].($presentacion ? ' ('.mb_strtoupper($presentacion['nombre']).')' : ''),
                'precio' => round((float) ($presentacion['precio'] ?? $producto['precio']) + (float) ($opciones['extra'] ?? 0), 2), 'cantidad' => (float) $item['cantidad'],
                'nota' => mb_substr(mb_strtoupper(trim((string) ($item['nota'] ?? ''))), 0, 80),
                'opciones' => $opciones && $opciones['grupos'] ? ['grupos' => $opciones['grupos'], 'kardex' => $opciones['kardex'], 'firma' => $opciones['firma']] : null,
                'opciones_texto' => $opciones['texto'] ?? '',
            ];
        }

        return $lineas;
    }

    /**
     * Porciones del día que ocupa el pedido, contando las entradas elegidas.
     *
     * @param  array<int, array>  $lineas  de lineasDeCarta
     * @return array<int, float>
     */
    public static function porciones(array $lineas): array
    {
        $porciones = [];
        foreach ($lineas as $l) {
            $porciones[$l['IdProducto']] = ($porciones[$l['IdProducto']] ?? 0) + $l['cantidad'] * $l['factor'];
            foreach ($l['opciones']['kardex'] ?? [] as $id => $porPlato) {
                $porciones[(int) $id] = ($porciones[(int) $id] ?? 0) + $l['cantidad'] * (float) $porPlato;
            }
        }

        return $porciones;
    }

    /** Revisa el stock del pedido (con las entradas elegidas) y lo reserva; lanza el aviso si algo falta */
    public static function asegurarStock(int $suc, array $lineas): void
    {
        $productos = Producto::whereIn('IdProducto', array_column($lineas, 'IdProducto'))->get()->keyBy('IdProducto');
        ControlStock::asegurar($suc, collect($lineas)->filter(fn ($l) => isset($productos[$l['IdProducto']]))
            ->map(fn ($l) => ['producto' => $productos[$l['IdProducto']], 'cantidad' => $l['cantidad'], 'factor' => $l['factor'],
                'opciones' => $l['opciones']['kardex'] ?? []])->values()->all());
    }

    /**
     * La línea del pedido como la guarda la comanda (lo elegido va en "opciones": cocina, precuenta y almacén).
     *
     * @return array<string, mixed>
     */
    public static function detalle(int $pedId, string $idEmpresa, array $l, ?string $obs = null): array
    {
        return [
            'ped_id' => $pedId, 'IdProducto' => $l['IdProducto'], 'id_presentacion' => $l['presentacion'], 'IdEmpresa' => $idEmpresa,
            'opciones' => ! empty($l['opciones']) ? json_encode($l['opciones'], JSON_UNESCAPED_UNICODE) : null,
            'descripcion' => $l['nombre'], 'detalle' => $l['nombre'], 'ped_det_can' => $l['cantidad'], 'ped_det_pre' => $l['precio'],
            'item_obs' => mb_substr((string) ($obs ?? $l['nota']), 0, 255) ?: null, 'estadoitem' => 'Ingresado', 'impreso' => 'imprimir', 'fecha_hora' => now(),
        ];
    }

    /** El nombre con lo elegido, para mostrarlo: "MENÚ DEL DÍA (ENTRADA: SOPA)" */
    public static function nombreConOpciones(array $l): string
    {
        $texto = $l['opciones_texto'] ?? OpcionesPlato::texto($l['opciones']['grupos'] ?? []);

        return $l['nombre'].($texto !== '' ? ' ('.$texto.')' : '');
    }

    /**
     * Solicitudes que esperan en la sucursal (para la pantalla de mesas), con el nombre de su mesa.
     * Los pedidos de fuera (delivery y recojo) solo los ve caja: $conWeb los suma y $soloWeb deja solo esos.
     *
     * @return Collection<int, object>
     */
    public static function pendientes(int $suc, bool $conWeb = false, bool $soloWeb = false)
    {
        return DB::table('carta_solicitudes as s')->leftJoin('mesas as m', 'm.mes_id', '=', 's.mes_id')
            ->leftJoin('pisos as p', 'p.pis_id', '=', 'm.pis_id')
            ->where('s.id_empresa_negocio', $suc)->where('s.estado', 'PENDIENTE')
            ->where(fn ($q) => $q->when(! $soloWeb, fn ($m) => $m->whereNotNull('m.mes_id'))->when($conWeb, fn ($w) => $w->orWhereIn('s.tipo', PedidoCarta::TIPOS)))
            ->where('s.created_at', '>=', now()->subMinutes(self::VIGENCIA))
            ->orderBy('s.id')->get(['s.*', 'm.mes_nom', 'p.pis_nom'])
            ->map(fn ($s) => (object) [
                'id' => (int) $s->id, 'tipo' => $s->tipo, 'mesa' => Mesa::etiqueta($s->pis_nom, $s->mes_nom),
                'items' => collect(json_decode((string) $s->items, true) ?: [])->map(fn ($l) => ['cantidad' => $l['cantidad'], 'nombre' => self::nombreConOpciones($l), 'nota' => $l['nota'], 'precio' => (float) ($l['precio'] ?? 0)])->all(),
                'total' => $s->total !== null ? (float) $s->total : null, 'nombre' => $s->nombre, 'nota' => $s->nota,
                'hace' => now()->diffInMinutes($s->created_at, true),
                'datos' => in_array($s->tipo, PedidoCarta::TIPOS, true) ? PedidoCarta::datosCaja($s) : null,
            ]);
    }

    /**
     * El mozo atiende la solicitud. Un pedido se suma a la mesa y va a cocina; llamar al mozo y pedir la cuenta solo
     * quedan atendidas.
     *
     * $cantidades: lo que el mozo dejó de cada línea antes de aceptar (puede bajar o quitar, nunca subir); null = todo.
     *
     * @param  array<int, float|int>|null  $cantidades
     * @return string mensaje para el mozo
     *
     * @throws \RuntimeException
     */
    public static function aceptar(User $usuario, int $id, ?array $cantidades = null, ?float $envio = null): string
    {
        $suc = (int) $usuario->id_empresa_negocio;
        if (self::esDeFuera($suc, $id)) {
            return PedidoCarta::aceptar($usuario, $id, $cantidades, $envio);
        }
        $cocina = [];
        $resultado = DB::transaction(function () use ($usuario, $suc, $id, $cantidades, &$cocina) {
            $s = DB::table('carta_solicitudes')->where('id', $id)->where('id_empresa_negocio', $suc)->lockForUpdate()->first();
            if (! $s || $s->estado !== 'PENDIENTE') {
                throw new \RuntimeException('Otra persona ya atendió esta solicitud.');
            }
            $atendida = ['IdUsuario_atiende' => $usuario->IdUsuario, 'atendido_en' => now(), 'updated_at' => now()];
            if ($s->tipo !== 'PEDIDO') {
                DB::table('carta_solicitudes')->where('id', $id)->update($atendida + ['estado' => 'ATENDIDA']);

                return ['pedido' => null, 'tipo' => $s->tipo];
            }

            // Bloquea la mesa: un mozo y la carta no abren dos pedidos a la vez en la misma mesa
            $mesa = Mesa::where('mes_id', $s->mes_id)->where('id_empresa_negocio', $suc)->lockForUpdate()->first();
            if (! $mesa) {
                throw new \RuntimeException('La mesa ya no existe.');
            }
            $lineas = json_decode((string) $s->items, true) ?: [];
            if ($cantidades !== null) {
                $lineas = self::ajustarLineas($lineas, $cantidades);
                // Lo aceptado es lo que queda (el cliente lo ve así en su celular)
                DB::table('carta_solicitudes')->where('id', $id)->update(['items' => json_encode($lineas, JSON_UNESCAPED_UNICODE),
                    'total' => round(collect($lineas)->sum(fn ($l) => $l['precio'] * $l['cantidad']), 2)]);
            }
            $pedidoId = MesasUnidas::pedidoDe((int) $mesa->mes_id);
            $pedido = $pedidoId ? Pedido::where('ped_id', $pedidoId)->lockForUpdate()->first() : null;

            // Solo con stock y porciones del día que alcancen (también de las entradas elegidas)
            if ($falta = Porciones::faltante($suc, self::porciones($lineas), true)) {
                throw new \RuntimeException($falta);
            }
            self::asegurarStock($suc, $lineas);

            if (! $pedido) {
                $pedido = Pedido::create([
                    'ped_tip' => 'Salon', 'ped_fec' => now()->toDateString(), 'fecha_hora' => now(), 'pis_id' => $mesa->pis_id, 'mes_id' => $mesa->mes_id,
                    'IdEmpresa' => $usuario->IdEmpresa, 'id_empresa_negocio' => $suc, 'ped_est' => 'Aperturado',
                    'mozo' => $usuario->IdUsuario, 'IdUsuario' => $usuario->IdUsuario, 'ped_cli_nom' => 'CONSUMO EN SALON', 'ped_tot' => 0,
                ]);
            }
            foreach ($lineas as $l) {
                $obs = collect([$l['nota'], $s->nombre ? 'PIDIÓ '.$s->nombre : null])->filter()->implode(' · ');
                PedidoDetalle::create(self::detalle((int) $pedido->ped_id, (string) $usuario->IdEmpresa, $l, $obs));
                $cocina[] = ['IdProducto' => $l['IdProducto'], 'nombre' => $l['nombre'], 'cantidad' => $l['cantidad'],
                    'observacion' => trim('(CARTA QR) '.collect([$l['opciones_texto'] ?? '', $obs])->filter()->implode(' · '))];
            }
            $total = (float) PedidoDetalle::where('ped_id', $pedido->ped_id)->where('estadoitem', '!=', 'Eliminado')->sum(DB::raw('ped_det_can * ped_det_pre'));
            $pedido->update(['ped_tot' => $total, 'fecha_hora_modificacion' => now()]);
            Mesa::where('mes_id', $mesa->mes_id)->update(['mes_est' => 'Ocupado']);
            DB::table('carta_solicitudes')->where('id', $id)->update($atendida + ['estado' => 'ACEPTADA', 'ped_id' => $pedido->ped_id]);

            return ['pedido' => (int) $pedido->ped_id, 'tipo' => 'PEDIDO'];
        });

        if ($resultado['tipo'] === 'MOZO') {
            return 'Listo: el cliente sabe que vas en camino.';
        }
        if ($resultado['tipo'] === 'CUENTA') {
            return 'Listo: lleva la cuenta a la mesa.';
        }

        // Comanda a cocina/bar como cualquier pedido del mozo. Un fallo aquí no deshace el pedido.
        $alCobrar = Impresion::comandaAlCobrar($suc);
        try {
            if ($alCobrar) {
                Impresion::guardarComandaPendiente($resultado['pedido'], $cocina, []);
            } else {
                Impresion::comanda($resultado['pedido'], $cocina, false, '', Impresion::barraDeEnvio($suc, $usuario));
            }
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            Cocina::registrar($resultado['pedido'], $cocina, []);
        } catch (\Throwable $e) {
            report($e);
        }

        return $alCobrar ? 'Pedido sumado a la mesa: la comanda saldrá al cobrar.' : 'Pedido sumado a la mesa y enviado a cocina.';
    }

    /**
     * Las líneas del pedido con las cantidades que dejó el mozo: solo puede bajarlas o quitarlas (0). Si no queda nada,
     * es un rechazo.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @param  array<int, float|int>  $cantidades  por posición de la línea
     * @return array<int, array<string, mixed>>
     *
     * @throws \RuntimeException
     */
    public static function ajustarLineas(array $lineas, array $cantidades): array
    {
        $quedan = [];
        foreach (array_values($lineas) as $i => $l) {
            $cantidad = array_key_exists($i, $cantidades) ? (float) $cantidades[$i] : (float) $l['cantidad'];
            if ($cantidad < 0 || $cantidad > (float) $l['cantidad']) {
                throw new \RuntimeException('Solo puedes bajar o quitar lo que pidió el cliente, no aumentar.');
            }
            if ($cantidad > 0) {
                $quedan[] = ['cantidad' => $cantidad] + $l;
            }
        }
        if (! $quedan) {
            throw new \RuntimeException('Quitaste todo: usa "Rechazar" para avisarle al cliente.');
        }

        return $quedan;
    }

    /** ¿Es un pedido de fuera del local (delivery o recojo)? */
    private static function esDeFuera(int $suc, int $id): bool
    {
        return DB::table('carta_solicitudes')->where('id', $id)->where('id_empresa_negocio', $suc)->whereIn('tipo', PedidoCarta::TIPOS)->exists();
    }

    public static function rechazar(User $usuario, int $id, ?string $motivo): void
    {
        if (! $usuario->esAdminOCaja() && self::esDeFuera((int) $usuario->id_empresa_negocio, $id)) {
            throw new \RuntimeException('Los pedidos de la carta los atiende caja.');
        }
        $hecho = DB::table('carta_solicitudes')->where('id', $id)->where('id_empresa_negocio', $usuario->id_empresa_negocio)->where('estado', 'PENDIENTE')
            ->update(['estado' => 'RECHAZADA', 'nota' => mb_substr(mb_strtoupper(trim((string) $motivo)), 0, 150) ?: null,
                'IdUsuario_atiende' => $usuario->IdUsuario, 'atendido_en' => now(), 'updated_at' => now()]);
        if (! $hecho) {
            throw new \RuntimeException('Otra persona ya atendió esta solicitud.');
        }
    }

    /** Estado que ve el cliente en su celular */
    /**
     * Lo que va consumiendo la mesa (el pedido abierto que llevan el mozo y la carta), para que el cliente lo vea en su
     * celular. Solo para ver: lo que ya se aceptó no se cambia desde la carta.
     *
     * @return array{items: array<int, array{cantidad: float, nombre: string, total: float}>, total: float}
     */
    public static function consumo(int $mesId): array
    {
        $pedido = MesasUnidas::pedidoDe($mesId);
        $items = $pedido ? DB::table('pedidos_detalle')->where('ped_id', $pedido)->where('estadoitem', '!=', 'Eliminado')->orderBy('ped_det_id')
            ->get(['descripcion', 'ped_det_can', 'ped_det_pre', 'opciones'])
            ->map(fn ($l) => ['cantidad' => (float) $l->ped_det_can,
                'nombre' => (string) $l->descripcion.(($t = OpcionesPlato::texto($l->opciones)) !== '' ? ' ('.$t.')' : ''),
                'total' => round((float) $l->ped_det_can * (float) $l->ped_det_pre, 2)])->all() : [];

        return ['items' => $items, 'total' => round(array_sum(array_column($items, 'total')), 2),
            // Encuesta activa y sin responder: el cliente califica desde aquí mismo
            'encuesta' => $pedido && $items && ($url = Encuestas::paraPedido((int) $pedido)) ? $url.'?desde=carta' : null];
    }

    public static function estado(int $suc, string $token): ?array
    {
        $s = DB::table('carta_solicitudes')->where('id_empresa_negocio', $suc)->where('token', $token)->first();
        if (! $s) {
            return null;
        }
        $pedido = $s->estado === 'ACEPTADA' && in_array($s->tipo, PedidoCarta::TIPOS, true)
            ? DB::table('pedidos')->where('ped_id', $s->ped_id)->first(['ped_tot', 'entrega_token']) : null;
        $vencida = $s->estado === 'PENDIENTE' && now()->diffInMinutes($s->created_at, true) > self::VIGENCIA;

        return ['tipo' => $s->tipo, 'estado' => $vencida ? 'VENCIDA' : $s->estado, 'total' => $pedido ? (float) $pedido->ped_tot : ($s->total !== null ? (float) $s->total : null),
            'motivo' => $s->estado === 'RECHAZADA' ? $s->nota : null,
            'numero' => $pedido ? (int) $s->ped_id : null,
            'seguimiento' => $pedido?->entrega_token ? route('pedido.seguimiento', $pedido->entrega_token) : null];
    }
}
